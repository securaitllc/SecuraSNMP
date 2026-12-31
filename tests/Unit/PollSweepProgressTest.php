<?php

namespace Tests\Unit;

use App\Models\Device;
use App\Services\ArpCollector;
use App\Services\LldpCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The ARP and LLDP sweeps walk every device in one loop iteration, and on the
 * Massey fleet that iteration outlasts the supervisor's hang watchdog (540 s for
 * ARP, 1800 s for LLDP). With no beat inside the sweep, the watchdog killed it
 * part-way every time: ARP had not completed a cycle since 2026-11-09 and LLDP
 * never had, restarting thousands of times. The sweep must report progress per
 * device, including devices that fail, so the poller can keep its heartbeat fresh.
 */
class PollSweepProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_arp_sweep_reports_progress_for_every_gateway_even_failing_ones(): void
    {
        Device::factory()->count(3)->create(['role' => 'edgeconnect', 'snmp_version' => 'v2c']);
        $calls = 0;
        $walker = function (Device $d, string $oid) use (&$calls): string {
            if (++$calls === 2) {
                throw new \RuntimeException('timeout');
            }

            return '';
        };

        $beats = 0;
        (new ArpCollector($walker))->resolveAll(function () use (&$beats) {
            $beats++;
        });

        $this->assertSame(3, $beats);
    }

    public function test_the_lldp_sweep_reports_progress_for_every_device(): void
    {
        Device::factory()->count(4)->create(['snmp_version' => 'v2c', 'snmp_community' => 'public']);

        $beats = 0;
        (new LldpCollector(fn () => throw new \RuntimeException('unreachable')))->discoverAll(function () use (&$beats) {
            $beats++;
        });

        $this->assertSame(4, $beats);
    }

    public function test_sweeps_still_run_without_a_progress_callback(): void
    {
        Device::factory()->create(['role' => 'edgeconnect', 'snmp_version' => 'v2c', 'snmp_community' => 'public']);

        (new ArpCollector(fn () => ''))->resolveAll();
        (new LldpCollector(fn () => ''))->discoverAll();

        $this->assertTrue(true);
    }

    public function test_progress_names_the_phase_the_count_and_the_slowest_devices(): void
    {
        $sw = Device::factory()->create(['name' => 'SC040-SW01']);
        $p = new \App\Support\SweepProgress('progresstest');
        $p->phase('snmp');
        $p->device($sw);
        $p->phase('ssh');
        $p->device($sw);

        $file = storage_path('app/pollers/progresstest.progress');
        $got = json_decode(file_get_contents($file), true);
        $this->assertSame(['snmp' => 1, 'ssh' => 1], $got['done']);
        $this->assertSame('ssh', $got['phase']);
        $this->assertFalse($got['complete']);
        $this->assertArrayHasKey('SC040-SW01 (snmp)', $got['slowest']);

        $p->finish();
        $this->assertTrue(json_decode(file_get_contents($file), true)['complete']);
        @unlink($file);
    }

    public function test_the_sweep_hands_each_device_to_the_progress_callback(): void
    {
        $d = Device::factory()->create(['role' => 'edgeconnect', 'snmp_version' => 'v2c']);
        $seen = [];
        (new ArpCollector(fn () => ''))->resolveAll(function (Device $x) use (&$seen) {
            $seen[] = $x->id;
        });

        $this->assertSame([$d->id], $seen);
    }

    public function test_the_pool_passes_options_and_reports_each_device_with_its_run_time(): void
    {
        // LLDP ran one device at a time and never finished a pass on PROD. It now
        // runs through the same pool as the other pollers, with an option on the
        // worker command (--ssh) and a per-device callback for sweep progress.
        $pool = new class extends \Illuminate\Console\Command
        {
            use \App\Console\Commands\Concerns\PollsConcurrently;
            use \App\Console\Commands\Concerns\RunsPollLoop;

            public function run2(array $ids, callable $done): void
            {
                $this->pollConcurrentlyVia($ids, 'lldp:discover-device --ssh', 2, 60, $done);
            }

            protected function beat(): void {}
        };

        $seen = [];
        // Ids that exist nowhere: the worker finds no device and exits cleanly.
        $pool->run2([999991, 999992], function (int $id, float $seconds) use (&$seen) {
            $seen[$id] = $seconds;
        });

        $this->assertEqualsCanonicalizing([999991, 999992], array_keys($seen));
        $this->assertGreaterThan(0, min($seen));
    }

    public function test_the_lldp_snmp_sweep_reads_in_bulk_and_skips_what_has_nothing_to_say(): void
    {
        // A pass took 5.4 min on PROD: one row per round trip, 13 walks per device
        // even with no neighbours, and every EdgeConnect walked though it has no
        // LLDP-MIB (SSH reads those).
        $sw = Device::factory()->create(['role' => 'switch', 'snmp_version' => 'v2c', 'snmp_community' => 'public']);
        $none = Device::factory()->create(['role' => 'firewall', 'snmp_version' => 'v2c', 'snmp_community' => 'public']);
        $ec = Device::factory()->create(['role' => 'edgeconnect', 'snmp_version' => 'v2c', 'snmp_community' => 'public']);

        $ids = LldpCollector::snmpTargets()->pluck('id')->all();
        $this->assertContains($sw->id, $ids);
        $this->assertContains($none->id, $ids);
        $this->assertNotContains($ec->id, $ids);

        $cmd = \App\Console\Commands\DiscoverLldpDevice::buildCommand($sw, '.1.0.8802.1.1.2.1.4.1.1.9');
        $this->assertSame(['snmpbulkwalk', '-Cr25'], array_slice($cmd, 0, 2));
        $this->assertSame('snmpwalk', \App\Console\Commands\DiscoverLldpDevice::buildCommand($sw, '.1', bulk: false)[0]);

        $walks = 0;
        $neighbour = \App\Models\LldpNeighbor::create(['device_id' => $sw->id, 'local_port' => 'ge-0/0/1', 'remote_sysname' => 'gone', 'remote_port' => 'x']);
        (new LldpCollector(function () use (&$walks) {
            $walks++;

            return '';
        }))->discover($sw);

        $this->assertSame(1, $walks, 'no neighbours: one walk, not thirteen');
        $this->assertNotNull($neighbour->fresh()->absent_since, 'a neighbour no longer reported is still stamped absent');
    }
}
