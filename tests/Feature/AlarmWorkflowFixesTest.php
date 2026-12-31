<?php

namespace Tests\Feature;

use App\Jobs\DeliverAlertNotification;
use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\Site;
use App\Models\User;
use App\Services\FortiGateLogAlarms;
use App\Services\TunnelCorrelation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * What a person does to an alarm must not be reported as something the network did,
 * and one fault must not hide alarms it does not explain.
 */
class AlarmWorkflowFixesTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> the events of the notifications queued so far */
    private function events(): array
    {
        return Queue::pushed(DeliverAlertNotification::class)->map(fn ($j) => $j->event)->values()->all();
    }

    // ── Circuit outage cleared by hand ──────────────────────────────────────

    public function test_an_action_on_a_hand_cleared_still_down_circuit_opens_no_second_outage(): void
    {
        Queue::fake();
        $analyst = User::factory()->create(['role' => 'analyst']);
        $circuit = Circuit::factory()->create(['status' => 'down', 'monitoring_enabled' => true, 'last_checked_at' => now()]);
        CircuitAlert::create(['circuit_id' => $circuit->id, 'started_at' => now()->subHour()]);

        $this->actingAs($analyst)->postJson("/api/circuits/{$circuit->id}/clear", ['note' => 'carrier maintenance'])->assertOk();

        $this->actingAs($analyst)->postJson("/api/circuits/{$circuit->id}/ticket", ['ticket_number' => 'ISP-900'])->assertStatus(409);
        $this->actingAs($analyst)->postJson("/api/circuits/{$circuit->id}/acknowledge", ['note' => 'n'])->assertStatus(409);
        $this->actingAs($analyst)->postJson("/api/circuits/{$circuit->id}/dispatch", ['dispatch_at' => now()->addDay()->toIso8601String()])->assertStatus(409);
        $this->actingAs($analyst)->postJson("/api/circuits/{$circuit->id}/clear", ['note' => 'again'])->assertStatus(409);

        $this->assertSame(1, CircuitAlert::count(), 'no second outage row');
        $this->assertSame(['open'], $this->events(), 'the one page is the original outage');
    }

    public function test_a_down_circuit_with_no_outage_on_record_still_gets_one(): void
    {
        Queue::fake();
        $analyst = User::factory()->create(['role' => 'analyst']);
        $circuit = Circuit::factory()->create(['status' => 'down', 'monitoring_enabled' => true, 'last_checked_at' => now()]);
        // An earlier outage the monitor closed itself does not stand in the way.
        CircuitAlert::create(['circuit_id' => $circuit->id, 'started_at' => now()->subDays(3), 'ended_at' => now()->subDays(2)]);

        $this->actingAs($analyst)->postJson("/api/circuits/{$circuit->id}/ticket", ['ticket_number' => 'ISP-901'])->assertOk();
        $this->actingAs($analyst)->postJson("/api/circuits/{$circuit->id}/acknowledge", ['note' => 'n'])->assertOk();

        $this->assertSame(1, CircuitAlert::whereNull('ended_at')->count(), 'both actions share one open outage');
    }

    // ── Device alarm cleared by hand ────────────────────────────────────────

    public function test_clearing_a_device_alarm_by_hand_does_not_announce_a_recovery(): void
    {
        Queue::fake();
        $analyst = User::factory()->create(['role' => 'analyst']);
        $alarm = DeviceAlarm::factory()->create(['alarm_id' => 'device-unreachable', 'severity' => 'critical', 'description' => 'Device is DOWN']);

        $this->actingAs($analyst)->postJson("/api/alarms/{$alarm->id}/clear", ['note' => 'known power work'])->assertOk();

        $this->assertNotNull($alarm->fresh()->cleared_at);
        $this->assertSame(['open'], $this->events(), 'no RESOLVED for a device nobody saw recover');
    }

    public function test_a_measured_device_recovery_still_announces_resolved(): void
    {
        Queue::fake();
        $alarm = DeviceAlarm::factory()->create(['alarm_id' => 'device-unreachable', 'severity' => 'critical', 'description' => 'Device is DOWN']);

        $alarm->update(['cleared_at' => now(), 'cleared_manually' => false]);

        $this->assertSame(['open', 'resolved'], $this->events());
    }

    // ── Tunnel alarms under a down circuit ──────────────────────────────────

    /** @return array{0: Device, 1: Site} the hub that carries the symptoms, and the spoke site */
    private function hubAndSpoke(): array
    {
        $hub = Device::factory()->create(['site_id' => Site::factory()->create(['name' => 'Test Hub'])->id, 'role' => 'edgeconnect', 'name' => 'XX0001-HUB900_SDW']);
        $spokeSite = Site::factory()->create(['name' => 'Test Branch SC900']);
        Device::factory()->create(['site_id' => $spokeSite->id, 'role' => 'edgeconnect', 'name' => 'XX0002-SC900_SDW']);

        return [$hub, $spokeSite];
    }

    private function tunnelAlarm(Device $hub, string $wans): int
    {
        return DeviceAlarm::factory()->create(['device_id' => $hub->id, 'alarm_id' => "ec:65537:to_XX0002-SC900_{$wans}", 'severity' => 'critical', 'description' => 'Tunnel state is Down'])->id;
    }

    public function test_a_circuit_paused_while_down_suppresses_no_tunnel_alarm(): void
    {
        [$hub, $spokeSite] = $this->hubAndSpoke();
        Circuit::factory()->create(['site_id' => $spokeSite->id, 'status' => 'down', 'monitoring_enabled' => false, 'wan_interface' => 'wan1']);
        $this->tunnelAlarm($hub, 'wan1-wan1');

        $out = (new TunnelCorrelation)->analyze();

        $this->assertSame([], $out['suppressed_alarm_ids']);
        $this->assertSame([], $out['incidents']);
    }

    public function test_only_tunnels_riding_the_down_circuit_are_suppressed(): void
    {
        [$hub, $spokeSite] = $this->hubAndSpoke();
        Circuit::factory()->create(['site_id' => $spokeSite->id, 'status' => 'up', 'monitoring_enabled' => true, 'wan_interface' => 'wan1']);
        Circuit::factory()->create(['site_id' => $spokeSite->id, 'status' => 'down', 'monitoring_enabled' => true, 'wan_interface' => 'wan2']);
        $overUp = $this->tunnelAlarm($hub, 'wan1-wan1');
        $overDown = $this->tunnelAlarm($hub, 'wan1-wan2');

        $out = (new TunnelCorrelation)->analyze();

        $this->assertSame([$overDown], $out['suppressed_alarm_ids'], 'the tunnel over the healthy circuit stays visible');
        $this->assertSame(1, $out['incidents'][0]['affected_total']);
        $this->assertSame('circuit down', $out['incidents'][0]['reason']);
    }

    public function test_a_tunnel_whose_circuit_cannot_be_told_is_kept_while_another_circuit_is_up(): void
    {
        [$hub, $spokeSite] = $this->hubAndSpoke();
        $up = Circuit::factory()->create(['site_id' => $spokeSite->id, 'status' => 'up', 'monitoring_enabled' => true, 'wan_interface' => 'wan1']);
        Circuit::factory()->create(['site_id' => $spokeSite->id, 'status' => 'down', 'monitoring_enabled' => true, 'wan_interface' => 'wan2']);
        $id = $this->tunnelAlarm($hub, 'DIA1-DIA1');   // labels that match no circuit on record

        $this->assertSame([], (new TunnelCorrelation)->analyze()['suppressed_alarm_ids']);

        // With every circuit at the site down, the outage explains the tunnel.
        $up->update(['status' => 'down']);
        $this->assertSame([$id], (new TunnelCorrelation)->analyze()['suppressed_alarm_ids']);
    }

    public function test_an_unreachable_edge_still_suppresses_every_tunnel_to_the_site(): void
    {
        [$hub, $spokeSite] = $this->hubAndSpoke();
        Circuit::factory()->create(['site_id' => $spokeSite->id, 'status' => 'up', 'monitoring_enabled' => true, 'wan_interface' => 'wan1']);
        $spoke = Device::where('site_id', $spokeSite->id)->first();
        DeviceAlarm::factory()->create(['device_id' => $spoke->id, 'alarm_id' => 'device-unreachable', 'severity' => 'critical', 'description' => 'Device is DOWN']);
        $a = $this->tunnelAlarm($hub, 'wan1-wan1');
        $b = $this->tunnelAlarm($hub, 'wan2-wan2');

        $out = (new TunnelCorrelation)->analyze();

        $this->assertEqualsCanonicalizing([$a, $b], $out['suppressed_alarm_ids']);
        $this->assertSame('edge unreachable', $out['incidents'][0]['reason']);
    }

    // ── Carrier mail is plain text ──────────────────────────────────────────

    public function test_the_carrier_mail_body_is_not_html_escaped(): void
    {
        $body = "Site: R&D \"Annex\" <Bldg 2>\nIt's down.";

        $this->assertSame($body, trim(view('mail.nora-request', ['bodyText' => $body])->render()));
    }

    // ── FortiGate log fields ────────────────────────────────────────────────

    public function test_a_logdesc_after_an_outside_written_field_raises_nothing(): void
    {
        $fw = Device::factory()->create(['site_id' => Site::factory()->create()->id, 'name' => 'XX0001-SC900-FW', 'vendor' => 'fortigate', 'role' => 'firewall', 'status' => 'active']);
        // The sender chose the text between the firewall's own quotes of from= / call_id=.
        $mail = 'date=2026-12-30 time=10:00:00 logid="0510020503" type="utm" subtype="emailfilter" level="notice" vd="root" from="x" logdesc="license expired" to="user@example.test"';
        $voip = 'date=2026-12-30 time=10:00:01 logid="0814044032" type="utm" subtype="voip" level="notice" vd="root" call_id="x" logdesc="license expired" action="permit"';

        foreach ([$mail, $voip] as $line) {
            $this->assertArrayNotHasKey('logdesc', FortiGateLogAlarms::parseFields($line));
            $this->assertNull(FortiGateLogAlarms::evaluate($fw, $line));
        }
        $this->assertSame(0, DeviceAlarm::count());

        // The firewall's own event line, logdesc ahead of any free text, still alarms.
        $alarm = FortiGateLogAlarms::evaluate($fw, 'date=2026-12-30 logid="0100022921" type="event" subtype="system" level="critical" vd="root" logdesc="DNS server unreachable" name="10.24.9.1"');
        $this->assertSame('fgl:dns-unreachable', $alarm?->alarm_id);
    }
}
