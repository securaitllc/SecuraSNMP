<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\NoraReply;
use App\Models\NoraRequest;
use App\Models\TroubleshootingNote;
use App\Models\User;
use App\Services\CircuitWatchList;
use App\Services\Lumen\NoraFollowUp;
use App\Services\Osint\OsintMailServerService;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuditRun4FixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_timeline_entries_written_from_carrier_mail_follow_the_mail_history_option(): void
    {
        $circuit = Circuit::factory()->create();
        TroubleshootingNote::create(['site_id' => $circuit->site_id, 'circuit_id' => $circuit->id, 'user_id' => null, 'author_name' => NoraFollowUp::AUTHOR, 'body' => 'Lumen update · Latest: tech dispatched', 'carrier_content' => true]);
        // A task worked by a person repeats what Lumen asked for.
        $task = \App\Models\IspTask::create(['circuit_id' => $circuit->id, 'kind' => 'reboot_cpe', 'title' => 'Reboot the modem / CPE', 'status' => 'open']);
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/isp-tasks/{$task->id}/dismiss", ['note' => 'not needed'])->assertOk();
        $analyst = User::factory()->create(['role' => 'analyst']);
        TroubleshootingNote::create(['site_id' => $circuit->site_id, 'circuit_id' => $circuit->id, 'user_id' => $analyst->id, 'author_name' => 'Ana', 'body' => 'Rebooted the modem']);

        $viewer = User::factory()->create(['role' => 'viewer']);
        foreach (["/api/circuits/{$circuit->id}/notes", "/api/sites/{$circuit->site_id}/notes"] as $url) {
            $seen = collect($this->actingAs($viewer)->getJson($url)->assertOk()->json())->pluck('body')->all();
            $this->assertSame(['Rebooted the modem'], $seen, $url);
        }
        $this->assertCount(3, $this->actingAs($analyst)->getJson("/api/circuits/{$circuit->id}/notes")->json());

        Access::save(['viewer' => ['carrier.read' => true]]);
        $this->assertCount(3, $this->actingAs($viewer)->getJson("/api/circuits/{$circuit->id}/notes")->json());
    }

    public function test_an_unverified_mail_in_the_thread_does_not_end_the_wait_for_lumen(): void
    {
        $circuit = Circuit::factory()->create();
        $req = NoraRequest::create(['circuit_id' => $circuit->id, 'kind' => 'status', 'subject' => 's', 'body' => 'b',
            'message_id' => '<r1@example.test>', 'sent_at' => now()->subHour()]);
        NoraReply::create(['nora_request_id' => $req->id, 'internet_message_id' => '<x1@evil.example>', 'from_address' => 'someone@evil.example',
            'authenticated' => false, 'subject' => 're', 'body' => 'x', 'received_at' => now()]);

        $waiting = fn () => str_contains(json_encode(app(CircuitWatchList::class)->rows()), 'Waiting for Lumen to answer');
        $this->assertTrue($waiting());

        NoraReply::create(['nora_request_id' => $req->id, 'internet_message_id' => '<l1@lumen.com>', 'from_address' => 'ticketing_noreply@lumen.com',
            'authenticated' => true, 'subject' => 're', 'body' => 'x', 'received_at' => now()]);
        $this->assertFalse($waiting());
    }

    public function test_one_paste_cannot_make_more_than_a_few_cve_lookups(): void
    {
        Http::fake(['*' => Http::response(['vulnerabilities' => []], 200)]);
        $received = [];
        for ($i = 1; $i <= 40; $i++) {
            $received[] = "from a by mx{$i}.example.test (Postfix 3.{$i}.0) with ESMTP id X; Mon, 1 Jan 2026 00:00:00 +0000";
        }
        (new OsintMailServerService)->analyze($received);

        $this->assertLessThanOrEqual(6, count(Http::recorded()));
    }

    public function test_an_absurd_tile_number_is_not_a_server_error(): void
    {
        $this->assertLessThan(500, $this->get('/map-tiles/dark/12345678901234567890123/0/0')->status());
        $this->assertLessThan(500, $this->get('/map-tiles/dark/3/123456789012345678901234/0')->status());
    }
}
