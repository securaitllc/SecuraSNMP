<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceNextHop;
use App\Models\LldpNeighbor;
use App\Models\Site;
use Symfony\Component\Process\Process;

/**
 * Reads one site again, now, on request: the SD-WAN appliance's next hops, its
 * outbound path per circuit, and every device's LLDP neighbours. The same reads
 * the pollers make on their own schedule, run for this site only.
 *
 * Each read is its own short-lived process with a hard time limit, so one device
 * that will not answer costs its own slot and nothing else. The report says, per
 * device, what was actually read: a device that did not answer is named as such,
 * and its last stored reading stays on screen.
 */
class SiteRefresh
{
    private const SECONDS = 40;

    private const MAX_DEVICES = 40;

    private const POOL = 6;

    /** @param (callable(list<array{0:string,1:int}>): void)|null $runner runs [command, device id] jobs */
    public function __construct(private $runner = null) {}

    /** @return array{devices: list<array<string, mixed>>, skipped: int} */
    public function run(Site $site): array
    {
        $devices = Device::where('site_id', $site->id)->where('status', 'active')->orderBy('id')->get();
        $snmpIds = LldpCollector::snmpTargets()->where('site_id', $site->id)->pluck('id')->all();
        $picked = $devices->filter(fn (Device $d) => $d->role === 'edgeconnect' || in_array($d->id, $snmpIds, true))->values();
        $skipped = max(0, $picked->count() - self::MAX_DEVICES);
        $picked = $picked->take(self::MAX_DEVICES);

        $jobs = [];
        foreach ($picked as $d) {
            if ($d->role === 'edgeconnect') {
                $jobs[] = ['nexthops:poll-device', $d->id];
                $jobs[] = ['circuits:path-device', $d->id];
                $jobs[] = ['lldp:discover-device --ssh', $d->id];
            } else {
                $jobs[] = ['lldp:discover-device', $d->id];
            }
        }

        $before = $this->marks($picked->pluck('id')->all());
        ($this->runner ?? fn (array $j) => $this->spawn($j))($jobs);
        $after = $this->marks($picked->pluck('id')->all());

        $report = [];
        foreach ($picked as $d) {
            $row = ['id' => $d->id, 'name' => $d->name, 'role' => $d->role];
            if ($d->role === 'edgeconnect') {
                $row['next_hops'] = ($after['hops'][$d->id] ?? null) !== null && ($after['hops'][$d->id] ?? null) !== ($before['hops'][$d->id] ?? null);
            }
            // LLDP stamps only the neighbours it hears: a device with none has nothing to stamp.
            $row['lldp'] = ($after['lldp'][$d->id] ?? null) === null ? null
                : ($after['lldp'][$d->id] !== ($before['lldp'][$d->id] ?? null));
            $report[] = $row;
        }

        return ['devices' => $report, 'skipped' => $skipped];
    }

    /** @param list<int> $ids */
    private function marks(array $ids): array
    {
        return [
            'hops' => DeviceNextHop::whereIn('device_id', $ids)->selectRaw('device_id, max(last_checked_at) as m')->groupBy('device_id')->pluck('m', 'device_id')->all(),
            'lldp' => LldpNeighbor::whereIn('device_id', $ids)->selectRaw('device_id, max(last_seen_at) as m')->groupBy('device_id')->pluck('m', 'device_id')->all(),
        ];
    }

    /** @param list<array{0:string,1:int}> $jobs */
    private function spawn(array $jobs): void
    {
        // A bounded pool, like the pollers': never more than POOL reads at once.
        $running = [];
        $deadline = microtime(true) + self::SECONDS;
        while (($jobs || $running) && microtime(true) < $deadline) {
            $running = array_filter($running, fn (Process $p) => $p->isRunning());
            while ($jobs && count($running) < self::POOL) {
                [$command, $id] = array_shift($jobs);
                $p = new Process(['php', 'artisan', ...explode(' ', $command), (string) $id], base_path());
                $p->setTimeout(self::SECONDS);
                try {
                    $p->start();
                    $running[] = $p;
                } catch (\Throwable) {
                    // Could not start: that device reads as not answered.
                }
            }
            usleep(200000);
        }
        foreach ($running as $p) {
            $p->stop(0);
        }
    }
}
