<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPollLoop;
use App\Models\Device;
use App\Services\PoeWatch;
use Illuminate\Console\Command;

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

        $watch = PoeWatch::forProduction();

        $pass = function () use ($watch): void {
            // The access points' own account of their power, when Mist is set up.
            if (\App\Services\MistApPower::configured()) {
                (new \App\Services\MistApPower)->refresh();
                $this->beat();
            }
            Device::where('vendor', 'juniper')->where('role', 'switch')->where('status', 'active')
                ->whereNotNull('snmp_version')
                ->each(function (Device $device) use ($watch): void {
                    $watch->pollDevice($device);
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
}
