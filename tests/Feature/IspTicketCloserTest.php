<?php

namespace Tests\Feature;

use App\Models\Anomaly;
use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\CircuitIspTicket;
use App\Models\Site;
use App\Models\TroubleshootingNote;
use App\Services\IspTicketCloser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IspTicketCloserTest extends TestCase
{
    use RefreshDatabase;

    private function circuit(array $attrs = []): Circuit
    {
        return Circuit::factory()->create($attrs + [
            'site_id' => Site::factory()->create()->id, 'status' => 'up', 'monitoring_enabled' => true,
            'degraded_since' => null, 'last_checked_at' => now(), 'isp_ticket' => '35900001',
        ]);
    }

    private function ticket(Circuit $c, $openedAt): CircuitIspTicket
    {
        return CircuitIspTicket::create(['circuit_id' => $c->id, 'ticket_number' => $c->isp_ticket, 'opened_at' => $openedAt]);
    }

    private function outage(Circuit $c, $from, $to): void
    {
        CircuitAlert::create(['circuit_id' => $c->id, 'started_at' => $from, 'ended_at' => $to]);
    }

    public function test_a_ticket_closes_once_the_circuit_has_been_healthy_a_full_day(): void
    {
        $c = $this->circuit();
        $t = $this->ticket($c, now()->subDays(3));
        $this->outage($c, now()->subDays(3), now()->subHours(25));

        $this->assertSame(1, (new IspTicketCloser)->run());

        $this->assertNull($c->fresh()->isp_ticket);
        $this->assertNotNull($t->fresh()->closed_at);
        $this->assertSame(IspTicketCloser::AUTHOR, $t->fresh()->closed_by);
        $this->assertStringContainsString('Closed ISP ticket 35900001', TroubleshootingNote::where('circuit_id', $c->id)->sole()->body);
    }

    public function test_a_ticket_stays_while_the_fix_is_unproven_or_the_fault_is_intermittent(): void
    {
        // Restored two hours ago: not a day yet.
        $recent = $this->circuit();
        $this->ticket($recent, now()->subDays(2));
        $this->outage($recent, now()->subDays(2), now()->subHours(2));
        // Drops every few hours: the last drop restarts the clock.
        $flappy = $this->circuit();
        $this->ticket($flappy, now()->subDays(5));
        $this->outage($flappy, now()->subDays(5), now()->subDays(4));
        $this->outage($flappy, now()->subHours(7), now()->subHours(6));
        // Still losing packets, no alarm.
        $lossy = $this->circuit();
        $this->ticket($lossy, now()->subDays(5));
        Anomaly::create(['entity_type' => 'circuit', 'entity_id' => $lossy->id, 'metric' => 'path_loss', 'direction' => 'spike', 'baseline' => 0, 'observed' => 20, 'z_score' => 6, 'detected_at' => now(), 'last_seen_at' => now()]);
        $degraded = $this->circuit(['degraded_since' => now()->subHour()]);
        $this->ticket($degraded, now()->subDays(5));

        $this->assertSame(0, (new IspTicketCloser)->run());
        foreach ([$recent, $flappy, $lossy, $degraded] as $c) {
            $this->assertSame('35900001', $c->fresh()->isp_ticket);
        }
    }

    public function test_a_circuit_we_cannot_measure_is_never_closed(): void
    {
        // No reading is not a healthy reading.
        $stale = $this->circuit(['last_checked_at' => now()->subHours(3)]);
        $paused = $this->circuit(['monitoring_enabled' => false]);
        $down = $this->circuit(['status' => 'down']);
        foreach ([$stale, $paused, $down] as $c) {
            $this->ticket($c, now()->subDays(9));
        }

        $this->assertSame(0, (new IspTicketCloser)->run());
    }

    public function test_an_old_leftover_number_with_no_trail_is_cleared(): void
    {
        // circuits.isp_ticket was never cleared by anything: months-old numbers on healthy circuits.
        $c = $this->circuit(['isp_ticket' => '35100000']);

        $this->assertSame(1, (new IspTicketCloser)->run());
        $this->assertNull($c->fresh()->isp_ticket);
    }

    private function lumenSays(Circuit $c, string $status): void
    {
        $req = \App\Models\NoraRequest::create(['circuit_id' => $c->id, 'kind' => 'status', 'message_id' => '<s'.$c->id.'@x>', 'subject' => 's', 'body' => 'b', 'sent_at' => now()->subHours(3)]);
        \App\Models\NoraReply::create(['nora_request_id' => $req->id, 'internet_message_id' => '<l'.$c->id.'@lumen>', 'from_address' => 'nora@lumen.com', 'authenticated' => true,
            'subject' => 'RE: status', 'ticket_number' => '35900001', 'received_at' => now()->subHours(2),
            'body' => "Here is the current status of ticket 35900001.\n\nCurrent Status: {$status}\n\nEscalation Level: Level 1\n\nLatest Activity\n\nUpdated today."]);
    }

    public function test_lumen_reporting_it_resolved_closes_it_after_an_hour_of_health(): void
    {
        $c = $this->circuit();
        $this->ticket($c, now()->subDays(2));
        $this->outage($c, now()->subDays(2), now()->subHours(3));
        $this->lumenSays($c, 'Resolved');

        $this->assertSame(1, (new IspTicketCloser)->run());
        $this->assertStringContainsString('Lumen reports it resolved', TroubleshootingNote::where('circuit_id', $c->id)->sole()->body);
    }

    public function test_a_ticket_lumen_is_still_working_is_left_alone(): void
    {
        // Healthy for days by our measure, but Lumen said two hours ago it is in the field.
        $c = $this->circuit();
        $this->ticket($c, now()->subDays(4));
        $this->lumenSays($c, 'Field — Open (Out-of-Service, Urgent)');

        $this->assertSame(0, (new IspTicketCloser)->run());
        $this->assertSame('35900001', $c->fresh()->isp_ticket);
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['monitoring.isp_ticket_stable_hours' => 0]);
        $c = $this->circuit();
        $this->ticket($c, now()->subDays(9));

        $this->assertSame(0, (new IspTicketCloser)->run());
        $this->assertSame('35900001', $c->fresh()->isp_ticket);
    }
}
