<?php

namespace Tests\Unit;

use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\CircuitMetricHistory;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceNextHop;
use App\Models\Site;
use App\Services\CircuitMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CircuitMonitorTest extends TestCase
{
    use RefreshDatabase;

    public function test_appliance_reachable_nexthop_overrides_our_failed_gateway_ping(): void
    {
        // The #113 case: our direct ICMP to the public gateway fails, but the appliance
        // reports wan0 reachable — the circuit is up, not down.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '108.188.128.1', 'interface' => 'wan0', 'status' => 'up']);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'gateway_ip' => '108.188.128.1', 'monitored_ip' => '108.188.128.1', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());

        $this->assertSame('up', $circuit->fresh()->status);
        $this->assertSame(0, CircuitAlert::whereNull('ended_at')->count(), 'no false circuit-down alert');
    }

    public function test_circuit_is_down_when_our_ping_and_the_appliance_nexthop_both_fail(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '108.188.128.1', 'interface' => 'wan0', 'status' => 'down']);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'gateway_ip' => '108.188.128.1', 'monitored_ip' => '108.188.128.1', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());

        $this->assertSame('down', $circuit->fresh()->status);
        $this->assertSame(1, CircuitAlert::whereNull('ended_at')->count());
    }

    public function test_a_live_appliance_wan_alarm_overrides_a_stale_reachable_nexthop(): void
    {
        // #209 Winter Haven: the cable modem died. The appliance raised LIVE SNMP
        // gw:<ip> + wan0 link-down alarms, but the slow SSH next-hop table still read
        // the gateway "reachable" (stale). The appliance-next-hop override must NOT
        // trust that stale row over the live SNMP WAN alarm — the circuit is DOWN.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '97.68.131.145', 'interface' => 'wan0', 'status' => 'up']);
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:196625:gw:97.68.131.145', 'severity' => 'critical', 'description' => 'Next-hop unreachable', 'first_seen_at' => now(), 'cleared_at' => null]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'gateway_ip' => '97.68.131.145', 'monitored_ip' => '97.68.131.145', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());

        $this->assertSame('down', $circuit->fresh()->status, 'a live appliance WAN alarm must not be masked by a stale reachable next-hop');
        $this->assertSame(1, CircuitAlert::whereNull('ended_at')->count(), 'the real outage opens a circuit-down alert');
    }

    public function test_an_unreachable_appliance_cannot_hold_a_circuit_up_with_stale_nexthops(): void
    {
        // #165: the SD-WAN appliance itself went unreachable, so its next-hop table is
        // frozen at the last-known "reachable". The collector's gateway ping now fails.
        // The stale next-hop must NOT force the circuit up — a dead box confirms nothing.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '173.8.45.6', 'interface' => 'wan0', 'status' => 'up']); // stale reachable
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'device-unreachable', 'severity' => 'critical', 'description' => 'Device is DOWN', 'first_seen_at' => now(), 'cleared_at' => null]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'gateway_ip' => '173.8.45.6', 'monitored_ip' => '173.8.45.6', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());

        $this->assertSame('down', $circuit->fresh()->status, 'a stale next-hop from an unreachable appliance must not hold the circuit up');
    }

    public function test_ipsla_down_alarm_also_suppresses_the_nexthop_override(): void
    {
        // The reachable-gateway-but-no-internet case: gateway ARPs up, but the
        // appliance's IP-SLA (ping 8.8.8.8 out wan0) is down — no traffic passes.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '97.68.131.145', 'interface' => 'wan0', 'status' => 'up']);
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:262189:Ping for sp-ipsla.silverpeak.cloud,8.8.8.8,8.8.4.4 on Port wan0 tunnel N/A label Broadband1', 'severity' => 'warning', 'description' => 'IP SLA monitor Down', 'first_seen_at' => now(), 'cleared_at' => null]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'gateway_ip' => '97.68.131.145', 'monitored_ip' => '97.68.131.145', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());

        $this->assertSame('down', $circuit->fresh()->status);
    }

    public function test_a_fiber_circuit_that_always_pings_up_is_down_when_the_appliance_wan_alarm_is_live(): void
    {
        // The false-healthy the ISP view exposed: a fiber/DIA circuit's ISP routes
        // upstream with NO gateway configured at the site, so its monitored IP ALWAYS
        // answers our ICMP — the ping reads "up" even during a real ISP outage. The
        // appliance's live IP-SLA-down (ping 8.8.8.8 out wan0 fails) is the SNMP-
        // authoritative signal and must win: the circuit is DOWN, so the ISP down-count,
        // dashboard, sites and topology (all read circuits.status) don't read green.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:262189:Ping for sp-ipsla.silverpeak.cloud,8.8.8.8,8.8.4.4 on Port wan0 tunnel N/A label Broadband1', 'severity' => 'warning', 'description' => 'IP SLA monitor Down', 'first_seen_at' => now(), 'cleared_at' => null]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'monitored_ip' => '8.8.8.8', 'status' => 'up', 'monitor_via' => 'icmp']);

        // Pinger ALWAYS reports up (0% loss) — the upstream-routed gateway is always reachable.
        (new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 5.0]))->check($circuit->fresh());

        $this->assertSame('down', $circuit->fresh()->status, 'a live appliance WAN alarm must override a falsely-successful ping on an upstream-routed fiber circuit');
        $this->assertSame(1, CircuitAlert::whereNull('ended_at')->count(), 'the real ISP outage opens a circuit-down alert');
    }

    public function test_a_dead_appliance_cannot_leave_an_upstream_routed_circuit_reading_up(): void
    {
        // #086 Lake Nona: the whole site was dark — appliance AND switch unreachable —
        // yet topology drew wan1 green. Both existing guards ask the APPLIANCE a
        // question, and a dead appliance answers neither: it raises no WAN alarm, so
        // applianceWanDown() reports "no evidence" and the ping-driven up sails through.
        // The Lumen fiber gateway is routed upstream by the carrier, so it answers our
        // ICMP from the ISP's side whether or not the site has service.
        //
        // Absence of a signal is not a healthy signal. An unreachable appliance
        // confirms NOTHING — including that its circuits are up.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'device-unreachable', 'severity' => 'critical', 'description' => 'Device is DOWN', 'first_seen_at' => now(), 'cleared_at' => null]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan1', 'gateway_ip' => '4.42.61.209', 'monitored_ip' => '4.42.61.209', 'status' => 'up', 'monitor_via' => 'icmp']);

        // The carrier's upstream router answers every time, exactly as in production.
        (new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 5.0]))->check($circuit->fresh());

        $this->assertSame('down', $circuit->fresh()->status, 'a circuit whose only appliance is unreachable must not read up on the strength of a collector ping');
        $this->assertSame(1, CircuitAlert::whereNull('ended_at')->count(), 'the outage opens a circuit-down alert');
    }

    public function test_a_circuit_at_a_site_with_no_appliance_stays_purely_ping_driven(): void
    {
        // A plain ICMP circuit with no appliance has only ever had its ping. The new
        // guard must not reach it, or every appliance-less circuit false-DOWNs.
        $site = Site::factory()->create();
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'monitored_ip' => '8.8.8.8', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 5.0]))->check($circuit->fresh());

        $this->assertSame('up', $circuit->fresh()->status);
    }

    public function test_one_reachable_appliance_still_speaks_for_the_site(): void
    {
        // Only a site whose appliances are ALL unreachable loses its witness. With a
        // live box still able to report, the circuit keeps its normal ping-driven path.
        $site = Site::factory()->create();
        $dead = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceAlarm::create(['device_id' => $dead->id, 'alarm_id' => 'device-unreachable', 'severity' => 'critical', 'description' => 'Device is DOWN', 'first_seen_at' => now(), 'cleared_at' => null]);
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'monitored_ip' => '8.8.8.8', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 5.0]))->check($circuit->fresh());

        $this->assertSame('up', $circuit->fresh()->status);
    }

    public function test_a_ping_up_circuit_with_no_appliance_wan_alarm_stays_up(): void
    {
        // Guard the guard: a healthy up circuit with a reachable gateway and NO appliance
        // WAN alarm must STAY up — the false-healthy fix must never false-DOWN a good circuit.
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'monitored_ip' => '8.8.8.8', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 5.0]))->check($circuit->fresh());

        $this->assertSame('up', $circuit->fresh()->status);
        $this->assertSame(0, CircuitAlert::whereNull('ended_at')->count());
    }

    public function test_a_cleared_wan_alarm_does_not_suppress_the_override(): void
    {
        // The #113 case still holds once the modem recovers: with no LIVE WAN alarm
        // (only a cleared one), the reachable next-hop legitimately overrides.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '108.188.128.1', 'interface' => 'wan0', 'status' => 'up']);
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:196625:gw:108.188.128.1', 'severity' => 'critical', 'description' => 'Next-hop unreachable', 'first_seen_at' => now()->subMinutes(10), 'cleared_at' => now()->subMinutes(5)]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'gateway_ip' => '108.188.128.1', 'monitored_ip' => '108.188.128.1', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());

        $this->assertSame('up', $circuit->fresh()->status, 'a cleared WAN alarm must not block the legitimate override');
    }

    public function test_a_flap_within_five_minutes_reopens_the_same_alert_not_a_new_ticket(): void
    {
        // M1 churn damping: a marginal WAN whose appliance next-hop toggles across SSH
        // sweeps flips the override up/down, opening+closing every cycle. A down that
        // follows a very-recent recovery must reopen the SAME ticket, not spawn a fresh
        // one (and a fresh "CRITICAL DOWN" notification) each flap.
        $circuit = Circuit::factory()->create(['status' => 'up']);
        $down = fn () => (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());
        $up = fn () => (new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 5.0]))->check($circuit->fresh());

        $down();  // opens alert
        $up();    // closes it (ended a moment ago)
        $down();  // flap → reopen the same alert, not a second ticket

        $this->assertSame(1, CircuitAlert::where('circuit_id', $circuit->id)->count(), 'a flap reuses the same ticket');
        $alert = CircuitAlert::where('circuit_id', $circuit->id)->first();
        $this->assertNull($alert->ended_at, 'the reopened alert is open again');
    }

    public function test_a_new_outage_after_a_long_gap_opens_a_fresh_ticket(): void
    {
        // The damping is only for recent flaps: a circuit that recovered long ago and
        // goes down again is a NEW outage and gets its own ticket.
        $circuit = Circuit::factory()->create(['status' => 'up']);
        $old = CircuitAlert::factory()->create([
            'circuit_id' => $circuit->id, 'started_at' => now()->subHours(2), 'ended_at' => now()->subHour(),
        ]);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit->fresh());

        $this->assertSame(2, CircuitAlert::where('circuit_id', $circuit->id)->count(), 'an outage long after recovery is a new ticket');
        $this->assertNotNull($old->fresh()->ended_at, 'the old alert stays closed');
    }

    public function test_checkall_beats_once_per_circuit_so_a_long_sweep_stays_alive(): void
    {
        // Regression: the hang watchdog once killed a slow full sweep before it
        // finished, starving every circuit late in the ordering (e.g. 243). The
        // sweep must emit a progress beat per circuit, not only when it completes.
        Circuit::factory()->count(3)->create(['monitoring_enabled' => true]);
        $monitor = new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 5.0]);

        $beats = 0;
        $monitor->checkAll(function () use (&$beats) {
            $beats++;
        });

        $this->assertSame(3, $beats, 'one heartbeat per circuit swept');
    }

    public function test_checkall_uses_the_parallel_batch_and_still_drives_alarms(): void
    {
        // One up circuit that will read down, one down circuit that will read up —
        // both measured from the batch map, not the single-host pinger.
        $goingDown = Circuit::factory()->create(['status' => 'up', 'monitored_ip' => '10.0.0.1', 'monitor_via' => 'icmp']);
        $recovering = Circuit::factory()->create(['status' => 'down', 'monitored_ip' => '10.0.0.2', 'monitor_via' => 'icmp']);
        CircuitAlert::factory()->create(['circuit_id' => $recovering->id, 'ended_at' => null]);

        $batch = [
            '10.0.0.1' => ['loss' => 100, 'rtt' => null],   // now down
            '10.0.0.2' => ['loss' => 0, 'rtt' => 8.0],      // now up
        ];
        // Single-host pinger must NOT be consulted for batchable circuits.
        $monitor = new CircuitMonitor(
            fn (string $ip) => throw new \RuntimeException("single pinger used for {$ip} — should have used the batch"),
            null,
            fn (array $ips) => $batch,
        );

        $monitor->checkAll();

        $goingDown->refresh();
        $recovering->refresh();
        $this->assertSame('down', $goingDown->status);
        $this->assertSame('up', $recovering->status);
        $this->assertDatabaseHas('circuit_alerts', ['circuit_id' => $goingDown->id, 'ended_at' => null]);
        $this->assertNotNull($recovering->alerts()->latest('started_at')->first()->ended_at);
    }

    public function test_a_circuit_that_throws_still_beats_so_the_sweep_continues(): void
    {
        Circuit::factory()->count(2)->create(['monitoring_enabled' => true]);
        // Pinger blows up → check() throws → caught per circuit; the beat must
        // still fire so one bad circuit cannot stall the whole sweep's liveness.
        $monitor = new CircuitMonitor(function (string $ip) {
            throw new \RuntimeException('ping exploded');
        });

        $beats = 0;
        $monitor->checkAll(function () use (&$beats) {
            $beats++;
        });

        $this->assertSame(2, $beats);
    }

    public function test_a_single_lossy_poll_does_not_flag_sustained_degradation(): void
    {
        // The false positive: one dropped probe (a jitter spike that recovers) must
        // NOT read as "degraded" — the median of recent polls stays at 0.
        $circuit = Circuit::factory()->create(['status' => 'up']);
        foreach ([0, 0, 20, 0, 0] as $loss) {
            (new CircuitMonitor(fn (string $ip) => ['loss' => $loss, 'rtt' => 5.0]))->check($circuit->fresh());
        }

        $this->assertSame(0, (int) $circuit->fresh()->sustained_loss_pct);
    }

    public function test_sustained_loss_flags_degradation(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'up']);
        foreach ([0, 20, 40, 20, 20] as $loss) {
            (new CircuitMonitor(fn (string $ip) => ['loss' => $loss, 'rtt' => 5.0]))->check($circuit->fresh());
        }

        $this->assertGreaterThanOrEqual(20, (int) $circuit->fresh()->sustained_loss_pct);
    }

    public function test_transition_to_down_opens_an_alert(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'up']);
        // A real outage: ping completed and reported total loss.
        $monitor = new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]);

        $monitor->check($circuit);

        $circuit->refresh();
        $this->assertSame('down', $circuit->status);
        $this->assertDatabaseHas('circuit_alerts', [
            'circuit_id' => $circuit->id,
            'ended_at' => null,
        ]);
    }

    public function test_transition_to_up_closes_the_open_alert(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'down']);
        $alert = CircuitAlert::factory()->create(['circuit_id' => $circuit->id, 'ended_at' => null]);
        $monitor = new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 12.5]);

        $monitor->check($circuit);

        $circuit->refresh();
        $alert->refresh();
        $this->assertSame('up', $circuit->status);
        $this->assertNotNull($alert->ended_at);
    }

    public function test_an_up_circuit_self_heals_a_stale_open_alert_never_seen_go_down(): void
    {
        // #024 Boca (ticket 35049308): a seeded/legacy alert (null cause) sat open on
        // a circuit that was 'up' the whole time, so the down→up edge never fired and
        // it showed false "down" for over a day. A poll that reads up must close it
        // even though the circuit never transitioned in this process.
        $circuit = Circuit::factory()->create(['status' => 'up']);
        $stale = CircuitAlert::factory()->create([
            'circuit_id' => $circuit->id, 'ended_at' => null, 'cause' => null,
        ]);
        $monitor = new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 9.0]);

        $monitor->check($circuit);

        $this->assertNotNull($stale->refresh()->ended_at, 'a stale open alert must clear once the circuit reads up');
    }

    public function test_staying_down_does_not_open_a_duplicate_alert(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'down']);
        CircuitAlert::factory()->create(['circuit_id' => $circuit->id, 'ended_at' => null]);
        $monitor = new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]);

        $monitor->check($circuit);

        $this->assertSame(1, CircuitAlert::where('circuit_id', $circuit->id)->count());
    }

    public function test_a_reachable_check_records_the_response_time(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'up']);
        $monitor = new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 18.4]);

        $monitor->check($circuit);

        $this->assertDatabaseHas('circuit_metric_history', [
            'circuit_id' => $circuit->id,
            'response_time_ms' => 18.4,
        ]);
    }

    public function test_a_timeout_records_a_null_response_time(): void
    {
        // A circuit that is genuinely unreachable: ping RAN and reported total loss.
        $circuit = Circuit::factory()->create(['status' => 'up']);
        $monitor = new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]);

        $monitor->check($circuit);

        $history = CircuitMetricHistory::where('circuit_id', $circuit->id)->first();
        $this->assertNotNull($history);
        $this->assertNull($history->response_time_ms);
    }

    public function test_a_probe_that_never_ran_grades_nothing(): void
    {
        // null from the pinger means the probe did not COMPLETE — the process would not
        // launch, or it hung and was killed. That is unmeasured, not down.
        //
        // Treating it as 100% loss took the fleet down on 15 September: queued path
        // probes loaded the collector, pings blew their timeout, and 232 of 255 circuits
        // reported down at once while every device stayed reachable.
        $circuit = Circuit::factory()->create(['status' => 'up', 'sustained_loss_pct' => 0]);
        $monitor = new CircuitMonitor(fn (string $ip) => null);

        $monitor->check($circuit);

        $circuit->refresh();
        $this->assertSame('up', $circuit->status, 'an unmeasured circuit keeps its last verdict');
        $this->assertFalse($circuit->last_measured_ok, 'but it is flagged as unmeasured');
        $this->assertNotNull($circuit->last_checked_at, 'and the attempt is still stamped');
        // No invented history row, and no alert.
        $this->assertDatabaseCount('circuit_metric_history', 0);
        $this->assertDatabaseMissing('circuit_alerts', ['circuit_id' => $circuit->id, 'ended_at' => null]);
    }

    public function test_a_measured_circuit_is_flagged_measured(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'up', 'last_measured_ok' => false]);
        $monitor = new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 9.1]);

        $monitor->check($circuit);

        $this->assertTrue($circuit->fresh()->last_measured_ok);
    }

    public function test_an_abrupt_outage_is_classified_hard_down(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'up']);
        // Prior cycles were clean (0% loss), then a sudden 100% drop.
        CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(2), 'response_time_ms' => 10, 'loss_pct' => 0]);
        CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinute(), 'response_time_ms' => 11, 'loss_pct' => 0]);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit);

        $alert = CircuitAlert::where('circuit_id', $circuit->id)->first();
        $this->assertSame('hard_down', $alert->cause);
        $this->assertSame(100, $alert->detected_loss_pct);
    }

    public function test_an_outage_after_rising_loss_is_classified_packet_loss(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'up']);
        // A brownout: loss climbing before the circuit finally drops.
        CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(2), 'response_time_ms' => 20, 'loss_pct' => 20]);
        CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinute(), 'response_time_ms' => 60, 'loss_pct' => 60]);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 100, 'rtt' => null]))->check($circuit);

        $this->assertSame('packet_loss', CircuitAlert::where('circuit_id', $circuit->id)->first()->cause);
    }

    public function test_partial_loss_stays_up_but_records_the_loss(): void
    {
        $circuit = Circuit::factory()->create(['status' => 'up']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 40, 'rtt' => 30.0]))->check($circuit);

        $circuit->refresh();
        $this->assertSame('up', $circuit->status);   // 40% loss still passes traffic
        $this->assertSame(40, $circuit->last_loss_pct);
        $this->assertSame(0, CircuitAlert::where('circuit_id', $circuit->id)->count()); // no outage
        $this->assertDatabaseHas('circuit_metric_history', ['circuit_id' => $circuit->id, 'loss_pct' => 40]);
    }

    public function test_checkall_isolates_a_failing_circuit_from_the_rest(): void
    {
        $goodCircuit = Circuit::factory()->create(['status' => 'up', 'monitored_ip' => '10.0.0.1']);
        $badCircuit = Circuit::factory()->create(['status' => 'up', 'monitored_ip' => '10.0.0.2']);

        $monitor = new CircuitMonitor(function (string $ip) {
            if ($ip === '10.0.0.2') {
                throw new \RuntimeException('unreachable');
            }

            return ['loss' => 0, 'rtt' => 9.0];
        });

        $monitor->checkAll();

        $goodCircuit->refresh();
        $badCircuit->refresh();

        // The bad circuit's check throws before it can update status, so it
        // stays at its prior value — checkAll() logs and continues rather
        // than crashing the whole batch or leaving the good circuit unchecked.
        $this->assertSame('up', $goodCircuit->status);
        $this->assertSame('up', $badCircuit->status);
    }

    public function test_sdwan_circuit_takes_up_down_from_the_wan_ping_and_loss_from_the_gateway(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $circuit = Circuit::factory()->create([
            'site_id' => $site->id, 'status' => 'down', 'monitored_ip' => '24.142.200.225',
            'monitor_via' => 'sdwan', 'wan_interface' => 'wan0', 'ping_target' => '8.8.8.8',
        ]);

        $icmpTo = null;
        $sdwanArgs = null;
        $monitor = new CircuitMonitor(
            function ($ip) use (&$icmpTo) {
                $icmpTo = $ip;

                return ['loss' => 20, 'rtt' => 31.0];   // the gateway: some drops
            },
            function ($dev, $wan, $target) use (&$sdwanArgs) {
                $sdwanArgs = [$dev->id, $wan, $target];

                return 12.0;
            },
        );

        $monitor->check($circuit);

        $this->assertSame([$edge->id, 'wan0', '8.8.8.8'], $sdwanArgs);
        $this->assertSame('24.142.200.225', $icmpTo, 'the gateway is still pinged for the graph');
        $c = $circuit->fresh();
        $this->assertSame('up', $c->status);            // the WAN ping replied
        $this->assertEquals(20, $c->last_loss_pct);     // loss is the gateway's
        $this->assertEquals(31.0, CircuitMetricHistory::where('circuit_id', $c->id)->latest('id')->value('response_time_ms'));
    }

    public function test_sdwan_circuit_is_down_when_the_wan_ping_fails_though_the_gateway_answers(): void
    {
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        // A reachable next-hop must not overrule a measured dead path either.
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitored_ip' => '24.142.200.225', 'gateway_ip' => '24.142.200.225', 'monitor_via' => 'sdwan', 'wan_interface' => 'wan0']);
        DeviceNextHop::create(['device_id' => Device::first()->id, 'ip_address' => '24.142.200.225', 'interface' => 'wan0', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        $monitor = new CircuitMonitor(fn () => ['loss' => 0, 'rtt' => 8.0], fn () => null);

        $monitor->check($circuit);

        $this->assertSame('down', $circuit->fresh()->status);
        $this->assertEquals(100, $circuit->fresh()->last_loss_pct);
    }

    public function test_sdwan_circuit_holds_its_state_when_the_wan_ping_cannot_run(): void
    {
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $down = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'down', 'monitored_ip' => '24.142.200.225', 'monitor_via' => 'sdwan', 'wan_interface' => 'wan0']);
        $monitor = new CircuitMonitor(fn () => ['loss' => 0, 'rtt' => 8.0], fn () => throw new \RuntimeException('SSH login failed'));

        $monitor->check($down);

        $this->assertSame('down', $down->fresh()->status, 'a gateway reply must not flip an SD-WAN circuit up');
    }

    public function test_sdwan_circuit_behind_nat_reads_no_loss_when_the_path_is_up(): void
    {
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitored_ip' => '131.148.59.234', 'monitor_via' => 'sdwan', 'wan_interface' => 'wan0']);
        $monitor = new CircuitMonitor(fn () => ['loss' => 100, 'rtt' => null], fn () => 14.0);

        $monitor->check($circuit);

        $this->assertSame('up', $circuit->fresh()->status);
        $this->assertEquals(0, $circuit->fresh()->last_loss_pct);
    }

    /** SC181: gateway pings fine, no WAN alarm, but tunnels are down and wan0 passes nothing. */
    private function deadPathScene(?string $tunnelAlarm = 'ec:65537:Tunnel'): array
    {
        \Illuminate\Support\Facades\Cache::flush();
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        if ($tunnelAlarm) {
            DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => $tunnelAlarm, 'severity' => 'critical', 'description' => 'Many tunnels to remote sites are down', 'first_seen_at' => now(), 'cleared_at' => null]);
        }
        $cable = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitor_via' => 'icmp', 'wan_interface' => 'wan0', 'monitored_ip' => '24.142.200.225', 'gateway_ip' => '24.142.200.225']);

        return [$edge, $cable];
    }

    public function test_a_dead_wan_path_is_down_even_when_the_carrier_gateway_answers(): void
    {
        [$edge, $cable] = $this->deadPathScene();
        $asked = [];
        $monitor = new CircuitMonitor(fn () => ['loss' => 0, 'rtt' => 9.0], function ($d, $wan, $target) use (&$asked) {
            $asked[] = [$d->id, $wan, $target];

            return null;   // measured: no reply out of wan0
        });

        $monitor->check($cable);

        $this->assertSame([[$edge->id, 'wan0', '8.8.8.8']], $asked);
        $this->assertSame('down', $cable->fresh()->status);
    }

    public function test_a_wan_that_still_passes_traffic_stays_up_under_a_tunnel_alarm(): void
    {
        [, $cable] = $this->deadPathScene();
        $monitor = new CircuitMonitor(fn () => ['loss' => 0, 'rtt' => 9.0], fn () => 21.0);

        $monitor->check($cable);

        $this->assertSame('up', $cable->fresh()->status);
    }

    public function test_a_path_check_that_could_not_run_is_not_an_outage(): void
    {
        [, $cable] = $this->deadPathScene();
        $monitor = new CircuitMonitor(fn () => ['loss' => 0, 'rtt' => 9.0], fn () => throw new \RuntimeException('SSH login failed'));

        $monitor->check($cable);

        $this->assertSame('up', $cable->fresh()->status);
    }

    public function test_no_path_check_without_a_tunnel_alarm_or_for_a_quality_breach(): void
    {
        foreach ([null, 'ec:65538:to_HQ-ECH01_BB-DIA1'] as $alarm) {
            [$edge, $cable] = $this->deadPathScene($alarm);
            if ($alarm) {
                DeviceAlarm::where('device_id', $edge->id)->update(['description' => 'Tunnel latency exceeds threshold']);
            }
            $asked = 0;
            $monitor = new CircuitMonitor(fn () => ['loss' => 0, 'rtt' => 9.0], function () use (&$asked) {
                $asked++;

                return null;
            });

            $monitor->check($cable);

            $this->assertSame(0, $asked);
            $this->assertSame('up', $cable->fresh()->status);
        }
    }

    public function test_path_checks_are_cached_and_budgeted_per_sweep(): void
    {
        [$edge, $cable] = $this->deadPathScene();
        $site = $cable->site_id;
        for ($i = 0; $i < CircuitMonitor::PATH_CHECKS_PER_SWEEP + 3; $i++) {
            Circuit::factory()->create(['site_id' => $site, 'status' => 'up', 'monitor_via' => 'icmp', 'wan_interface' => 'wan'.($i + 1), 'monitored_ip' => '10.9.9.'.($i + 1)]);
        }
        $asked = 0;
        $monitor = new CircuitMonitor(fn () => ['loss' => 0, 'rtt' => 9.0], function () use (&$asked) {
            $asked++;

            return 5.0;
        });

        $monitor->checkAll();
        $this->assertSame(CircuitMonitor::PATH_CHECKS_PER_SWEEP, $asked);

        $monitor->checkAll();   // the rest are asked next sweep; the first six come from cache
        $this->assertSame(CircuitMonitor::PATH_CHECKS_PER_SWEEP + 4, $asked);
    }

    public function test_an_sdwan_ping_that_could_not_run_grades_nothing(): void
    {
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitor_via' => 'sdwan', 'wan_interface' => 'wan0']);
        $monitor = new CircuitMonitor(fn () => null, fn () => throw new \RuntimeException('SSH login failed'));

        $monitor->check($circuit);

        $this->assertSame('up', $circuit->fresh()->status);
        $this->assertFalse((bool) $circuit->fresh()->last_measured_ok);
    }

    public function test_the_sweep_does_not_grade_a_circuit_the_batch_never_measured(): void
    {
        // checkAll() goes through measure(), NOT check(). Guarding only check() is why
        // the 15 September fix changed nothing in production: every batch entry was
        // null (no ICMP left the host at all — tcpdump showed zero echo requests in a
        // 70-second window) and measure() turned each one into 100% loss, reporting
        // 232 of 255 circuits down while manual pings to the same addresses returned 0%.
        $circuit = Circuit::factory()->create([
            'status' => 'up', 'monitor_via' => 'icmp', 'monitoring_enabled' => true,
            'sustained_loss_pct' => 0,
        ]);

        $monitor = new CircuitMonitor(
            fn (string $ip) => ['loss' => 0, 'rtt' => 5.0],
            null,
            // The batch ran but could not measure this address.
            fn (array $ips) => array_fill_keys($ips, null),
        );

        $monitor->checkAll();

        $circuit->refresh();
        $this->assertSame('up', $circuit->status, 'an unmeasured circuit keeps its last verdict');
        $this->assertFalse($circuit->last_measured_ok);
        // No invented reading.
        $this->assertDatabaseCount('circuit_metric_history', 0);
        $this->assertDatabaseMissing('circuit_alerts', ['circuit_id' => $circuit->id, 'ended_at' => null]);
    }

    public function test_the_sweep_still_opens_an_outage_on_a_real_total_loss(): void
    {
        // The batch measured it and it is genuinely unreachable — that must still alarm.
        $circuit = Circuit::factory()->create([
            'status' => 'up', 'monitor_via' => 'icmp', 'monitoring_enabled' => true,
        ]);

        $monitor = new CircuitMonitor(
            fn (string $ip) => ['loss' => 100, 'rtt' => null],
            null,
            fn (array $ips) => array_fill_keys($ips, ['loss' => 100, 'rtt' => null]),
        );

        $monitor->checkAll();

        $circuit->refresh();
        $this->assertSame('down', $circuit->status);
        $this->assertTrue($circuit->last_measured_ok);
        $this->assertDatabaseHas('circuit_alerts', ['circuit_id' => $circuit->id, 'ended_at' => null]);
    }
}
