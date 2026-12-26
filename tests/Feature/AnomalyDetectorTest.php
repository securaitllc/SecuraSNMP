<?php

namespace Tests\Feature;

use App\Models\Anomaly;
use App\Models\Circuit;
use App\Models\CircuitMetricHistory;
use App\Models\Device;
use App\Models\DeviceHealthHistory;
use App\Models\DeviceInterface;
use App\Models\InterfaceMetricHistory;
use App\Models\Site;
use App\Services\AnomalyDetector;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnomalyDetectorTest extends TestCase
{
    use RefreshDatabase;

    public function test_robust_z_and_sustained_detection(): void
    {
        $base = array_merge(array_fill(0, 20, 100.0), [98.0, 102.0, 101.0, 99.0]);

        $this->assertGreaterThan(50, AnomalyDetector::robustZ($base, 900.0));       // clear spike
        $this->assertLessThan(1, abs(AnomalyDetector::robustZ($base, 103.0)));      // within noise
        $this->assertNull(AnomalyDetector::robustZ([1, 2, 3], 99.0));               // too few to judge

        $this->assertSame('spike', AnomalyDetector::sustained($base, [880.0, 905.0, 890.0])['direction']);
        $this->assertNull(AnomalyDetector::sustained($base, [880.0, 101.0, 890.0])); // one normal → not sustained
        // drops don't count for spikes-only metrics (discards / latency)
        $this->assertNull(AnomalyDetector::sustained($base, [2.0, 1.0, 3.0], spikesOnly: true));

        // A near-zero baseline can't explode the z to ~1e15 — it is clamped to a sane 100
        // (a "from-zero" breach reads off-scale without the meaningless +1000σ).
        $flat = array_fill(0, 20, 0.0);
        $this->assertSame(100.0, AnomalyDetector::robustZ($flat, 2_500_000_000.0));
    }

    public function test_idle_interface_throughput_is_not_flagged(): void
    {
        // An interface idle for its whole baseline (near-zero octets) then carrying
        // traffic is NORMAL use, not an anomaly — this was the fleet-wide false-positive
        // (zero baseline → 1e15 z). No throughput anomaly should open.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 1_000_000_000]);
        foreach (range(1, 22) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 500, 'out_octets_delta' => 500, 'in_discards_delta' => 0, 'out_discards_delta' => 0]);
        }
        foreach ([2_500_000_000, 2_400_000_000, 2_600_000_000] as $j => $v) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(3 - $j), 'status' => 'up',
                'in_octets_delta' => $v, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0]);
        }

        (new AnomalyDetector)->scanInterface($if->id);
        $this->assertSame(0, Anomaly::open()->where('metric', 'throughput')->count());
    }

    public function test_busy_baseline_throughput_spike_opens(): void
    {
        // A port carrying real sustained load (well above the idle floor) that then
        // spikes 10× IS a throughput anomaly. z is bounded, not 1e15.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 1_000_000_000]);
        foreach (range(1, 22) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 300_000_000 + ($i % 3) * 1_000_000, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0]);
        }
        foreach ([3_000_000_000, 3_100_000_000, 2_950_000_000] as $j => $v) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(3 - $j), 'status' => 'up',
                'in_octets_delta' => $v, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0]);
        }

        (new AnomalyDetector)->scanInterface($if->id);
        $hit = Anomaly::open()->where('metric', 'throughput')->where('entity_id', $if->id)->first();
        $this->assertNotNull($hit);
        $this->assertLessThanOrEqual(1000.0, (float) $hit->z_score);
    }

    public function test_the_hour_matched_baseline_survives_midnight(): void
    {
        // This is why the suite failed the first time it ran after 00:00 UTC: the
        // hour filter measured 23:00 as twenty-three hours from 00:00, discarded the
        // whole evening baseline, and left the detector comparing the spike against
        // itself. Detection went dead for an hour every night and looked like calm.
        Carbon::setTestNow(Carbon::parse('2026-05-14 00:05:00'));

        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 1_000_000_000]);
        foreach (range(1, 22) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 300_000_000 + ($i % 3) * 1_000_000, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0]);
        }
        foreach ([3_000_000_000, 3_100_000_000, 2_950_000_000] as $j => $v) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(3 - $j), 'status' => 'up',
                'in_octets_delta' => $v, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0]);
        }

        (new AnomalyDetector)->scanInterface($if->id);

        $this->assertNotNull(
            Anomaly::open()->where('metric', 'throughput')->where('entity_id', $if->id)->first(),
            'a 10x spike five minutes after midnight is the same anomaly it is at noon'
        );

        Carbon::setTestNow();
    }

    public function test_discards_are_scanned_even_when_speed_is_unknown(): void
    {
        // A port whose speed SNMP never reported (speed_bps 0) still discards packets;
        // the fleet scan must not skip it (it used to require speed_bps > 0).
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 0]);
        foreach (range(1, 20) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0]);
        }
        foreach ([80, 90, 85] as $j => $v) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(3 - $j), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => $v, 'out_discards_delta' => 0]);
        }

        (new AnomalyDetector)->scanInterfaces();

        $this->assertDatabaseHas('anomalies', ['entity_type' => 'interface', 'entity_id' => $if->id, 'metric' => 'discards', 'resolved_at' => null]);
    }

    public function test_a_port_that_always_discards_still_raises_an_anomaly(): void
    {
        // The HQ firewall LAG tail-dropped ~1.8% of every packet for five weeks. Because
        // it had ALWAYS done so, the port's own median was ~14,700 a poll, the z-score
        // sat at zero, and no row ever appeared. A flat-but-terrible port is exactly the
        // case the relative test is blind to.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 0]);
        foreach (range(1, 23) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0,
                // Dead flat at a high rate: no deviation to detect, ever.
                'out_discards_delta' => 14_700 + ($i % 3) * 10]);
        }

        (new AnomalyDetector)->scanInterfaces();

        $this->assertDatabaseHas('anomalies', [
            'entity_type' => 'interface', 'entity_id' => $if->id, 'metric' => 'discards',
            'direction' => 'spike', 'resolved_at' => null,
            // Discards should be zero — the port's own history is not the expectation.
            'baseline' => 0.0,
        ]);
    }

    public function test_discards_a_multicast_count_explains_are_not_congestion(): void
    {
        // An EdgeConnect WAN port on a shared bridge declines multicast by design, and
        // the counters come out identical:  RX mcast 1759152 / RX discards 1759152.
        // Reading the discard counter alone made 150 of 172 open findings on this fleet
        // artifacts of normal multicast handling.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 0]);
        foreach (range(1, 23) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'out_discards_delta' => 0,
                'in_discards_delta' => 4_000, 'in_multicast_delta' => 4_000]);
        }

        (new AnomalyDetector)->scanInterfaces();

        $this->assertDatabaseMissing('anomalies', ['entity_type' => 'interface', 'entity_id' => $if->id, 'metric' => 'discards']);
    }

    public function test_discards_beyond_the_multicast_count_still_fire(): void
    {
        // Only what multicast accounts for is excused. A port dropping far more than it
        // received in multicast is dropping traffic, and must still surface.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 0]);
        foreach (range(1, 23) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'out_discards_delta' => 0,
                'in_discards_delta' => 20_000, 'in_multicast_delta' => 4_000]);
        }

        (new AnomalyDetector)->scanInterfaces();

        $this->assertDatabaseHas('anomalies', [
            'entity_type' => 'interface', 'entity_id' => $if->id, 'metric' => 'discards', 'resolved_at' => null,
        ]);
    }

    public function test_a_port_discarding_below_the_floor_stays_quiet(): void
    {
        // 178 of 24,268 fleet interfaces sit in the 50-499 band. They are ordinary and
        // must not each become a row, or the absolute floor just trades one blind spot
        // for a feed nobody reads.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 0]);
        foreach (range(1, 23) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 343]);
        }

        (new AnomalyDetector)->scanInterfaces();

        $this->assertDatabaseMissing('anomalies', ['entity_type' => 'interface', 'entity_id' => $if->id, 'metric' => 'discards']);
    }

    public function test_one_bad_poll_on_a_clean_port_is_not_sustained(): void
    {
        // A single burst is not a fault. All of the last SUSTAIN polls must clear the
        // floor, or a momentary spike on an otherwise clean port raises a row.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 0]);
        foreach (range(1, 22) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0]);
        }
        InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now(), 'status' => 'up',
            'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 90_000]);

        (new AnomalyDetector)->scanInterfaces();

        $this->assertDatabaseMissing('anomalies', ['entity_type' => 'interface', 'entity_id' => $if->id, 'metric' => 'discards']);
    }

    public function test_interface_errors_are_scanned_as_an_anomaly(): void
    {
        // A sustained interface-error rate above the port's own (flat, ~0) baseline is a
        // bad-cable / bad-optic / duplex-mismatch signal — it must surface as an anomaly,
        // just like discards. Previously errors were recorded but never analyzed.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 0]);
        foreach (range(1, 20) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0, 'in_errors_delta' => 0, 'out_errors_delta' => 0]);
        }
        foreach ([120, 140, 130] as $j => $v) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(3 - $j), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0, 'in_errors_delta' => $v, 'out_errors_delta' => 0]);
        }

        (new AnomalyDetector)->scanInterfaces();

        $this->assertDatabaseHas('anomalies', ['entity_type' => 'interface', 'entity_id' => $if->id, 'metric' => 'errors', 'resolved_at' => null]);
    }

    public function test_a_trivial_error_blip_is_ignored(): void
    {
        // A few CRC errors (below the floor) are noise, not an anomaly.
        $if = DeviceInterface::factory()->create(['status' => 'up', 'speed_bps' => 0]);
        foreach (range(1, 20) as $i) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(25 - $i), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0, 'in_errors_delta' => 0, 'out_errors_delta' => 0]);
        }
        foreach ([2, 3, 1] as $j => $v) {
            InterfaceMetricHistory::create(['device_interface_id' => $if->id, 'recorded_at' => now()->subMinutes(3 - $j), 'status' => 'up',
                'in_octets_delta' => 0, 'out_octets_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0, 'in_errors_delta' => $v, 'out_errors_delta' => 0]);
        }

        (new AnomalyDetector)->scanInterfaces();

        $this->assertDatabaseMissing('anomalies', ['entity_type' => 'interface', 'entity_id' => $if->id, 'metric' => 'errors']);
    }

    public function test_resolve_stale_closes_impossible_and_orphaned_anomalies(): void
    {
        // Impossible z (pre-clamp artifact) → resolved immediately.
        $huge = Anomaly::create(['entity_type' => 'interface', 'entity_id' => 1, 'metric' => 'throughput', 'direction' => 'spike',
            'baseline' => 0, 'observed' => 9e9, 'z_score' => 6.4e12, 'detected_at' => now(), 'last_seen_at' => now()]);
        // Orphaned (entity left the scan set → untouched for >3 sweeps) → resolved.
        $orphan = Anomaly::create(['entity_type' => 'interface', 'entity_id' => 2, 'metric' => 'discards', 'direction' => 'spike',
            'baseline' => 0, 'observed' => 80, 'z_score' => 40, 'detected_at' => now()->subHours(2), 'last_seen_at' => now()->subHours(2)]);
        // Live + sane → left open.
        $live = Anomaly::create(['entity_type' => 'circuit', 'entity_id' => 3, 'metric' => 'latency', 'direction' => 'spike',
            'baseline' => 10, 'observed' => 120, 'z_score' => 25, 'detected_at' => now(), 'last_seen_at' => now()]);

        $n = (new AnomalyDetector)->resolveStale(1800); // 3 × 600s
        $this->assertSame(2, $n);
        $this->assertNotNull($huge->fresh()->resolved_at);
        $this->assertNotNull($orphan->fresh()->resolved_at);
        $this->assertNull($live->fresh()->resolved_at);
    }

    public function test_circuit_packet_loss_anomaly_opens(): void
    {
        // Loss normally 0; a sustained jump to ~8% is the drop signal the NOC watches.
        $circuit = Circuit::factory()->create(['site_id' => Site::factory()->create()->id, 'monitoring_enabled' => true]);
        foreach (range(1, 20) as $i) {
            CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(30 - $i), 'response_time_ms' => 10, 'loss_pct' => 0]);
        }
        foreach ([8.0, 9.0, 7.5] as $j => $v) {
            CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(3 - $j), 'response_time_ms' => 11, 'loss_pct' => $v]);
        }

        (new AnomalyDetector)->scanCircuit($circuit->id);
        $this->assertDatabaseHas('anomalies', ['entity_type' => 'circuit', 'entity_id' => $circuit->id, 'metric' => 'loss', 'resolved_at' => null]);

        // A sub-1% blip must NOT flag.
        $c2 = Circuit::factory()->create(['site_id' => Site::factory()->create()->id, 'monitoring_enabled' => true]);
        foreach (range(1, 20) as $i) {
            CircuitMetricHistory::create(['circuit_id' => $c2->id, 'recorded_at' => now()->subMinutes(30 - $i), 'response_time_ms' => 10, 'loss_pct' => 0]);
        }
        foreach ([0.3, 0.4, 0.2] as $j => $v) {
            CircuitMetricHistory::create(['circuit_id' => $c2->id, 'recorded_at' => now()->subMinutes(3 - $j), 'response_time_ms' => 10, 'loss_pct' => $v]);
        }
        (new AnomalyDetector)->scanCircuit($c2->id);
        $this->assertSame(0, Anomaly::open()->where('entity_id', $c2->id)->where('metric', 'loss')->count());
    }

    public function test_a_dead_sdwan_path_is_an_anomaly_even_while_the_gateway_pings_clean(): void
    {
        // SC181 shape: the carrier gateway answers every ping; out the WAN port nothing does.
        $circuit = Circuit::factory()->create(['site_id' => Site::factory()->create()->id, 'monitoring_enabled' => true]);
        foreach (range(1, 20) as $i) {
            CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(30 - $i), 'response_time_ms' => 10, 'loss_pct' => 0]);
            \App\Models\CircuitPathMetric::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(30 - $i), 'loss_pct' => 0, 'rtt_ms' => 20]);
        }
        foreach ([2, 1] as $m) {
            \App\Models\CircuitPathMetric::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes($m), 'loss_pct' => 100, 'rtt_ms' => null]);
        }

        (new AnomalyDetector)->scanCircuit($circuit->id);

        $this->assertDatabaseHas('anomalies', ['entity_type' => 'circuit', 'entity_id' => $circuit->id, 'metric' => 'path_loss', 'resolved_at' => null]);
        $this->assertSame(0, Anomaly::open()->where('entity_id', $circuit->id)->where('metric', 'loss')->count(), 'the gateway series is clean');

        // The path answers again: the finding resolves.
        foreach ([1, 1] as $m) {
            \App\Models\CircuitPathMetric::create(['circuit_id' => $circuit->id, 'recorded_at' => now(), 'loss_pct' => 0, 'rtt_ms' => 21]);
        }
        (new AnomalyDetector)->scanCircuit($circuit->id);
        $this->assertSame(0, Anomaly::open()->where('entity_id', $circuit->id)->where('metric', 'path_loss')->count());
    }

    public function test_path_loss_is_dropped_when_real_traffic_crossed_clean(): void
    {
        $circuit = Circuit::factory()->create(['site_id' => Site::factory()->create()->id, 'monitoring_enabled' => true]);
        $circuit->forceFill(['transport_loss_pct' => 0, 'transport_measured_at' => now()])->save();
        foreach (range(1, 20) as $i) {
            \App\Models\CircuitPathMetric::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(30 - $i), 'loss_pct' => 0, 'rtt_ms' => 20]);
        }
        foreach ([2, 1] as $m) {
            \App\Models\CircuitPathMetric::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes($m), 'loss_pct' => 66.67, 'rtt_ms' => 20]);
        }

        (new AnomalyDetector)->scanCircuit($circuit->id);

        $this->assertSame(0, Anomaly::open()->where('entity_id', $circuit->id)->where('metric', 'path_loss')->count());
    }

    public function test_circuit_findings_flag_after_two_polls(): void
    {
        $circuit = Circuit::factory()->create(['site_id' => Site::factory()->create()->id, 'monitoring_enabled' => true]);
        foreach (range(1, 20) as $i) {
            CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(30 - $i), 'response_time_ms' => 10, 'loss_pct' => 0]);
        }
        foreach ([8.0, 9.0] as $j => $v) {
            CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(2 - $j), 'response_time_ms' => 10, 'loss_pct' => $v]);
        }

        (new AnomalyDetector)->scanCircuit($circuit->id);

        $this->assertDatabaseHas('anomalies', ['entity_type' => 'circuit', 'entity_id' => $circuit->id, 'metric' => 'loss', 'resolved_at' => null]);
    }

    public function test_circuit_latency_anomaly_opens_then_resolves(): void
    {
        $circuit = Circuit::factory()->create(['site_id' => Site::factory()->create()->id, 'monitoring_enabled' => true]);

        // 20 baseline samples around 10 ms, then 3 sustained ~120 ms spikes.
        foreach (range(1, 20) as $i) {
            CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(100 - $i), 'response_time_ms' => 10 + ($i % 3), 'loss_pct' => 0]);
        }
        foreach ([120, 125, 122] as $j => $v) {
            CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(3 - $j), 'status' => 'up', 'response_time_ms' => $v, 'loss_pct' => 0]);
        }

        (new AnomalyDetector)->scanCircuit($circuit->id);
        $this->assertDatabaseHas('anomalies', ['entity_type' => 'circuit', 'entity_id' => $circuit->id, 'metric' => 'latency', 'resolved_at' => null]);

        // Latency back to normal → the open anomaly resolves.
        CircuitMetricHistory::where('circuit_id', $circuit->id)->delete();
        foreach (range(1, 25) as $i) {
            CircuitMetricHistory::create(['circuit_id' => $circuit->id, 'recorded_at' => now()->subMinutes(30 - $i), 'response_time_ms' => 10, 'loss_pct' => 0]);
        }
        (new AnomalyDetector)->scanCircuit($circuit->id);
        $this->assertNotNull(Anomaly::first()->resolved_at);
        $this->assertSame(0, Anomaly::open()->count());
    }

    public function test_a_sustained_cpu_spike_opens_a_device_anomaly_above_the_floor(): void
    {
        // A device idling ~8% CPU that runs sustained-hot (above the 55% floor) is a real
        // device-health anomaly; a modest wobble below the floor is not.
        $device = Device::factory()->create();
        foreach (range(1, 22) as $i) {
            DeviceHealthHistory::create(['device_id' => $device->id, 'recorded_at' => now()->subMinutes(60 - $i * 2),
                'cpu_pct' => 8 + ($i % 3), 'mem_pct' => 40, 'temperature_c' => 30]);
        }
        foreach ([88, 90, 86] as $j => $v) {
            DeviceHealthHistory::create(['device_id' => $device->id, 'recorded_at' => now()->subMinutes(4 - $j),
                'cpu_pct' => $v, 'mem_pct' => 40, 'temperature_c' => 30]);
        }

        (new AnomalyDetector)->scanDevice($device->id);

        $cpu = Anomaly::open()->where('entity_type', 'device')->where('metric', 'cpu')->where('entity_id', $device->id)->first();
        $this->assertNotNull($cpu, 'a sustained hot-CPU device anomaly opens');
        $this->assertSame('spike', $cpu->direction);
        // A flat memory baseline that never breaches its floor stays quiet.
        $this->assertSame(0, Anomaly::open()->where('metric', 'memory')->count());
    }

    public function test_a_small_cpu_wobble_below_the_floor_is_not_flagged(): void
    {
        $device = Device::factory()->create();
        foreach (range(1, 22) as $i) {
            DeviceHealthHistory::create(['device_id' => $device->id, 'recorded_at' => now()->subMinutes(60 - $i * 2),
                'cpu_pct' => 5, 'mem_pct' => 30, 'temperature_c' => 28]);
        }
        foreach ([18, 20, 19] as $j => $v) { // a spike vs baseline, but well under the 55% floor
            DeviceHealthHistory::create(['device_id' => $device->id, 'recorded_at' => now()->subMinutes(4 - $j),
                'cpu_pct' => $v, 'mem_pct' => 30, 'temperature_c' => 28]);
        }

        (new AnomalyDetector)->scanDevice($device->id);
        $this->assertSame(0, Anomaly::open()->where('metric', 'cpu')->count());
    }
}
