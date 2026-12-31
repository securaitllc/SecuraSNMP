<?php

namespace Tests\Feature;

use App\Jobs\DeliverAlertNotification;
use App\Jobs\RunDiscoveryScan;
use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceNextHop;
use App\Models\DiscoveryScan;
use App\Models\PushSubscription;
use App\Models\Site;
use App\Models\Tunnel;
use App\Models\TunnelAlert;
use App\Models\User;
use App\Services\AlertNotifier;
use App\Services\CircuitMonitor;
use App\Services\DeviceMonitor;
use App\Services\DiscoveryScanner;
use App\Services\InterfacePoller;
use App\Services\PushNotifier;
use App\Services\ReportService;
use App\Services\Vuln\VersionMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * Regressions for the run-2 security audit (alarm lifecycle, ISP ticketing, queue,
 * vulnerability posture, inventory pollers). Each test fails on the code before the
 * fix; the finding it pins is named in the test.
 */
class SecurityAuditRun2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['monitoring.down_threshold' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PushNotifier::fakeSender(null);
        parent::tearDown();
    }

    private function monitor(?float $rtt): DeviceMonitor
    {
        return new DeviceMonitor(fn (string $ip) => $rtt);
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time));
    }

    private function openJobs(): array
    {
        return Queue::pushed(DeliverAlertNotification::class)
            ->filter(fn ($j) => $j->event === 'open')->values()->all();
    }

    // --- Repeat device outages page again (reopen sends OPEN) ----------------------

    public function test_a_reopened_device_alarm_pages_again(): void
    {
        Queue::fake();
        $device = Device::factory()->create(['status' => 'active', 'ip_address' => '192.0.2.10']);

        $this->at('2026-11-03 01:00');
        $this->monitor(null)->check($device);
        $this->at('2026-11-03 01:10');
        $this->monitor(5.0)->check($device);
        $this->at('2026-11-10 14:00');
        $this->monitor(null)->check($device);

        $this->assertCount(2, $this->openJobs(), 'the second outage must page like the first');
    }

    // --- A new occurrence carries no stale ack/clear ------------------------------

    public function test_a_reopened_device_down_is_not_pre_acknowledged(): void
    {
        $device = Device::factory()->create(['status' => 'active', 'ip_address' => '192.0.2.11']);
        $analyst = User::factory()->create();

        $this->at('2026-11-01 01:00');
        $this->monitor(null)->check($device);
        DeviceAlarm::first()->update(['acknowledged_at' => now(), 'acknowledged_by' => $analyst->id, 'ack_note' => 'old']);
        $this->at('2026-11-01 02:00');
        $this->monitor(5.0)->check($device);
        $this->at('2026-11-08 01:00');
        $this->monitor(null)->check($device);

        $alarm = DeviceAlarm::first();
        $this->assertNull($alarm->cleared_at);
        $this->assertNull($alarm->acknowledged_at, 'the old outage ack must not own the new one');
        $this->assertNull($alarm->acknowledged_by);
        $this->assertNull($alarm->ack_note);
    }

    // --- A hand clear is workflow: the device stays DOWN until it answers ------------

    public function test_clearing_a_still_down_device_keeps_it_down_and_the_outage_runs_to_recovery(): void
    {
        $device = Device::factory()->create(['status' => 'active', 'ip_address' => '192.0.2.50']);
        $analyst = User::factory()->create(['role' => 'analyst']);

        $this->at('2026-11-05 02:00');
        $this->monitor(null)->check($device);
        $this->at('2026-11-05 02:05');
        $alarm = DeviceAlarm::first();
        $this->actingAs($analyst)->postJson("/api/alarms/{$alarm->id}/clear", ['note' => 'x'])->assertOk();

        $this->at('2026-11-05 06:59');
        $this->monitor(null)->check($device);
        $this->assertTrue($device->fresh()->isDown(), 'a dead device must not read reachable after a clear');
        $this->assertTrue((bool) Device::withReachability()->find($device->id)->is_down);

        $this->at('2026-11-05 07:00');
        $this->monitor(5.0)->check($device);
        $this->assertFalse($device->fresh()->isDown());

        $row = collect(app(ReportService::class)->generate('device-availability', Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))['rows'])
            ->firstWhere('name', $device->name);
        $this->assertEquals(300, $row['downtime_min'], 'the outage ends at the measured recovery, not at the click');
    }

    public function test_a_hand_cleared_appliance_wan_alarm_still_holds_the_circuit_down(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '198.51.100.1', 'interface' => 'wan0', 'status' => 'up']);
        DeviceAlarm::create([
            'device_id' => $edge->id, 'alarm_id' => 'ec:196625:gw:198.51.100.1', 'severity' => 'critical',
            'description' => 'Next-hop unreachable', 'first_seen_at' => now()->subMinutes(10),
            'cleared_at' => now()->subMinutes(5), 'cleared_manually' => true, 'active_on_device' => true,
        ]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'gateway_ip' => '198.51.100.1',
            'monitored_ip' => '198.51.100.1', 'status' => 'down', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());

        $this->assertSame('down', $circuit->fresh()->status, 'the appliance still reports the gateway down');
    }

    // --- A flap must not erase the earlier outage from the reports -----------------

    public function test_a_second_outage_does_not_erase_the_first_from_availability(): void
    {
        $device = Device::factory()->create(['status' => 'active', 'ip_address' => '192.0.2.77']);

        $this->at('2026-11-05 02:00');
        $this->monitor(null)->check($device);
        $this->at('2026-11-05 08:00');
        $this->monitor(5.0)->check($device);
        $this->at('2026-11-20 12:00');
        $this->monitor(null)->check($device);
        $this->at('2026-11-20 12:02');
        $this->monitor(5.0)->check($device);

        $report = app(ReportService::class)->generate('device-availability', Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $row = collect($report['rows'])->firstWhere('name', $device->name);
        $this->assertEquals(362, $row['downtime_min']);
        $this->assertSame(2, $row['incidents']);

        $summary = app(ReportService::class)->generate('alarm-summary', Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame(2, collect($summary['rows'])->firstWhere('severity', 'Critical')['count']);
    }

    // --- Per-item clear/ack only on open alerts ---------------------------------------

    public function test_per_item_clear_and_ack_refuse_closed_alerts(): void
    {
        Queue::fake();
        $a = User::factory()->create(['role' => 'analyst']);
        $device = Device::factory()->create();
        $alarm = DeviceAlarm::create([
            'device_id' => $device->id, 'alarm_id' => 'device-unreachable', 'severity' => 'critical', 'description' => 'x',
            'first_seen_at' => now()->subDays(20), 'cleared_at' => now()->subDays(20)->addMinutes(10), 'clear_note' => 'original',
            'active_on_device' => false,
        ]);
        $before = $alarm->fresh()->cleared_at;

        $this->actingAs($a)->postJson("/api/alarms/{$alarm->id}/clear", ['note' => 'rewritten'])->assertStatus(409);
        $this->actingAs($a)->postJson("/api/alarms/{$alarm->id}/acknowledge", ['note' => 'n'])->assertStatus(409);
        $this->assertEquals($before, $alarm->fresh()->cleared_at);
        $this->assertSame('original', $alarm->fresh()->clear_note);
        Queue::assertNotPushed(DeliverAlertNotification::class);

        $tunnel = Tunnel::factory()->create();
        $ta = TunnelAlert::create(['tunnel_id' => $tunnel->id, 'started_at' => now()->subDays(20), 'ended_at' => now()->subDays(20)->addMinutes(10)]);
        $this->actingAs($a)->postJson("/api/tunnel-alerts/{$ta->id}/clear", ['note' => 'x'])->assertStatus(409);
        $this->assertTrue($ta->fresh()->ended_at->lessThan(now()->subDays(19)));

        // An open alarm still clears.
        $open = DeviceAlarm::create(['device_id' => $device->id, 'alarm_id' => 'ec:1:wan0', 'severity' => 'warning', 'description' => 'y', 'first_seen_at' => now()]);
        $this->actingAs($a)->postJson("/api/alarms/{$open->id}/clear", ['note' => 'ok'])->assertOk();
        $this->assertNotNull($open->fresh()->cleared_at);
    }

    // --- Circuit NOC actions never invent an outage ------------------------------------

    public function test_circuit_actions_on_an_up_or_paused_circuit_open_no_outage(): void
    {
        Queue::fake();
        $a = User::factory()->create(['role' => 'analyst']);
        $up = Circuit::factory()->create(['status' => 'up', 'monitoring_enabled' => true]);
        $paused = Circuit::factory()->create(['status' => 'up', 'monitoring_enabled' => false, 'last_checked_at' => now()->subDays(14)]);

        $this->actingAs($a)->postJson("/api/circuits/{$up->id}/ticket", ['ticket_number' => 'ISP-1'])->assertStatus(409);
        $this->actingAs($a)->postJson("/api/circuits/{$paused->id}/acknowledge", ['note' => 'n'])->assertStatus(409);
        $this->assertSame(0, CircuitAlert::count());
        Queue::assertNotPushed(DeliverAlertNotification::class);

        // The degraded-group dialog's circuit-level path still records the ticket.
        $this->actingAs($a)->postJson("/api/circuits/{$up->id}/isp-ticket", ['isp_ticket' => 'ISP-1'])->assertOk();
        $this->assertSame('ISP-1', $up->fresh()->isp_ticket);
        $this->assertSame(0, CircuitAlert::count());

        // A down circuit with no alert row still gets one (the original intent).
        $down = Circuit::factory()->create(['status' => 'down', 'monitoring_enabled' => true]);
        $this->actingAs($a)->postJson("/api/circuits/{$down->id}/ticket", ['ticket_number' => 'ISP-2'])->assertOk();
        $this->assertSame(1, CircuitAlert::where('circuit_id', $down->id)->count());
    }

    public function test_manual_circuit_clear_does_not_announce_restored(): void
    {
        $a = User::factory()->create(['role' => 'analyst']);
        $circuit = Circuit::factory()->create(['status' => 'down', 'monitoring_enabled' => true]);
        CircuitAlert::create(['circuit_id' => $circuit->id, 'started_at' => now()->subMinutes(5)]);
        Queue::fake();

        $this->actingAs($a)->postJson("/api/circuits/{$circuit->id}/clear", ['note' => 'x'])->assertOk();

        Queue::assertNotPushed(DeliverAlertNotification::class, fn ($j) => $j->event === 'resolved');
    }

    // --- A notification retry does not re-page phones ---------------------------------

    public function test_a_notification_retry_does_not_push_again(): void
    {
        config(['push.vapid.public_key' => 'BTESTPUBLIC', 'push.vapid.private_key' => 'TESTPRIVATE']);
        $sent = 0;
        PushNotifier::fakeSender(function () use (&$sent) {
            $sent++;

            return ['ok' => true, 'status' => 201];
        });
        PushSubscription::create(['user_id' => User::factory()->create()->id, 'endpoint_hash' => 'h', 'endpoint' => 'https://p/x', 'p256dh' => 'k', 'auth' => 'a']);

        $first = (new DeliverAlertNotification('open', 'critical', 'S', 'B'))->withFakeQueueInteractions();
        $first->handle();
        $this->assertSame(1, $sent);

        $retry = (new DeliverAlertNotification('open', 'critical', 'S', 'B'))->withFakeQueueInteractions();
        $retry->job->attempts = 2;
        $retry->handle();
        $this->assertSame(1, $sent, 'a retry re-sends only the failed channels, never the push');

        AlertNotifier::deliverNow('open', 'critical', 'S', 'B');
        $this->assertSame(2, $sent, 'a direct delivery still pushes');
    }

    // --- Discovery never stores the SNMP command line -----------------------------------

    public function test_a_failed_discovery_scan_stores_no_snmp_secret(): void
    {
        $scan = DiscoveryScan::factory()->create();
        $scanner = new class extends DiscoveryScanner
        {
            public function run(DiscoveryScan $scan, callable $probe): void
            {
                throw new RuntimeException("The process \"'snmpwalk' '-v2c' '-c' 'SECRET-COMMUNITY' '10.0.0.5'\" exceeded the timeout of 15 seconds.");
            }
        };

        (new RunDiscoveryScan($scan->id))->handle($scanner);

        $error = (string) $scan->fresh()->error;
        $this->assertSame('failed', $scan->fresh()->status);
        $this->assertStringNotContainsString('SECRET-COMMUNITY', $error);
        $this->assertStringContainsString('exceeded the timeout', $error);
    }

    // --- JunOS build spin is not a service release ---------------------------------------

    public function test_junos_build_spin_is_not_read_as_a_service_release(): void
    {
        $this->assertTrue(VersionMatcher::inRange('juniper', '20.4R3', '20.4', '20.4R3-S4'));
        $this->assertTrue(VersionMatcher::inRange('juniper', '20.4R3.8', '20.4', '20.4R3-S4'));
        $this->assertTrue(VersionMatcher::inRange('juniper', '20.4R3.12', '20.4', '20.4R3-S4'));
        $this->assertFalse(VersionMatcher::inRange('juniper', '20.4R3-S4.2', '20.4', '20.4R3-S4'));
        $this->assertFalse(VersionMatcher::inRange('juniper', '20.4R3.8', '20.4R3-S5', '20.4R3-S9'));
        // Other vendors unchanged.
        $this->assertTrue(VersionMatcher::inRange('fortigate', 'v7.2.5,build1517', '7.2.0', '7.2.6'));
        $this->assertFalse(VersionMatcher::inRange('fortigate', 'v7.2.6,build1575', '7.2.0', '7.2.6'));
    }

    // --- The interface loop does not rewrite a known firmware version ---------------------

    public function test_interface_poller_does_not_overwrite_a_known_os_version_or_model(): void
    {
        $fg = Device::factory()->create(['snmp_version' => 'v2c', 'vendor' => 'fortigate', 'os_version' => 'v7.2.10,build1706,240918 (GA.M)']);
        $jn = Device::factory()->create(['snmp_version' => 'v2c', 'vendor' => 'juniper', 'model' => 'EX4300-48P', 'os_version' => '21.4R3-S2.6']);
        $walker = fn (Device $d, string $oid) => match ($oid) {
            '.1.3.6.1.4.1.12356.101.4.1.1.0' => '.1.3.6.1.4.1.12356.101.4.1.1.0 = STRING: "v7.4.5,build2702,240923 (GA.F)"',
            '.1.3.6.1.2.1.47.1.1.1.1.10.1' => '.1.3.6.1.2.1.47.1.1.1.1.10.1 = STRING: "REV 08"',
            '.1.3.6.1.2.1.47.1.1.1.1.7.120' => '.1.3.6.1.2.1.47.1.1.1.1.7.120 = STRING: "EX4300-48T"',
            default => '',
        };

        (new InterfacePoller($walker))->poll($fg);
        (new InterfacePoller($walker))->poll($jn);

        $this->assertSame('v7.2.10,build1706,240918 (GA.M)', $fg->fresh()->os_version, 'a firmware change is the identity poller\'s to record');
        $this->assertSame('21.4R3-S2.6', $jn->fresh()->os_version, 'a hardware rev must not replace the release');
        $this->assertSame('EX4300-48P', $jn->fresh()->model);
    }

    // --- One truncated "show tunnel" reply must not delete live tunnels ------------------

    public function test_a_truncated_tunnel_reply_deletes_nothing_and_closes_nothing(): void
    {
        Queue::fake();
        $device = Device::factory()->create(['role' => 'edgeconnect', 'vendor' => 'silverpeak']);
        $a = "Tunnel to_HUB-A-PRI_X(bondedTunnel_1) state\n  Admin: up\n  Oper: Up - Active\n";
        $full = $a."Tunnel to_HUB-B-PRI_X(bondedTunnel_2) state\n  Admin: up\n  Oper: Down\n"
            ."Tunnel to_HUB-C-PRI_X(bondedTunnel_3) state\n  Admin: up\n  Oper: Up - Active\n";
        $run = fn (string $out) => (new \App\Services\SshVerifier(fn () => ['show tunnel' => $out, 'show alarms' => '']))->verify($device);

        $run(str_replace('Oper: Down', 'Oper: Up - Active', $full));
        $run($full);                                   // B goes down: alert opens
        $b = Tunnel::where('tunnel_name', 'to_HUB-B-PRI_X')->first();
        $this->assertSame(1, TunnelAlert::where('tunnel_id', $b->id)->whereNull('ended_at')->count());

        $run($a);                                      // cut after block A
        $this->assertSame(3, Tunnel::where('device_id', $device->id)->count(), 'a cut-off reply deletes nothing');
        $this->assertSame(1, TunnelAlert::where('tunnel_id', $b->id)->whereNull('ended_at')->count());

        $run($a."Tunnel to_HUB-B-PRI_X(bondedTunnel_2) state\n  Adm");   // cut inside B
        $this->assertSame('down', $b->fresh()->status, 'a header-only block must not read as up');
        $this->assertSame(1, TunnelAlert::where('tunnel_id', $b->id)->whereNull('ended_at')->count());
        Queue::assertNotPushed(DeliverAlertNotification::class, fn ($j) => $j->event === 'resolved');
    }
}
