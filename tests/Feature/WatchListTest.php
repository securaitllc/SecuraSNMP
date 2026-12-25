<?php

namespace Tests\Feature;

use App\Models\Anomaly;
use App\Models\Circuit;
use App\Models\CircuitIspTicket;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\NoraRequest;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WatchListTest extends TestCase
{
    use RefreshDatabase;

    private function rows(): array
    {
        return $this->actingAs(User::factory()->create())->getJson('/api/watchlist')->assertOk()->json('data');
    }

    public function test_a_circuit_asked_about_with_no_alarm_is_on_the_list(): void
    {
        // 445452025: acting up, NORA asked to check it, no alarm — and nothing on the dashboard.
        $c = Circuit::factory()->create(['site_id' => Site::factory()->create()->id, 'circuit_id' => '445452025', 'status' => 'up', 'monitoring_enabled' => true]);
        NoraRequest::create(['circuit_id' => $c->id, 'kind' => 'check_service', 'message_id' => '<a@x>', 'subject' => 's', 'body' => 'b', 'sent_at' => now()->subHour(), 'sent_by' => 'Rey']);

        $row = collect($this->rows())->firstWhere('circuit_id', $c->id);

        $this->assertNotNull($row);
        $this->assertSame('nora', $row['reasons'][0]['kind']);
        $this->assertStringContainsString('check service', $row['reasons'][0]['text']);
    }

    public function test_reasons_collect_on_one_row_and_quiet_circuits_stay_off(): void
    {
        $site = Site::factory()->create();
        $c = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitoring_enabled' => true]);
        $quiet = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitoring_enabled' => true]);
        CircuitIspTicket::create(['circuit_id' => $c->id, 'ticket_number' => '35900001', 'opened_at' => now()->subDay()]);
        Anomaly::create(['entity_type' => 'circuit', 'entity_id' => $c->id, 'metric' => 'path_loss', 'direction' => 'spike', 'baseline' => 0, 'observed' => 33.3, 'z_score' => 6, 'detected_at' => now(), 'last_seen_at' => now()]);

        $rows = collect($this->rows());

        $this->assertSame(['ticket', 'anomaly'], collect($rows->firstWhere('circuit_id', $c->id)['reasons'])->pluck('kind')->all());
        $this->assertStringContainsString('SD-WAN path loss 33.3%', $rows->firstWhere('circuit_id', $c->id)['reasons'][1]['text']);
        $this->assertNull($rows->firstWhere('circuit_id', $quiet->id));
    }

    public function test_each_row_says_whose_move_it_is_and_what_to_do(): void
    {
        $site = Site::factory()->create();
        $mk = fn () => Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitoring_enabled' => true]);
        $anomaly = fn (Circuit $c) => Anomaly::create(['entity_type' => 'circuit', 'entity_id' => $c->id, 'metric' => 'path_loss', 'direction' => 'spike', 'baseline' => 0, 'observed' => 20, 'z_score' => 6, 'detected_at' => now(), 'last_seen_at' => now()]);

        // Losing packets, nobody told Lumen: our move.
        $unreported = $mk();
        $anomaly($unreported);
        // Same problem, ticket open: Lumen's move.
        $ticketed = $mk();
        $anomaly($ticketed);
        CircuitIspTicket::create(['circuit_id' => $ticketed->id, 'ticket_number' => '35900002', 'opened_at' => now()->subDay()]);
        // Ticket open, but Lumen asked us something: back to us, and the row opens ISP Tasks.
        $asked = $mk();
        CircuitIspTicket::create(['circuit_id' => $asked->id, 'ticket_number' => '35900003', 'opened_at' => now()->subDay()]);
        \App\Models\IspTask::create(['circuit_id' => $asked->id, 'kind' => 'provide_info', 'title' => 'Answer Lumen so it opens the ticket', 'detail' => 'd', 'status' => 'open']);

        $rows = collect($this->rows())->keyBy('circuit_id');

        $this->assertSame('us', $rows[$unreported->id]['waiting_on']);
        $this->assertStringContainsString('ask Lumen NORA to check it', $rows[$unreported->id]['next']);
        $this->assertSame('lumen', $rows[$ticketed->id]['waiting_on']);
        $this->assertSame('us', $rows[$asked->id]['waiting_on']);
        $this->assertSame('/isp-tasks', $rows[$asked->id]['route']);
    }

    public function test_the_site_number_is_not_repeated_when_the_name_has_it(): void
    {
        // PROD names are "#004 Cocoa FL"; the row read "#004 #004 Cocoa FL".
        $named = Circuit::factory()->create(['site_id' => Site::factory()->create(['name' => '#004 Cocoa FL', 'site_number' => '004'])->id, 'status' => 'up', 'monitoring_enabled' => true, 'watched_at' => now()]);
        $bare = Circuit::factory()->create(['site_id' => Site::factory()->create(['name' => 'Leesburg FL', 'site_number' => '011'])->id, 'status' => 'up', 'monitoring_enabled' => true, 'watched_at' => now()]);

        $rows = collect($this->rows())->keyBy('circuit_id');

        $this->assertSame('#004 Cocoa FL', $rows[$named->id]['site']);
        $this->assertSame('#011 Leesburg FL', $rows[$bare->id]['site']);
    }

    public function test_down_paused_and_old_ticket_circuits_are_left_off(): void
    {
        $site = Site::factory()->create();
        $down = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'down', 'monitoring_enabled' => true]);
        $paused = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitoring_enabled' => false]);
        $old = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitoring_enabled' => true, 'isp_ticket' => '35800000']);
        foreach ([$down, $paused] as $c) {
            CircuitIspTicket::create(['circuit_id' => $c->id, 'ticket_number' => '359'.$c->id, 'opened_at' => now()]);
        }
        CircuitIspTicket::create(['circuit_id' => $old->id, 'ticket_number' => '35800000', 'opened_at' => now()->subDays(40)]);

        $alarmed = Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'monitoring_enabled' => true]);
        $alarmed->alerts()->create(['started_at' => now()->subHour(), 'loss_pct' => 100]);
        NoraRequest::create(['circuit_id' => $alarmed->id, 'kind' => 'status', 'message_id' => '<b@x>', 'subject' => 's', 'body' => 'b', 'sent_at' => now()]);

        $this->assertSame([], $this->rows(), 'down or alarmed = already on the alarm list; paused = not in service; a 40-day-old ticket is history');
    }

    public function test_an_operator_can_flag_and_unflag_a_circuit(): void
    {
        $c = Circuit::factory()->create(['site_id' => Site::factory()->create()->id, 'status' => 'up', 'monitoring_enabled' => true]);
        $hd = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($hd)->postJson("/api/circuits/{$c->id}/watch", ['note' => 'slow for store'])->assertOk();
        $row = collect($this->rows())->firstWhere('circuit_id', $c->id);
        $this->assertTrue($row['flagged']);
        $this->assertStringContainsString('slow for store', $row['reasons'][0]['text']);
        $this->assertDatabaseHas('troubleshooting_notes', ['circuit_id' => $c->id, 'body' => 'Put under watch: slow for store']);

        $this->actingAs($hd)->deleteJson("/api/circuits/{$c->id}/watch")->assertOk();
        $this->assertNull(collect($this->rows())->firstWhere('circuit_id', $c->id));

        $this->actingAs(User::factory()->create(['role' => 'viewer']))->postJson("/api/circuits/{$c->id}/watch")->assertForbidden();
    }

    public function test_silver_peak_quality_alarms_show_as_an_appliance_row(): void
    {
        $edge = Device::factory()->create(['site_id' => Site::factory()->create()->id, 'role' => 'edgeconnect', 'name' => 'SC087-ECB01']);
        DeviceAlarm::factory()->create(['device_id' => $edge->id, 'alarm_id' => 'ec:65540:to_HUB1_INET1', 'severity' => 'warning', 'description' => 'Tunnel loss exceeds threshold', 'cleared_at' => null]);
        DeviceAlarm::factory()->create(['device_id' => $edge->id, 'alarm_id' => 'ec:65537:to_HUB2_INET1', 'severity' => 'critical', 'description' => 'Tunnel state is Down', 'cleared_at' => null]);

        $row = collect($this->rows())->firstWhere('key', "device-{$edge->id}");

        $this->assertSame('appliance', $row['kind']);
        $this->assertSame(['Tunnel loss exceeds threshold'], collect($row['reasons'])->pluck('text')->all(), 'a tunnel DOWN is an alarm, not a watch item');
    }

    public function test_the_path_series_is_served_for_the_circuit_graph(): void
    {
        $c = Circuit::factory()->create(['site_id' => Site::factory()->create()->id]);
        \App\Models\CircuitPathMetric::create(['circuit_id' => $c->id, 'recorded_at' => now()->subMinutes(5), 'loss_pct' => 0, 'rtt_ms' => 21.4]);
        \App\Models\CircuitPathMetric::create(['circuit_id' => $c->id, 'recorded_at' => now()->subMinute(), 'loss_pct' => 100, 'rtt_ms' => null]);

        $rows = $this->actingAs(User::factory()->create())->getJson("/api/circuits/{$c->id}/path-metrics?range=1h")->assertOk()->json();

        $this->assertSame([0, 100], array_map(fn ($r) => (int) $r['loss_pct'], $rows));
    }
}
