<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PollsConcurrently;
use App\Console\Commands\Concerns\RunsPollLoop;
use App\Models\Device;
use App\Services\LldpCollector;
use App\Support\SweepProgress;
use Illuminate\Console\Command;

class DiscoverLldp extends Command
{
    use PollsConcurrently;
    use RunsPollLoop;

    protected $signature = 'lldp:discover';

    protected $description = 'Discovers physical adjacencies over LLDP so the topology draws real links.';

    public function handle(): int
    {
        // ARP (IP↔MAC, and the handset-MAC back-fill LLDP can't get) now runs on its own
        // faster loop — see ArpPoll (`arp:poll`) — so endpoint IPs stay fresh instead of
        // waiting on the 10-minute LLDP cadence.

        $snmpLimit = (int) config('monitoring.lldp_snmp_concurrency', 20);
        $sshLimit = (int) config('monitoring.lldp_ssh_concurrency', 10);
        $this->info("LLDP discovery started, running every 10 minutes (concurrency SNMP {$snmpLimit}, SSH {$sshLimit}).");

        // The sweep ran one device at a time: 13 SNMP walks per device across the
        // fleet, then SSH to every EdgeConnect. On PROD it never finished a pass
        // (Dec 2026). Every other poller already uses a bounded subprocess pool;
        // LLDP now does too, so one slow device holds one slot, not the sweep.
        $this->pollForever('lldp', 600, function () use ($snmpLimit, $sshLimit) {
            $progress = new SweepProgress('lldp');
            $names = Device::pluck('name', 'id');
            $done = fn (int $id, float $seconds) => $progress->device(new Device(['name' => $names[$id] ?? "device {$id}"]), $seconds);

            $progress->phase('snmp');
            $this->pollConcurrentlyVia(LldpCollector::snmpTargets()->pluck('id')->all(), 'lldp:discover-device', $snmpLimit, 300, $done);

            // EdgeConnect appliances don't answer the LLDP-MIB over SNMP, so read their
            // neighbors over SSH (`show lldp neighbors`).
            $progress->phase('ssh');
            $this->pollConcurrentlyVia(Device::where('role', 'edgeconnect')->pluck('id')->all(), 'lldp:discover-device --ssh', $sshLimit, 120, $done);
            $progress->finish();
        });
    }
}
