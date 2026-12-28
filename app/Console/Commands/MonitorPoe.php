<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPollLoop;
use App\Models\Device;
use App\Services\PoeWatch;
use App\Support\SshSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Reads Power over Ethernet state from every Juniper switch: budget, draw and port
 * states over SNMP, and the switch's own PoE alarms over SSH. Read-only.
 *
 * Its own loop, one switch after another: the SSH read is slow next to an SNMP
 * walk, and a fault that takes days to kill a controller does not need a fast poll.
 */
class MonitorPoe extends Command
{
    use RunsPollLoop;

    protected $signature = 'poe:monitor {--once : One pass, then exit}';

    protected $description = 'Watches switch PoE (budget, port states, voltage-injection alarms) and reconciles it into DeviceAlarm.';

    public function handle(): int
    {
        $interval = max(120, (int) config('monitoring.poe_interval'));

        $walker = function (Device $device, string $oid): string {
            $process = new Process($this->snmpWalkCommand($device, $oid));
            $process->setTimeout(30);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : '';
        };
        $watch = new PoeWatch($walker, fn (Device $device, array $commands): array => SshSession::run($device, $commands));

        $pass = function () use ($watch): void {
            Device::where('vendor', 'juniper')->where('role', 'switch')->where('status', 'active')
                ->whereNotNull('snmp_version')
                ->each(function (Device $device) use ($watch): void {
                    try {
                        $watch->pollSnmp($device);
                    } catch (\Throwable $e) {
                        Log::warning("PoE SNMP read failed for device {$device->id}: ".\App\Support\ProcessError::safe($e->getMessage()));
                    }
                    try {
                        if ($device->effectiveSshCredential()) {
                            $watch->pollChassisAlarms($device);
                        }
                    } catch (\Throwable $e) {
                        Log::warning("PoE alarm read failed for device {$device->id}: ".\App\Support\SshError::safe($e->getMessage()));
                    }
                    $this->beat();
                });
        };

        if ($this->option('once')) {
            $pass();

            return self::SUCCESS;
        }

        $this->info("PoE watch started, polling every {$interval}s.");
        $this->pollForever('poe', $interval, $pass);

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function snmpWalkCommand(Device $device, string $oid): array
    {
        if ($device->snmp_version === 'v3') {
            return [
                'snmpwalk', '-v3', '-t', '3', '-r', '2', '-u', (string) $device->snmp_v3_username,
                '-l', 'authPriv', '-a', 'SHA', '-A', (string) $device->snmp_v3_auth_key,
                '-x', 'AES', '-X', (string) $device->snmp_v3_priv_key,
                $device->ip_address, $oid,
            ];
        }

        return ['snmpwalk', '-v2c', '-t', '3', '-r', '2', '-c', (string) $device->snmp_community, $device->ip_address, $oid];
    }
}
