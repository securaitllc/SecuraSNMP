<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\Device;
use App\Models\Site;
use App\Services\CircuitMonitor;
use App\Services\CircuitPathChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** SD-WAN circuits: each appliance is asked, in one SSH session, about all its WANs. */
class CircuitPathCheckerTest extends TestCase
{
    use RefreshDatabase;

    private const UP = "PING 8.8.8.8 (8.8.8.8) from 24.142.200.226 wan0: 56(84) bytes of data.\n64 bytes from 8.8.8.8: icmp_seq=1 ttl=117 time=14.2 ms\n\n--- 8.8.8.8 ping statistics ---\n5 packets transmitted, 5 received, 0% packet loss";

    private const DOWN = "PING 8.8.8.8 (8.8.8.8) from 24.142.200.226 wan0: 56(84) bytes of data.\n\n--- 8.8.8.8 ping statistics ---\n5 packets transmitted, 0 received, 100% packet loss, time 4093ms";

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function site(): array
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $cable = Circuit::factory()->create(['site_id' => $site->id, 'monitor_via' => 'sdwan', 'wan_interface' => 'wan0', 'monitored_ip' => '24.142.200.225', 'status' => 'up']);
        $fiber = Circuit::factory()->create(['site_id' => $site->id, 'monitor_via' => 'sdwan', 'wan_interface' => 'wan1', 'monitored_ip' => '4.7.226.245', 'status' => 'up']);

        return [$edge, $cable, $fiber];
    }

    public function test_ping_output_reads_as_reply_no_reply_or_unreadable(): void
    {
        $this->assertSame(14.2, CircuitPathChecker::parsePing(self::UP));
        $this->assertNull(CircuitPathChecker::parsePing(self::DOWN));
        $this->expectException(\RuntimeException::class);
        CircuitPathChecker::parsePing('% Unrecognized command "ping"');
    }

    public function test_the_real_sc181_output_reads_down(): void
    {
        // SC181-ECB01, 2026-12-14: wan0 dead past a reachable next-hop.
        $out = "PING 8.8.8.8 (8.8.8.8) from 24.142.200.226 wan0: 56(84) bytes of data.\n\n--- 8.8.8.8 ping statistics ---\n3 packets transmitted, 0 received, 100% packet loss, time 49ms";

        $this->assertNull(CircuitPathChecker::parsePing($out));
    }

    public function test_a_ping_cut_off_before_its_statistics_is_unknown_not_up_or_down(): void
    {
        $this->expectException(\RuntimeException::class);
        CircuitPathChecker::parsePing('PING 8.8.8.8 (8.8.8.8) from 24.142.200.226 wan0: 56(84) bytes of data.');
    }

    public function test_ping_statistics_give_loss_and_average_rtt(): void
    {
        $partial = "PING 8.8.8.8 (8.8.8.8) from 4.7.226.246 wan1: 56(84) bytes of data.\n64 bytes from 8.8.8.8: icmp_seq=1 ttl=117 time=21.4 ms\n\n--- 8.8.8.8 ping statistics ---\n3 packets transmitted, 1 received, 66.6667% packet loss, time 2003ms\nrtt min/avg/max/mdev = 21.400/21.400/21.400/0.000 ms";

        $this->assertSame(['loss' => 66.6667, 'rtt' => 21.4], CircuitPathChecker::parseStats($partial));
        $this->assertSame(['loss' => 100.0, 'rtt' => null], CircuitPathChecker::parseStats(self::DOWN));
    }

    public function test_only_plain_wan_ports_and_ips_become_commands(): void
    {
        $this->assertSame('ping -c 3 -W 2 -I wan0 8.8.8.8', CircuitPathChecker::command('wan0', '8.8.8.8'), 'bounded: the EdgeConnect ping never stops on its own');
        $this->assertNull(CircuitPathChecker::command('wan0; reboot', '8.8.8.8'));
        $this->assertNull(CircuitPathChecker::command('wan0', '8.8.8.8 -f'));
    }

    public function test_one_session_per_appliance_records_each_wan(): void
    {
        [$edge, $cable, $fiber] = $this->site();
        // Direct-ICMP circuits are measured too (path history), they just don't take up/down from it.
        $icmp = Circuit::factory()->create(['site_id' => $cable->site_id, 'monitor_via' => 'icmp', 'wan_interface' => 'wan2', 'monitoring_enabled' => true]);
        Circuit::factory()->create(['site_id' => $cable->site_id, 'monitor_via' => 'icmp', 'wan_interface' => 'wan3', 'monitoring_enabled' => false]);   // paused: not asked
        $sessions = [];
        $checker = new CircuitPathChecker(function (Device $d, array $cmds) use (&$sessions) {
            $sessions[] = [$d->id, $cmds];

            return ['ping -c 3 -W 2 -I wan0 8.8.8.8' => self::DOWN, 'ping -c 3 -W 2 -I wan1 8.8.8.8' => self::UP, 'ping -c 3 -W 2 -I wan2 8.8.8.8' => self::UP];
        });

        $byEdge = CircuitPathChecker::circuitsByEdge();
        $checker->checkEdge($edge, $byEdge[$edge->id]);

        $this->assertSame([[$edge->id, ['ping -c 3 -W 2 -I wan0 8.8.8.8', 'ping -c 3 -W 2 -I wan1 8.8.8.8', 'ping -c 3 -W 2 -I wan2 8.8.8.8']]], $sessions);
        $this->assertSame('down', CircuitPathChecker::fresh($cable->id)['path']);
        $this->assertSame('up', CircuitPathChecker::fresh($fiber->id)['path']);
        $this->assertSame('up', CircuitPathChecker::fresh($icmp->id)['path']);
        // And each measurement is kept for graphs and anomalies.
        $this->assertSame(100.0, \App\Models\CircuitPathMetric::where('circuit_id', $cable->id)->value('loss_pct'));
        $this->assertSame(0.0, \App\Models\CircuitPathMetric::where('circuit_id', $fiber->id)->value('loss_pct'));
    }

    public function test_an_unreachable_appliance_leaves_every_wan_unknown(): void
    {
        [$edge, $cable] = $this->site();
        $checker = new CircuitPathChecker(fn () => throw new \RuntimeException('SSH login failed'));

        $checker->checkEdge($edge, CircuitPathChecker::circuitsByEdge()[$edge->id]);

        $this->assertSame('unknown', CircuitPathChecker::fresh($cable->id)['path']);
    }

    public function test_the_sweep_uses_the_recorded_verdict_without_ssh(): void
    {
        [, $cable, $fiber] = $this->site();
        CircuitPathChecker::record($cable->id, 'down', null);
        CircuitPathChecker::record($fiber->id, 'up', 11.0);
        $ssh = 0;
        $monitor = new CircuitMonitor(fn () => ['loss' => 0, 'rtt' => 9.0], function () use (&$ssh) {
            $ssh++;

            return 1.0;
        }, fn (array $ips) => array_fill_keys($ips, ['loss' => 0, 'rtt' => 9.0]));

        $monitor->checkAll();

        $this->assertSame(0, $ssh);
        $this->assertSame('down', $cable->fresh()->status);
        $this->assertSame('up', $fiber->fresh()->status);
    }

    public function test_a_stale_verdict_is_not_used(): void
    {
        [, $cable] = $this->site();
        CircuitPathChecker::record($cable->id, 'down', null);
        $this->travel(CircuitPathChecker::FRESH_SECONDS + 5)->seconds();

        $this->assertNull(CircuitPathChecker::fresh($cable->id));
    }

    public function test_a_fleet_that_reads_mostly_dead_at_once_is_not_trusted(): void
    {
        $since = now()->getTimestamp();
        $ids = range(1, 12);
        foreach ($ids as $id) {
            CircuitPathChecker::record($id, $id <= 9 ? 'down' : 'up', null);
        }

        $this->assertTrue(CircuitPathChecker::guardStorm($ids, $since));
        $this->assertSame('unknown', Cache::get(CircuitPathChecker::KEY.'1')['path']);
        $this->assertSame('up', Cache::get(CircuitPathChecker::KEY.'12')['path']);
    }

    public function test_a_few_dead_wans_are_trusted(): void
    {
        $since = now()->getTimestamp();
        $ids = range(1, 12);
        foreach ($ids as $id) {
            CircuitPathChecker::record($id, $id <= 2 ? 'down' : 'up', null);
        }

        $this->assertFalse(CircuitPathChecker::guardStorm($ids, $since));
        $this->assertSame('down', Cache::get(CircuitPathChecker::KEY.'1')['path']);
    }
}
