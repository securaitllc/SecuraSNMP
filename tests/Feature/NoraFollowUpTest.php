<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\IspTask;
use App\Models\NoraRequest;
use App\Models\Site;
use App\Models\TroubleshootingNote;
use App\Models\User;
use App\Services\Lumen\NoraInboxReader;
use App\Services\Lumen\NoraReplyAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A verified NORA reply lands on the circuit's timeline, turns what Lumen asks of us
 * into tasks, and answers information requests on its own when every fact is on file.
 */
class NoraFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH_PASS = ['name' => 'Authentication-Results', 'value' => 'spf=pass smtp.mailfrom=lumen.com; dkim=pass header.d=lumen.com;dmarc=pass action=none header.from=lumen.com;compauth=pass reason=100'];

    private const REAL_STATUS = "Hello Massey Services NOC,\n\nThank you for reaching out. Here is the current status of ticket 35903659 for circuit 445452008 (Site #011 Leesburg, FL).\n\nCurrent Status: Field — Open (Out-of-Service, Urgent)\n\nEscalation Level: Level 1\n\nAssigned Team: NA - Ethernet Access\n\nLatest Activity\n\nAs of today, a Lumen technician has been assigned to the repair incident.\n\nNext Action\n\nA LEC referral on the NNI is needed as the next step in the investigation. The Lumen team is coordinating accordingly.\n\nIf you have any questions or need to provide additional information, you can reach the repair team at 1-877-453-8353 (Option 1, 1, then enter ticket number 35903659), or reply to this email.";

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'nora.enabled' => true, 'nora.auto_answer' => true, 'nora.auto_answer_daily_cap' => 2,
            'nora.address' => 'NORA@lumen.com', 'nora.from_address' => 'noc@example.test',
            'nora.graph' => ['tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 'not-a-real-secret'],
        ]);
    }

    // ── Analyzer ────────────────────────────────────────────────────────────

    public function test_the_real_status_reply_asks_nothing_of_us(): void
    {
        $this->assertSame(['info' => [], 'tasks' => []], NoraReplyAnalyzer::analyze(self::REAL_STATUS));
    }

    public function test_work_lumen_asks_of_us_is_recognised(): void
    {
        $r = NoraReplyAnalyzer::analyze("Our testing shows no fault.\nPlease power cycle the modem at the site and confirm the lights on the equipment.\nCan you confirm whether the service is restored after the reboot?\nA technician will need site access between 8 and 5; please let us know who will meet the tech.");
        $kinds = array_column($r['tasks'], 'kind');

        $this->assertContains('reboot_cpe', $kinds);
        $this->assertContains('confirm_power', $kinds);
        $this->assertContains('test_confirm', $kinds);
        $this->assertContains('site_access', $kinds);
    }

    public function test_lumens_own_next_steps_are_not_our_tasks(): void
    {
        $r = NoraReplyAnalyzer::analyze('The Lumen team will reboot the NID remotely. A LEC referral is needed. We will follow up within 1 hour.');

        $this->assertSame([], $r['tasks']);
    }

    public function test_information_requests_are_classified(): void
    {
        $r = NoraReplyAnalyzer::analyze('Please provide the site contact name and phone number and the site address. Could you also confirm the access hours for the building?');

        $this->assertEqualsCanonicalizing(['contact', 'address', 'hours'], $r['info']);
    }

    // ── Through the inbox reader ───────────────────────────────────────────

    public function test_a_status_reply_goes_on_the_circuit_timeline_without_tasks(): void
    {
        [$c] = $this->scene();
        $this->fakeGraph([$this->mail(self::REAL_STATUS)]);

        app(NoraInboxReader::class)->poll();

        $note = TroubleshootingNote::where('circuit_id', $c->id)->sole();
        $this->assertSame('Lumen NORA', $note->author_name);
        $this->assertStringContainsString('Status: Field — Open (Out-of-Service, Urgent)', $note->body);
        $this->assertStringContainsString('Next: A LEC referral', $note->body);
        $this->assertSame(0, IspTask::count());
    }

    public function test_a_reboot_request_becomes_a_task_for_help_desk(): void
    {
        [$c] = $this->scene();
        $this->fakeGraph([$this->mail('Ticket 35903659: please reboot the modem at the site and let us know once done.')]);

        app(NoraInboxReader::class)->poll();

        $task = IspTask::sole();
        $this->assertSame('reboot_cpe', $task->kind);
        $this->assertSame('open', $task->status);
        $this->assertSame($c->id, $task->circuit_id);
        $this->assertSame('35903659', $task->ticket_number);
    }

    public function test_info_on_file_is_answered_automatically_and_capped(): void
    {
        [$c] = $this->scene();
        // Three asks the same day: the cap (2) holds, the third becomes a task.
        $this->fakeGraph([
            $this->mail('Ticket 35903659: please provide the site address and the site contact.'),
            $this->mail('Please provide the site address.', '<r2@lumen.com>'),
            $this->mail('Please provide the site address again.', '<r3@lumen.com>'),
        ]);

        app(NoraInboxReader::class)->poll();

        $sent = NoraRequest::where('kind', 'info_reply')->oldest('id')->first();
        $this->assertStringContainsString('Site address: 100 Main St, Leesburg FL', $sent->body);
        $this->assertStringContainsString('Office manager Pat Lee, 352-555-0100', $sent->body);
        $this->assertSame('Nodus (automatic)', $sent->sent_by);
        $this->assertTrue(TroubleshootingNote::where('author_name', 'Nodus')->exists());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && str_contains((string) $r->body(), 'NORA@lumen.com'));
        $this->assertSame(2, NoraRequest::where('kind', 'info_reply')->count());
        $this->assertSame('provide_info', IspTask::sole()->kind);
    }

    public function test_info_not_on_file_becomes_a_draft_task_and_is_not_sent(): void
    {
        $this->scene();
        $this->fakeGraph([$this->mail('Ticket 35903659: please confirm the access hours for the site and the site address.')]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count());
        $task = IspTask::sole();
        $this->assertSame('provide_info', $task->kind);
        $this->assertStringContainsString('Site address: 100 Main St, Leesburg FL', $task->draft_body);
        $this->assertStringContainsString('[Site access hours: PLEASE FILL IN]', $task->draft_body);
    }

    public function test_unverified_mail_does_nothing_but_get_stored(): void
    {
        $this->scene();
        $this->fakeGraph([$this->mail('Ticket 35903659: please reboot the modem and provide the site address.', '<x@lumen.com>', false)]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(0, IspTask::count());
        $this->assertSame(0, TroubleshootingNote::count());
        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count());
    }

    public function test_auto_answer_is_off_when_switched_off(): void
    {
        config(['nora.auto_answer' => false]);
        $this->scene();
        $this->fakeGraph([$this->mail('Please provide the site address.')]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count());
        $this->assertSame('provide_info', IspTask::sole()->kind);
    }

    // ── Working the task ────────────────────────────────────────────────────

    public function test_help_desk_claims_and_closes_a_task_and_can_tell_lumen(): void
    {
        [$c] = $this->scene();
        $task = IspTask::create(['circuit_id' => $c->id, 'ticket_number' => '35903659', 'kind' => 'reboot_cpe', 'title' => 'Reboot the modem / CPE', 'detail' => 'please reboot', 'status' => 'open']);
        $this->fakeGraph();
        $hd = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($hd)->getJson('/api/isp-tasks')->assertOk()->assertJsonPath('open', 1)->assertJsonPath('data.0.kind', 'reboot_cpe');
        $this->actingAs($hd)->postJson("/api/isp-tasks/{$task->id}/claim")->assertOk()->assertJsonPath('status', 'claimed');
        $this->actingAs($hd)->postJson("/api/isp-tasks/{$task->id}/done", ['note' => 'Rebooted the cable modem at 12:40, lights green.', 'tell_lumen' => true])
            ->assertOk()->assertJsonPath('task.status', 'done')->assertJsonPath('warning', null);

        $this->assertStringContainsString('Rebooted the cable modem', NoraRequest::where('kind', 'add_note')->sole()->body);
        $this->assertTrue(TroubleshootingNote::where('circuit_id', $c->id)->where('body', 'like', '%Done: Reboot the modem%')->exists());
        $this->actingAs($hd)->postJson("/api/isp-tasks/{$task->id}/done", ['note' => 'again'])->assertStatus(422);
    }

    public function test_a_draft_with_blanks_cannot_be_sent_and_a_filled_one_is(): void
    {
        [$c] = $this->scene();
        $task = IspTask::create(['circuit_id' => $c->id, 'kind' => 'provide_info', 'title' => 'Send Lumen the information it asked for', 'status' => 'open', 'draft_subject' => 'Requested information', 'draft_body' => "Site address: x\n[Site access hours: PLEASE FILL IN]"]);
        $this->fakeGraph();
        $hd = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($hd)->postJson("/api/isp-tasks/{$task->id}/send", ['subject' => 'Requested information', 'body' => $task->draft_body])->assertStatus(422);
        $this->actingAs($hd)->postJson("/api/isp-tasks/{$task->id}/send", ['subject' => 'Requested information', 'body' => "Site address: x\nAccess hours: 7am-6pm Mon-Sat"])
            ->assertOk()->assertJsonPath('task.status', 'done');
        $this->assertSame(1, NoraRequest::where('kind', 'info_reply')->count());
    }

    public function test_nothing_is_sent_for_a_circuit_nora_does_not_serve(): void
    {
        [$c] = $this->scene();
        $c->update(['isp_name' => 'Spectrum']);
        $info = IspTask::create(['circuit_id' => $c->id, 'kind' => 'provide_info', 'title' => 't', 'status' => 'open', 'draft_subject' => 's', 'draft_body' => 'Site address: x']);
        $work = IspTask::create(['circuit_id' => $c->id, 'kind' => 'reboot_cpe', 'title' => 'Reboot', 'status' => 'open']);
        $this->fakeGraph();
        $hd = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($hd)->postJson("/api/isp-tasks/{$info->id}/send", ['subject' => 's', 'body' => 'Site address: x'])->assertStatus(422);
        $this->actingAs($hd)->postJson("/api/isp-tasks/{$work->id}/done", ['note' => 'rebooted', 'tell_lumen' => true])
            ->assertOk()->assertJsonPath('task.status', 'done')->assertJsonPath('warning', "Not sent: this circuit's carrier is not handled by NORA.");
        $this->assertSame(0, NoraRequest::whereIn('kind', ['info_reply', 'add_note'])->count());
    }

    public function test_viewers_cannot_see_or_work_tasks(): void
    {
        [$c] = $this->scene();
        $task = IspTask::create(['circuit_id' => $c->id, 'kind' => 'reboot_cpe', 'title' => 't', 'status' => 'open']);
        $v = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($v)->getJson('/api/isp-tasks')->assertForbidden();
        $this->actingAs($v)->postJson("/api/isp-tasks/{$task->id}/claim")->assertForbidden();
    }

    public function test_the_dashboard_isp_group_lists_open_tasks(): void
    {
        [$c, $site] = $this->scene();
        $dev = \App\Models\Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        \App\Models\DeviceNextHop::create(['device_id' => $dev->id, 'ip_address' => $c->gateway_ip, 'interface' => 'wan1']);
        \App\Models\DeviceAlarm::factory()->create(['device_id' => $dev->id, 'alarm_id' => 'ec:196625:gw:'.$c->gateway_ip, 'severity' => 'critical', 'description' => 'Next-hop unreachable — gw:'.$c->gateway_ip]);
        IspTask::create(['circuit_id' => $c->id, 'kind' => 'reboot_cpe', 'title' => 'Reboot the modem / CPE', 'status' => 'open']);

        $group = collect((new \App\Services\AlarmGroupingService)->grouped($site->id)[0]['groups'])->firstWhere('kind', 'circuit');
        $this->assertSame('Reboot the modem / CPE', $group['ticket']['tasks'][0]['title']);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /** @return array{0: Circuit, 1: Site} */
    // ── Second layout, portal notices, catch-up (#167 ticket 35903676, 2026-12-14) ──

    private const LAYOUT_TWO = "Hello Massey Services NOC,\r\n\r\nThank you for reaching out. Here is the current status of ticket 35903676 for circuit 445452023 (Site #167 Villages South FL).\r\n\r\nStatus: Field\r\nPriority: Out-of-Service\r\nSeverity: Urgent\r\nEscalation Level: TCAM\r\nAssigned Technician: Anthony B., Operations Technician II – Enterprise Repair, IP Ethernet\r\n\r\nCurrent Activity\r\n\r\nAs of today (December 14, 2026 at approximately 10:25 AM CT), a Lumen technician has been assigned to this repair incident. The team is currently working the repair.\r\n\r\nIf you have any questions, reply to this email.";

    private const PORTAL_NOTICE = "[Lumen]\r\n\r\nThis is to confirm that an update has been recorded on Lumen ticket 35903676.\r\n\r\nClick here<mailto:SMC@Lumen.com?subject=RE%3A%20Lumen%20Ticket%20%23:%2035903676,&body=By%20replying%20to%20this%20email> and hit Send to reply to this email.\r\n\r\nLumen has dispatched a (Central Office Technician) to investigate the fault at the serving office.\r\n\r\nThank you,\r\nLumen";

    public function test_the_second_nora_layout_reads_in_full(): void
    {
        $s = \App\Services\Lumen\NoraStatusParser::parse(self::LAYOUT_TWO);

        $this->assertSame('Field (Out-of-Service, Urgent)', $s['status']);
        $this->assertSame('field', $s['stage']);
        $this->assertSame('TCAM', $s['escalation']);
        $this->assertStringStartsWith('Anthony B.', $s['team']);
        $this->assertStringContainsString('a Lumen technician has been assigned', $s['activity']);
        $this->assertStringNotContainsString('If you have any questions', $s['activity']);
    }

    public function test_a_portal_notice_reads_as_the_update_lumen_recorded(): void
    {
        $s = \App\Services\Lumen\NoraStatusParser::parse(self::PORTAL_NOTICE);

        $this->assertSame('Portal update', $s['status']);
        $this->assertSame('field', $s['stage']);
        $this->assertSame('Lumen has dispatched a (Central Office Technician) to investigate the fault at the serving office.', $s['activity']);
    }

    public function test_verified_mail_from_before_follow_up_existed_is_caught_up_once_without_emailing_lumen(): void
    {
        $site = Site::factory()->create(['name' => '#167 Villages South FL', 'address' => '1 Villages Way']);
        $c = Circuit::factory()->for($site)->create(['isp_name' => 'Lumen', 'circuit_id' => '445452023', 'status' => 'down', 'isp_ticket' => '35903676']);
        $old = \App\Models\NoraReply::create(['internet_message_id' => '<n1@lumen.com>', 'from_address' => 'ticketing_noreply@lumen.com', 'authenticated' => true,
            'subject' => 'Lumen Ticket #: 35903676', 'received_at' => now()->subHours(3), 'ticket_number' => '35903676',
            'body' => str_replace('serving office.', "serving office.\r\n\r\nPlease confirm the site address for the technician.", self::PORTAL_NOTICE)]);
        \App\Models\NoraReply::create(['internet_message_id' => '<n0@lumen.com>', 'from_address' => 'nora@lumen.com', 'authenticated' => true,
            'subject' => 'x', 'received_at' => now()->subHours(30), 'ticket_number' => '35903676', 'body' => self::LAYOUT_TWO]);
        \App\Models\NoraReply::create(['internet_message_id' => '<n2@evil.test>', 'from_address' => 'nora@lumen.com', 'authenticated' => false,
            'subject' => 'x', 'received_at' => now()->subHour(), 'ticket_number' => '35903676', 'body' => self::LAYOUT_TWO]);
        $this->fakeGraph();

        app(NoraInboxReader::class)->poll();
        app(NoraInboxReader::class)->poll();

        $notes = TroubleshootingNote::where('circuit_id', $c->id)->get();
        $this->assertCount(1, $notes, 'only the recent verified mail, and only once');
        $this->assertStringContainsString('Lumen has dispatched', $notes[0]->body);
        $this->assertNotNull($old->fresh()->followed_up_at);
        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count(), 'catch-up never emails Lumen');
        $this->assertSame(1, IspTask::where('kind', 'provide_info')->count(), 'the ask becomes a draft for a person');
    }

    private function scene(): array
    {
        $site = Site::factory()->create(['name' => '#011 Leesburg FL', 'site_number' => '011', 'address' => '100 Main St, Leesburg FL', 'om_name' => 'Pat Lee', 'om_phone' => '352-555-0100', 'main_phone' => '352-555-0199']);
        $c = Circuit::factory()->for($site)->create(['isp_name' => 'Lumen', 'circuit_id' => '445452008', 'monitored_ip' => '4.4.4.8', 'gateway_ip' => '4.4.4.8', 'wan_interface' => 'wan1', 'status' => 'down', 'isp_ticket' => '35903659']);
        NoraRequest::create(['circuit_id' => $c->id, 'kind' => 'status', 'message_id' => '<req-1@x>', 'conversation_id' => 'conv-1', 'subject' => 'Ticket status — 35903659', 'body' => 'b', 'sent_at' => now()->subMinutes(10)]);

        return [$c, $site];
    }

    private function mail(string $body, string $mid = '<r1@lumen.com>', bool $verified = true): array
    {
        return [
            'id' => 'm-'.md5($mid), 'internetMessageId' => $mid, 'conversationId' => 'conv-1',
            'subject' => 'RE: Ticket status — 35903659',
            'from' => ['emailAddress' => ['address' => 'NORA@lumen.com']],
            'receivedDateTime' => now()->toIso8601ZuluString(),
            'body' => ['contentType' => 'text', 'content' => $body],
            'internetMessageHeaders' => $verified ? [self::AUTH_PASS] : [],
        ];
    }

    private function fakeGraph(array $inbox = []): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/users/*/messages/*/send' => Http::response(null, 202),
            'graph.microsoft.com/v1.0/users/*/mailFolders/inbox/messages*' => Http::response(['value' => $inbox]),
            // A fresh Message-ID per draft, as Graph gives (message_id is unique).
            'graph.microsoft.com/v1.0/users/*/messages' => fn () => Http::response(['id' => 'd-'.uniqid(), 'internetMessageId' => '<d-'.uniqid('', true).'@prod.outlook.com>', 'conversationId' => 'conv-out'], 201),
        ]);
    }
}
