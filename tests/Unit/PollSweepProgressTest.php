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
}
