<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\LldpCollector;
use App\Services\LldpSshCollector;
use App\Support\SshError;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Discovers ONE device's LLDP neighbours: the LLDP-MIB over SNMP, or with --ssh an
 * EdgeConnect's `show lldp neighbors`. Spawned by the concurrent pool in
 * `lldp:discover`, so one slow device holds one slot instead of the whole sweep.
 */
class DiscoverLldpDevice extends Command
{
    protected $signature = 'lldp:discover-device {--ssh : read the appliance over SSH instead of SNMP} {id}';

    protected $description = "Discover one device's LLDP neighbours (concurrent-pool worker).";

    public function handle(): int
    {
        $device = Device::find((int) $this->argument('id'));
        if (! $device) {
            return self::SUCCESS;
        }

        try {
            if ($this->option('ssh')) {
                LldpSshCollector::forProduction()->poll($device);
            } else {
                (new LldpCollector(fn (Device $d, string $oid): string => $this->walk($d, $oid)))->discover($device);
            }
        } catch (Throwable $e) {
            // One unreachable device must not fail the pool: log and exit cleanly.
            $via = $this->option('ssh') ? 'SSH LLDP poll' : 'LLDP discovery';
            Log::warning("{$via} failed for device {$device->id}: ".SshError::safe($e->getMessage()));
        }

        return self::SUCCESS;
    }

    private function walk(Device $device, string $oid): string
    {
        $process = new Process(self::buildCommand($device, $oid));
        $process->setTimeout(20); // hard kill so one slow walk can't stall this device
        $process->run();

        // A device that answers but refuses GETBULK gets the one-row-at-a-time walk.
        // Not on a timeout: an unreachable device would only time out twice.
        if (! $process->isSuccessful() && ! str_contains($process->getErrorOutput(), 'Timeout')) {
            $process = new Process(self::buildCommand($device, $oid, bulk: false));
            $process->setTimeout(20);
            $process->run();
        }

        if (! $process->isSuccessful()) {
            throw new \RuntimeException(
                "snmpwalk (LLDP) failed for {$device->ip_address} (OID {$oid}): ".
                ($process->getErrorOutput() ?: 'exit '.$process->getExitCode())
            );
        }

        return $process->getOutput();
    }

    /**
     * @return list<string>
     */
    public static function buildCommand(Device $device, string $oid, bool $bulk = true): array
    {
        // GETBULK, 25 rows per request: a plain walk asks for one row per round trip,
        // so a 48-port switch's ifName / bridge-port / STP tables took hundreds of WAN
        // round trips (20-25 s per switch on PROD). Same output format.
        $tool = $bulk ? ['snmpbulkwalk', '-Cr25'] : ['snmpwalk'];

        // -On forces numeric OIDs so the row index parses deterministically.
        // -t 3 -r 3 bounds each SNMP request (matches the other pollers) so a
        // device that drops responses can't stall the walk to the 60s ceiling.
        if ($device->snmp_version === 'v3') {
            return [
                ...$tool, '-On', '-t', '3', '-r', '3', '-v3', '-u', (string) $device->snmp_v3_username,
                '-l', 'authPriv', '-a', 'SHA', '-A', (string) $device->snmp_v3_auth_key,
                '-x', 'AES', '-X', (string) $device->snmp_v3_priv_key,
                $device->ip_address, $oid,
            ];
        }

        return [...$tool, '-On', '-t', '3', '-r', '3', '-v2c', '-c', (string) $device->snmp_community, $device->ip_address, $oid];
    }
}
