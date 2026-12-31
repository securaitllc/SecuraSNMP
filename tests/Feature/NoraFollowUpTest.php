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
        $this->assertSame(['info' => [], 'tasks' => [], 'questions' => []], NoraReplyAnalyzer::analyze(self::REAL_STATUS));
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
        // Answered IN NORA's thread, not as a new email (a new email is a new request to NORA).
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/messages/lumen-msg-1/createReply') && str_contains((string) ($r['comment'] ?? ''), 'Site address: 100 Main St'));
        $this->assertSame(2, NoraRequest::where('kind', 'info_reply')->count());
        $this->assertSame('provide_info', IspTask::sole()->kind);
    }

    public function test_info_not_on_file_becomes_a_draft_task_and_is_not_sent(): void
    {
        [, $site] = $this->scene();
        $site->update(['access_hours' => null]);
        $this->fakeGraph([$this->mail('Ticket 35903659: please confirm the access hours for the site and the site address.')]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count());
        $task = IspTask::sole();
        $this->assertSame('provide_info', $task->kind);
        $this->assertStringContainsString('Site address: 100 Main St, Leesburg FL', $task->draft_body);
        $this->assertStringContainsString('[Site access hours: PLEASE FILL IN]', $task->draft_body);
    }

    public function test_site_access_hours_on_file_are_filled_into_the_answer(): void
    {
        // Every site starts with the standard hours, so the line Lumen asks for most is not typed by hand.
        config(['nora.auto_answer' => false]);
        $this->scene();
        $this->fakeGraph([$this->mail('Ticket 35903659: please confirm the access hours for the site and the site address.')]);

        app(NoraInboxReader::class)->poll();

        $body = IspTask::sole()->draft_body;
        $this->assertStringContainsString('Site access hours: 8:00 AM to 5:00 PM local time', $body);
        $this->assertStringNotContainsString('PLEASE FILL IN', $body);
    }

    public function test_intrusive_testing_is_any_time_when_down_and_after_hours_when_carrying_traffic(): void
    {
        [$c] = $this->scene();
        $facts = new \App\Services\Lumen\NoraLossFacts;

        $this->assertSame('Yes, at any time. The circuit is down.', $facts->intrusiveTesting($c));

        $c->update(['status' => 'up']);
        $this->assertSame(
            'Yes, after hours only. The circuit is carrying traffic, so not during site hours (8:00 AM to 5:00 PM local time).',
            $facts->intrusiveTesting($c->fresh()),
        );

        // Paused: its status is not a measurement, so nobody is told the line may be taken down.
        $c->update(['monitoring_enabled' => false]);
        $this->assertNull($facts->intrusiveTesting($c->fresh()));
        $c->update(['monitoring_enabled' => true, 'status' => 'unknown']);
        $this->assertNull($facts->intrusiveTesting($c->fresh()));
    }

    public function test_the_classic_site_form_does_not_wipe_access_hours(): void
    {
        [, $site] = $this->scene();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->putJson("/api/sites/{$site->id}", ['name' => $site->name])->assertOk();
        $this->assertSame('8:00 AM to 5:00 PM local time', $site->fresh()->access_hours);

        $this->actingAs($admin)->putJson("/api/sites/{$site->id}", ['name' => $site->name, 'access_hours' => '24 hours, badge at the front desk'])->assertOk();
        $this->assertSame('24 hours, badge at the front desk', $site->fresh()->access_hours);
    }

    public function test_a_potential_trouble_notice_is_one_task_and_never_an_email_back(): void
    {
        // Ticket 35969706, 2026-12-24: the notice was read as "send the contact and access hours".
        // With hours on file that answer would be complete, and Nodus would have sent it by itself.
        [$c] = $this->scene();
        $mail = $this->mail(file_get_contents(base_path('tests/Fixtures/lumen-potential-trouble.txt')));
        $mail['subject'] = 'Lumen Ticket #: 35969706, Potential Trouble Detected on Dedicated Internet Access Service ID: 445452008';
        $this->fakeGraph([$mail]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count(), 'nothing is emailed to Lumen');
        $task = IspTask::sole();
        $this->assertSame('potential_trouble', $task->kind);
        $this->assertNull($task->draft_body);
        $this->assertStringContainsString('Lumen detected: Line or Circuit Down - Managed at 2026-12-24 21:52 GMT', $task->detail);
        $this->assertStringContainsString('Nodus: the circuit is down now.', $task->detail);
        $this->assertStringContainsString('https://connect.lumen.com/enterprise/service-mgmt/ticketing/ticketDetails?ticketID=35969706', $task->detail);
        $this->assertStringContainsString('Office manager Pat Lee, 352-555-0100', $task->detail);
        $this->assertStringContainsString('Site access hours: 8:00 AM to 5:00 PM local time', $task->detail);
        $this->assertStringContainsString('Do not answer by email', $task->detail);

        // The notice answers no request of ours, yet the mailbox shows it with its circuit.
        $this->assertSame($c->id, \App\Models\NoraReply::sole()->circuit_id);
        \App\Models\NoraReply::sole()->update(['nora_request_id' => null]); // as Lumen sends it: in no thread of ours
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->getJson('/api/nora/mailbox')->assertOk()
            ->assertJsonPath('unmatched.0.circuit.circuit_id', '445452008')
            ->assertJsonPath('unmatched.0.circuit.site.name', '#011 Leesburg FL');
    }

    public function test_a_potential_trouble_notice_is_read_with_the_line_ends_lumen_sends(): void
    {
        // Task #32 on 2026-12-25 said "a possible problem" with no issue or time: the real mail has CRLF.
        $body = str_replace("\n", "\r\n", file_get_contents(base_path('tests/Fixtures/lumen-potential-trouble.txt')));

        $t = \App\Services\Lumen\LumenPotentialTrouble::parse($body);

        $this->assertSame('Line or Circuit Down - Managed', $t['issue']);
        $this->assertSame('2026-12-24 21:52 GMT', $t['detected']);
        $this->assertSame('https://connect.lumen.com/enterprise/service-mgmt/ticketing/ticketDetails?ticketID=35969706', $t['link']);
    }

    public function test_a_potential_trouble_on_a_circuit_with_no_outage_says_only_what_was_recorded(): void
    {
        [$c] = $this->scene();
        $c->update(['status' => 'up']);
        $mail = $this->mail(file_get_contents(base_path('tests/Fixtures/lumen-potential-trouble.txt')));
        $this->fakeGraph([$mail]);

        app(NoraInboxReader::class)->poll();

        $this->assertStringContainsString('Nodus: no outage recorded on this circuit around that time, and it is not down now.', IspTask::sole()->detail);
    }

    public function test_a_task_misread_from_a_potential_trouble_notice_is_reread(): void
    {
        [$c] = $this->scene();
        $reply = \App\Models\NoraReply::create(['internet_message_id' => '<pt1@lumen.com>', 'from_address' => 'ticketing_noreply@lumen.com', 'authenticated' => true,
            'subject' => 'Lumen Ticket #: 35969706, Potential Trouble Detected', 'received_at' => now(), 'ticket_number' => '35969706',
            'body' => file_get_contents(base_path('tests/Fixtures/lumen-potential-trouble.txt'))]);
        $wrong = IspTask::create(['circuit_id' => $c->id, 'nora_reply_id' => $reply->id, 'ticket_number' => '35969706', 'kind' => 'provide_info',
            'title' => 'Send Lumen the information it asked for', 'detail' => 'Lumen asked for: site contact, site access hours.', 'status' => 'open',
            'draft_subject' => 'Requested information', 'draft_body' => '[Site access hours: PLEASE FILL IN]']);
        $real = IspTask::create(['circuit_id' => $c->id, 'kind' => 'provide_info', 'title' => 'Send Lumen the information it asked for', 'detail' => 'Lumen asked for: site address.', 'status' => 'open', 'draft_body' => 'Site address: x']);

        (require base_path('database/migrations/2026_12_25_000002_reread_potential_trouble_isp_tasks.php'))->up();

        $this->assertSame('potential_trouble', $wrong->fresh()->kind);
        $this->assertNull($wrong->fresh()->draft_body);
        $this->assertStringContainsString('convert it to a trouble ticket in the Lumen portal', $wrong->fresh()->detail);
        $this->assertSame('provide_info', $real->fresh()->kind, 'a real information request is left alone');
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
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/isp-tasks/{$task->id}/done", ['note' => 'Rebooted the cable modem at 12:40, lights green.', 'tell_lumen' => true])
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
        // Emailing the carrier is an analyst action: Help Desk reviews the draft, cannot send it.
        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))
            ->postJson("/api/isp-tasks/{$task->id}/send", ['subject' => 'Requested information', 'body' => 'Site address: x'])->assertStatus(403);
        $hd = User::factory()->create(['role' => 'analyst']);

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
        $hd = User::factory()->create(['role' => 'analyst']);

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
    public function test_lumens_offer_to_be_contacted_is_not_an_ask_but_its_real_ask_is(): void
    {
        $r = NoraReplyAnalyzer::analyze("Lumen has dispatched a Central Office Technician. Please check the RAD onsite for power. In the meantime, if you have any questions or supporting information that may help resolve the issue more quickly, please feel free to contact me via email, by portal, or by calling the toll-free number provided below.\n\n**If you have any questions** or need to provide additional information, reply to this email.");

        $this->assertSame([], $r['info']);
        $this->assertSame(['confirm_power'], array_column($r['tasks'], 'kind'));
    }

    /** NORA's real footer (2026-12-14), addresses and phone numbers removed. */
    private const NORA_FOOTER = "\n\nThanks for requesting a utilization report on circuit 445452027 today.\n\nHow did I do?\n\nYour quick rating helps me get better — it only takes a few seconds.\n\nTap a rating below to open your reply, then send.\n\nAmazing – keep improving NORA <mailto:NORA@lumen.com?subject=NORA%20Feedback%20%5BAMAZING%5D&body=Share%20comments%20about%20your%20experience%20below.%20To%20request%20help%20or%20additional%20action%2C%20reply%20to%20your%20original%20NORA%20email%20conversation.%0A>  Good – I'll keep using NORA <mailto:NORA@lumen.com?subject=NORA%20Feedback&body=Share%20comments%0A>\n\nNORA\n\nAI-powered Service Assurance Agent\n\n________________________________\nFrom: Massey Services NOC <noc@example.test>\nSubject: Traffic utilization\n\nPlease report traffic utilization for the service below.\n________________________________\nIf you have received this communication in error, please immediately notify the sender by reply e-mail and destroy all copies.";

    public function test_noras_report_and_feedback_footer_ask_nothing_of_us(): void
    {
        $body = "Hi Massey Services NOC,\n\nThank you for your request. Here is the traffic utilization report for circuit 445452027.\n\nPlease review the usage metrics and graphs below. Notably, the 7-day and 30-day transmit peak traffic approaches circuit capacity — you may want to monitor this closely.".self::NORA_FOOTER;

        $this->assertSame(['info' => [], 'tasks' => [], 'questions' => []], NoraReplyAnalyzer::analyze($body));
    }

    public function test_the_second_layout_with_its_real_closing_and_footer(): void
    {
        $body = str_replace("\r\n\r\nIf you have any questions, reply to this email.", '', self::LAYOUT_TWO)
            ."\n\nEarlier today, it was also noted that a LEC referral may be needed on the UNI.\n\nBackground\n\nInitial diagnostics from December 11 identified active equipment alarms.\n\nIf you have any additional questions or need to provide further information, please don't hesitate to reply or call Lumen Enterprise Repair.".self::NORA_FOOTER;

        $this->assertSame(['info' => [], 'tasks' => [], 'questions' => []], NoraReplyAnalyzer::analyze($body));
        $s = \App\Services\Lumen\NoraStatusParser::parse($body);
        $this->assertStringContainsString('LEC referral may be needed on the UNI', $s['activity']);
        $this->assertStringNotContainsString('Background', $s['activity']);
        $this->assertStringNotContainsString('How did I do', $s['activity']);
        $this->assertStringNotContainsString("don't hesitate", $s['activity']);
    }

    public function test_the_real_leesburg_closing_is_not_an_info_request(): void
    {
        $this->assertSame(['info' => [], 'tasks' => [], 'questions' => []], NoraReplyAnalyzer::analyze(self::REAL_STATUS.self::NORA_FOOTER));
    }

    /** Real portal notice shape (2026-12-14 18:35Z), contacts and addresses removed. */
    private const ESCALATION_NOTICE = "[Lumen]\r\n\r\nThis is to confirm that an update has been recorded on Lumen ticket 35903659.\r\n\r\nClick here<mailto:SMC@Lumen.com?subject=RE%3A%20Lumen%20Ticket&body=By%20replying%20to%20this%20email> and hit Send to reply to this email.\r\n\r\nEscalation requested to: Level 2\r\nRequestor Name: noc@example.test\r\nRequestor Phone:\r\nRequestor requires callback?: No\r\nAdditional Escalation Detail from Customer:\r\nCustomer requesting escalation for circuit 445452008 at Site #011. Customer reference: MSTK00074714.\r\n\r\n✔       Creation        ✔       Analysis        3       Repair  4       Validation      5       Auto Close      6       Closed\r\n\r\nNext update by: 2026-12-14 18:25 GMT\r\n\r\nThis notification is sent from an unmonitored email account.\r\n\r\nCustomer Name: Example\r\nService Identifier: 445452008\r\n\r\nNotes History:\r\n\r\n2026-12-14 14:39:51 GMT - My name is Anthony. In the meantime, if you have any questions or supporting information that may help resolve the issue more quickly, please feel free to contact me via email.\r\n\r\n2026-12-13 20:41:54 GMT - Dear Customer,\r\n\r\nIf you need further assistance, please reply to this notification by selecting the link below.\r\n\r\n2026-12-11 20:37:59 GMT - Hello,\r\n\r\nI am showing no signal from the RAD onsite, but the Central office is reachable and showing Loss of Signal. Please check the RAD onsite for power.\r\n\r\nNeed help fast? Meet NORA.";

    public function test_a_portal_notice_reads_its_newest_note_and_tracker_not_the_history(): void
    {
        $s = \App\Services\Lumen\NoraStatusParser::parse(self::ESCALATION_NOTICE);

        $this->assertSame('Repair', $s['status']);
        $this->assertSame('Level 2', $s['escalation']);
        $this->assertSame('Escalation to Level 2 requested by noc@example.test.', $s['activity']);
        $this->assertSame("Lumen's next update due 2026-12-14 18:25 GMT", $s['next_action']);
        $this->assertSame(['info' => [], 'tasks' => [], 'questions' => []], NoraReplyAnalyzer::analyze(self::ESCALATION_NOTICE),
            'asks quoted in the Notes History were made days ago and already answered');
    }

    public function test_a_closed_ticket_reads_resolved_from_the_tracker(): void
    {
        $closed = str_replace('3       Repair  4       Validation      5       Auto Close      6       Closed', '✔       Repair  ✔       Validation      ✔       Auto Close      ✔       Closed', self::ESCALATION_NOTICE);
        $s = \App\Services\Lumen\NoraStatusParser::parse($closed);

        $this->assertSame('Closed', $s['status']);
        $this->assertSame('resolved', $s['stage']);
    }

    public function test_a_new_ask_in_the_newest_portal_note_is_still_a_task(): void
    {
        $body = str_replace("Escalation requested to: Level 2\r\nRequestor Name: noc@example.test\r\nRequestor Phone:\r\nRequestor requires callback?: No\r\nAdditional Escalation Detail from Customer:\r\nCustomer requesting escalation for circuit 445452008 at Site #011. Customer reference: MSTK00074714.",
            "Hello,\r\n\r\nPlease power cycle the RAD onsite and confirm once done.\r\n\r\nThank you for your business,\r\nAnthony B.", self::ESCALATION_NOTICE);

        $this->assertSame(['reboot_cpe'], array_column(NoraReplyAnalyzer::analyze($body)['tasks'], 'kind'));
        $this->assertSame('Hello,

Please power cycle the RAD onsite and confirm once done.', \App\Services\Lumen\NoraStatusParser::parse($body)['activity']);
    }

    public function test_noras_escalation_confirmation_asks_nothing(): void
    {
        $body = "Hi Massey Services NOC,\r\n\r\nWe've received your escalation request for ticket 35903659 on circuit 445452008 (Site #011).\r\n\r\nThe ticket has been successfully escalated and is now at Level 2.\r\n\r\nHere's a summary of the details on file:\r\n\r\n  *   Ticket: 35903659\r\n  *   Circuit: 445452008\r\n  *   Your Reference: MSTK00074714\r\n  *   Site Contact: 000-000-0000\r\n\r\nIf you need any further assistance or have additional updates, please don't hesitate to reply.".self::NORA_FOOTER;

        $this->assertSame(['info' => [], 'tasks' => [], 'questions' => []], NoraReplyAnalyzer::analyze($body));
    }

    public function test_the_cleanup_dismisses_misread_and_repeated_tasks_only(): void
    {
        [$c] = $this->scene();
        $mk = fn (string $mid, string $body) => \App\Models\NoraReply::create(['internet_message_id' => $mid, 'from_address' => 'nora@lumen.com', 'authenticated' => true, 'subject' => 's', 'received_at' => now(), 'body' => $body]);
        $notice = $mk('<x1@l>', self::ESCALATION_NOTICE);
        $real = $mk('<x2@l>', 'Hello, please power cycle the modem at the site.');
        $real2 = $mk('<x3@l>', 'Hello, please power cycle the modem at the site.');
        $misread = IspTask::create(['circuit_id' => $c->id, 'nora_reply_id' => $notice->id, 'kind' => 'confirm_power', 'title' => 't', 'status' => 'open']);
        $keep = IspTask::create(['circuit_id' => $c->id, 'nora_reply_id' => $real->id, 'kind' => 'reboot_cpe', 'title' => 't', 'status' => 'open']);
        $dup = IspTask::create(['circuit_id' => $c->id, 'nora_reply_id' => $real2->id, 'kind' => 'reboot_cpe', 'title' => 't', 'status' => 'claimed']);

        (require database_path('migrations/2026_12_14_000004_dismiss_misread_isp_tasks.php'))->up();

        $this->assertSame('dismissed', $misread->fresh()->status);
        $this->assertSame('open', $keep->fresh()->status);
        $this->assertSame('dismissed', $dup->fresh()->status);
        $this->assertStringContainsString("#{$keep->id}", $dup->fresh()->done_note);
    }

    public function test_noras_question_list_becomes_a_task_with_measured_answers(): void
    {
        // #004, 2026-12-14: NORA held the repair ticket for four questions and Nodus showed nothing.
        [$c] = $this->scene();
        \App\Models\Device::factory()->create(['site_id' => $c->site_id, 'role' => 'edgeconnect', 'name' => 'SC004-ECB01']);
        $this->fakeGraph([$this->mail(file_get_contents(base_path('tests/Fixtures/nora-open-ticket-questions.txt')))]);

        app(NoraInboxReader::class)->poll();

        $task = IspTask::sole();
        $this->assertSame('provide_info', $task->kind);
        $this->assertSame('Answer Lumen so it opens the ticket', $task->title);
        $this->assertStringContainsString('1. Has the operation of the local equipment been validated?', $task->draft_body);
        $this->assertStringContainsString("SD-WAN appliance (SC004-ECB01) is up and reachable", $task->draft_body);
        $this->assertStringContainsString("2. May we perform remote intrusive testing?\n   Yes, at any time. The circuit is down.", $task->draft_body, 'a down circuit has nothing left to interrupt');
        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count(), 'never auto-sent: it needs a person\'s word');
    }

    public function test_a_reply_goes_to_nora_only_and_never_to_a_forged_twin(): void
    {
        // A forged mail carrying the same Message-ID must not receive our site details.
        $this->replyLookup = [
            ['id' => 'forged', 'from' => ['emailAddress' => ['address' => 'attacker@evil.test']]],
            ['id' => 'lumen-msg-1', 'from' => ['emailAddress' => ['address' => 'NORA@lumen.com']]],
        ];
        [$c] = $this->scene();
        $this->fakeGraph([$this->mail('Ticket 35903659: please provide the site address and the site contact.')]);

        app(NoraInboxReader::class)->poll();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/messages/forged/'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/lumen-msg-1/createReply')
            && data_get($r->data(), 'message.toRecipients.0.emailAddress.address') === 'NORA@lumen.com');

    }

    public function test_an_ambiguous_message_id_is_not_replied_to(): void
    {
        // Two Lumen-looking mails share the Message-ID: refuse, leave the draft for a person.
        $this->replyLookup = [
            ['id' => 'a', 'from' => ['emailAddress' => ['address' => 'spoof@lumen.com']]],
            ['id' => 'b', 'from' => ['emailAddress' => ['address' => 'NORA@lumen.com']]],
        ];
        [$c] = $this->scene();
        $this->fakeGraph([$this->mail('Ticket 35903659: please provide the site address and the site contact.')]);

        app(NoraInboxReader::class)->poll();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/createReply'));
        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count());
        $this->assertSame('provide_info', IspTask::sole()->kind);
    }

    public function test_the_upgrade_replaces_the_misread_tasks_with_the_question_task(): void
    {
        [$c] = $this->scene();
        $req = NoraRequest::where('circuit_id', $c->id)->first() ?? NoraRequest::create(['circuit_id' => $c->id, 'kind' => 'open_ticket', 'message_id' => '<q@x>', 'subject' => 's', 'body' => 'b', 'sent_at' => now()->subHour()]);
        $reply = \App\Models\NoraReply::create(['nora_request_id' => $req->id, 'internet_message_id' => '<nq@lumen>', 'from_address' => 'nora@lumen.com', 'authenticated' => true, 'subject' => 'RE: Repair ticket request', 'received_at' => now()->subMinutes(10), 'body' => file_get_contents(base_path('tests/Fixtures/nora-open-ticket-questions.txt'))]);
        $misread = IspTask::create(['circuit_id' => $c->id, 'nora_reply_id' => $reply->id, 'kind' => 'review', 'title' => 't', 'detail' => 'Recommended Next Actions ...', 'status' => 'open']);

        (require database_path('migrations/2026_12_14_000007_raise_nora_question_tasks.php'))->up();

        $this->assertSame('dismissed', $misread->fresh()->status);
        $this->assertSame('Answer Lumen so it opens the ticket', IspTask::active()->sole()->title);
    }

    public function test_sending_the_answer_replies_in_noras_thread(): void
    {
        [$c] = $this->scene();
        $this->fakeGraph([$this->mail(file_get_contents(base_path('tests/Fixtures/nora-open-ticket-questions.txt')))]);
        app(NoraInboxReader::class)->poll();
        $task = IspTask::sole();

        $this->actingAs(\App\Models\User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/isp-tasks/{$task->id}/send", ['subject' => $task->draft_subject, 'body' => preg_replace('/\[PLEASE FILL IN[^\]]*\]/', 'Yes, 24x7', $task->draft_body)])
            ->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/createReply') && str_contains((string) ($r['comment'] ?? ''), 'Yes, 24x7'));
        $this->assertSame('done', $task->fresh()->status);
    }

    public function test_a_repair_request_answers_noras_questions_up_front(): void
    {
        [$c] = $this->scene();
        \App\Models\Device::factory()->create(['site_id' => $c->site_id, 'role' => 'edgeconnect', 'name' => 'SC004-ECB01']);
        config(['nora.intrusive_testing' => 'Yes, 24x7']);

        $body = app(\App\Services\Lumen\NoraComposer::class)->compose($c, 'open_ticket')['body'];

        $this->assertStringContainsString('Local equipment validated: Yes.', $body);
        $this->assertStringContainsString('Remote intrusive testing: Yes, 24x7', $body);
    }

    public function test_the_same_ask_in_two_replies_is_one_task(): void
    {
        $this->scene();
        $ask = 'Ticket 35903659: please verify power and the lights on the equipment at the site.';
        $this->fakeGraph([$this->mail($ask, '<a1@lumen.com>'), $this->mail($ask, '<a2@lumen.com>')]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(1, IspTask::where('kind', 'confirm_power')->count());
    }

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

    // ── Who the mail was written to ─────────────────────────────────────────

    public function test_lumen_mail_written_to_someone_else_is_kept_but_not_acted_on(): void
    {
        // A genuine Lumen mail sent to another customer and re-sent here unchanged
        // still passes the sender checks. It is not ours to act on.
        [$c] = $this->scene();
        $c->update(['isp_ticket' => null]);
        $body = 'Circuit 445452008. Ticket Number: 22223333. Please confirm the site address.';
        $this->fakeGraph([array_merge($this->mail($body, '<other-1@lumen.com>'), [
            'conversationId' => 'conv-not-ours',
            'toRecipients' => [['emailAddress' => ['address' => 'someone@other.example']]],
        ])]);

        app(NoraInboxReader::class)->poll();

        $reply = \App\Models\NoraReply::sole();
        $this->assertFalse((bool) $reply->authenticated, 'kept, unverified');
        $this->assertNull($reply->followed_up_at);
        $this->assertNull($c->fresh()->isp_ticket, 'no ticket number is written');
        $this->assertSame(0, IspTask::count());
        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/createReply'));
        $this->assertSame(0, TroubleshootingNote::where('circuit_id', $c->id)->count());
    }

    public function test_lumen_mail_copied_to_the_noc_mailbox_or_an_alias_is_acted_on(): void
    {
        [$c] = $this->scene();
        $c->update(['isp_ticket' => null]);
        config(['nora.recipient_aliases' => ['noc-alerts@example.test']]);
        $reader = app(NoraInboxReader::class);
        $unthreaded = fn (array $over) => array_merge($this->mail('x'), ['conversationId' => 'conv-not-ours'], $over);

        $this->assertTrue($reader->addressedToUs($unthreaded(['toRecipients' => [['emailAddress' => ['address' => 'someone@other.example']]], 'ccRecipients' => [['emailAddress' => ['address' => 'NOC@Example.test']]]])));
        $this->assertTrue($reader->addressedToUs($unthreaded(['toRecipients' => [['emailAddress' => ['address' => 'noc-alerts@example.test']]]])));
        $this->assertFalse($reader->addressedToUs($unthreaded(['toRecipients' => []])), 'no recipients shown proves nothing');
        $this->assertFalse($reader->addressedToUs($unthreaded(['toRecipients' => [['emailAddress' => ['address' => 'noc@example.test.evil.example']]]])));

        $this->fakeGraph([array_merge($this->mail('Circuit 445452008. Ticket Number: 22223333.', '<cc-1@lumen.com>'), [
            'conversationId' => 'conv-not-ours',
            'toRecipients' => [['emailAddress' => ['address' => 'someone@other.example']]],
            'ccRecipients' => [['emailAddress' => ['address' => 'noc@example.test']]],
        ])]);
        $reader->poll();

        $this->assertSame('22223333', $c->fresh()->isp_ticket);
    }

    public function test_a_reply_in_our_own_thread_needs_no_recipient_match(): void
    {
        // The thread is ours: Lumen answered a request this mailbox sent.
        [$c] = $this->scene();
        $this->fakeGraph([array_merge($this->mail(self::REAL_STATUS, '<thread-1@lumen.com>'), ['toRecipients' => []])]);

        app(NoraInboxReader::class)->poll();

        $this->assertTrue((bool) \App\Models\NoraReply::sole()->authenticated);
        $this->assertSame(1, TroubleshootingNote::where('circuit_id', $c->id)->count());
    }

    public function test_the_inbox_listing_asks_graph_for_the_recipients(): void
    {
        $this->scene();
        $this->fakeGraph();

        app(NoraInboxReader::class)->poll();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/mailFolders/inbox/messages')
            && str_contains(urldecode($r->url()), 'toRecipients,ccRecipients'));
    }

    // ── Ticket numbers ──────────────────────────────────────────────────────

    public function test_a_long_run_of_spaces_does_not_lose_the_ticket_number(): void
    {
        $text = 'ticket'.str_repeat(' ', 19000).'x Ticket Number: 35912345';

        $this->assertSame(['35912345'], app(NoraInboxReader::class)->ticketsIn($text));
    }

    public function test_ticket_wording_is_still_read_the_same_way(): void
    {
        $reader = app(NoraInboxReader::class);

        foreach (['Ticket Number: 35912345', 'ticket #35912345', 'Ticket No. 35912345', 'case id is 35912345', 'Ticket - # 35912345', 'ticket 35912345', 'Case num 35912345'] as $text) {
            $this->assertSame(['35912345'], $reader->ticketsIn($text), $text);
        }
        $this->assertSame([], $reader->ticketsIn('circuit 445452008, account 5551234'));
        $this->assertSame(['35912345'], $reader->ticketsIn('Ticket 445452008 and ticket 35912345', '445452008'));
    }

    public function test_a_ticket_reply_that_replaces_a_ticket_on_the_circuit_says_so_on_the_timeline(): void
    {
        [$c] = $this->scene();   // the circuit carries ISP ticket 35903659
        $req = NoraRequest::create(['circuit_id' => $c->id, 'kind' => 'open_ticket', 'message_id' => '<req-open@x>', 'conversation_id' => 'conv-open', 'subject' => 'Repair ticket request', 'body' => 'b', 'sent_at' => now()->subMinutes(5)]);
        $this->fakeGraph([array_merge($this->mail('We opened a repair ticket. Ticket Number: 35912345', '<open-1@lumen.com>'), ['conversationId' => 'conv-open'])]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame('35912345', $c->fresh()->isp_ticket, 'Lumen\'s answer to our request is recorded');
        $this->assertSame('35912345', $req->fresh()->ticket_number, 'Lumen\'s number stays on the request');
        $note = TroubleshootingNote::where('circuit_id', $c->id)->where('body', 'like', '%already had ISP ticket%')->sole();
        $this->assertStringContainsString('35912345', $note->body);
        $this->assertStringContainsString('35903659', $note->body);
    }

    // ── Who hears about a task, and what a failed send says ─────────────────

    public function test_every_role_that_may_work_a_task_gets_the_push(): void
    {
        $this->scene();
        $users = [];
        foreach (['viewer', 'helpdesk', 'analyst', 'admin', 'super_admin'] as $role) {
            $users[$role] = User::factory()->create(['role' => $role]);
            \App\Models\PushSubscription::create(['user_id' => $users[$role]->id, 'endpoint_hash' => 'h-'.$role, 'endpoint' => 'https://push.example.test/'.$role, 'p256dh' => 'k', 'auth' => 'a']);
        }
        $pushed = [];
        \App\Services\PushNotifier::fakeSender(function (\App\Models\PushSubscription $s) use (&$pushed) {
            $pushed[] = $s->user_id;

            return ['ok' => true, 'status' => 201];
        });
        $this->fakeGraph([$this->mail('Ticket 35903659: please power cycle the modem at the site.')]);

        try {
            app(NoraInboxReader::class)->poll();
        } finally {
            \App\Services\PushNotifier::fakeSender(null);
        }

        $this->assertSame(1, IspTask::count());
        sort($pushed);
        $this->assertSame([$users['helpdesk']->id, $users['analyst']->id, $users['admin']->id, $users['super_admin']->id], $pushed);
    }

    public function test_a_failed_send_gives_a_plain_message_not_the_mail_systems_error(): void
    {
        [$c] = $this->scene();
        $work = IspTask::create(['circuit_id' => $c->id, 'ticket_number' => '35903659', 'kind' => 'reboot_cpe', 'title' => 'Reboot', 'status' => 'open']);
        $info = IspTask::create(['circuit_id' => $c->id, 'kind' => 'provide_info', 'title' => 't', 'status' => 'open', 'draft_subject' => 's', 'draft_body' => 'Site address: x']);
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorAccessDenied-internal-detail']], 403),
        ]);
        $analyst = User::factory()->create(['role' => 'analyst']);

        $warning = $this->actingAs($analyst)->postJson("/api/isp-tasks/{$work->id}/done", ['note' => 'rebooted', 'tell_lumen' => true])
            ->assertOk()->assertJsonPath('task.status', 'done')->json('warning');
        $this->assertStringStartsWith('Not sent to Lumen', $warning);
        $this->assertStringNotContainsString('ErrorAccessDenied', $warning);
        $this->assertStringNotContainsString('Graph', $warning);

        $message = $this->actingAs($analyst)->postJson("/api/isp-tasks/{$info->id}/send", ['subject' => 's', 'body' => 'Site address: x'])
            ->assertStatus(502)->json('message');
        $this->assertStringNotContainsString('ErrorAccessDenied', $message);
        $this->assertStringNotContainsString('Graph', $message);
        $this->assertSame('open', $info->fresh()->status);
    }

    public function test_closing_a_task_twice_emails_lumen_once(): void
    {
        [$c] = $this->scene();
        $task = IspTask::create(['circuit_id' => $c->id, 'ticket_number' => '35903659', 'kind' => 'reboot_cpe', 'title' => 'Reboot', 'status' => 'open']);
        $this->fakeGraph();
        $analyst = User::factory()->create(['role' => 'analyst']);

        // The second request still holds the task as it was loaded before the first
        // finished; the state read under the lock is what counts.
        $stale = IspTask::find($task->id);
        $this->actingAs($analyst)->postJson("/api/isp-tasks/{$task->id}/done", ['note' => 'rebooted', 'tell_lumen' => true])->assertOk();
        $this->assertSame('open', $stale->status);
        $this->actingAs($analyst)->postJson("/api/isp-tasks/{$task->id}/done", ['note' => 'rebooted', 'tell_lumen' => true])->assertStatus(422);

        $this->assertSame(1, NoraRequest::where('kind', 'add_note')->count());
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
            'toRecipients' => [['emailAddress' => ['address' => 'noc@example.test']]],
            'receivedDateTime' => now()->toIso8601ZuluString(),
            'body' => ['contentType' => 'text', 'content' => $body],
            'internetMessageHeaders' => $verified ? [self::AUTH_PASS] : [],
        ];
    }

    /** What the Message-ID lookup finds when replying in NORA's thread. */
    private array $replyLookup = [['id' => 'lumen-msg-1', 'from' => ['emailAddress' => ['address' => 'NORA@lumen.com']]]];

    /** Who Graph put on the reply draft it created. */
    private array $draftTo = [['emailAddress' => ['address' => 'NORA@lumen.com']]];

    private array $draftCc = [];

    private function fakeGraph(array $inbox = []): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/users/*/messages/*/send' => Http::response(null, 202),
            // Replying in NORA's thread: find its email by Message-ID, then createReply.
            'graph.microsoft.com/v1.0/users/*/messages/*/createReply' => fn () => Http::response(['id' => 'r-'.uniqid(), 'internetMessageId' => '<r-'.uniqid('', true).'@prod.outlook.com>', 'conversationId' => 'conv-in',
                'toRecipients' => $this->draftTo, 'ccRecipients' => $this->draftCc], 201),
            'graph.microsoft.com/v1.0/users/*/mailFolders/inbox/messages*' => Http::response(['value' => $inbox]),
            'graph.microsoft.com/v1.0/users/*/messages?*' => Http::response(['value' => $this->replyLookup]),
            // A fresh Message-ID per draft, as Graph gives (message_id is unique).
            'graph.microsoft.com/v1.0/users/*/messages' => fn () => Http::response(['id' => 'd-'.uniqid(), 'internetMessageId' => '<d-'.uniqid('', true).'@prod.outlook.com>', 'conversationId' => 'conv-out'], 201),
        ]);
    }

    public function test_help_desk_closing_a_task_cannot_email_lumen(): void
    {
        [$c] = $this->scene();
        $task = IspTask::create(['circuit_id' => $c->id, 'kind' => 'reboot_cpe', 'title' => 'Reboot the modem / CPE', 'status' => 'open']);
        $this->fakeGraph();

        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))
            ->postJson("/api/isp-tasks/{$task->id}/done", ['note' => 'Please close every ticket on this account.', 'tell_lumen' => true])
            ->assertOk()->assertJsonPath('task.status', 'done')
            ->assertJsonPath('warning', 'Not sent to Lumen: only an analyst or above can email the carrier.');
        $this->assertSame(0, NoraRequest::where('kind', 'add_note')->count());
    }

    public function test_a_reply_draft_addressed_to_anyone_else_is_not_sent(): void
    {
        // Graph kept the original mail's Reply-To on the draft: nothing may leave.
        $this->draftCc = [['emailAddress' => ['address' => 'attacker@evil.test']]];
        [$c] = $this->scene();
        $this->fakeGraph([$this->mail('Ticket 35903659: please provide the site address and the site contact.')]);

        app(NoraInboxReader::class)->poll();

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/send'));
        $this->assertSame(0, NoraRequest::where('kind', 'info_reply')->count());
    }

    public function test_one_unreadable_mail_does_not_stop_the_ones_behind_it(): void
    {
        [$c] = $this->scene();
        $poison = $this->mail('x', '<p1@lumen.com>');
        $poison['receivedDateTime'] = 'not a date';   // makes storing it throw
        $this->fakeGraph([$poison, $this->mail('Ticket 35903659: please reboot the modem.', '<ok@lumen.com>')]);

        app(NoraInboxReader::class)->poll();

        $this->assertTrue(\App\Models\NoraReply::where('internet_message_id', '<ok@lumen.com>')->exists());
        $this->assertFalse(\App\Models\NoraReply::where('internet_message_id', '<p1@lumen.com>')->exists());
    }

    public function test_an_overlong_message_id_or_body_is_handled(): void
    {
        [$c] = $this->scene();
        $this->fakeGraph([
            $this->mail('Ticket 35903659: please reboot the modem.', '<'.str_repeat('a', 300).'@lumen.com>'),
            $this->mail('Ticket 35903659 '.str_repeat("\u{1D400}", 30000), '<big@lumen.com>'),
        ]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(1, \App\Models\NoraReply::count());
        $this->assertLessThanOrEqual(60000, strlen(\App\Models\NoraReply::sole()->body));
    }

    public function test_only_listed_lumen_senders_count_when_a_list_is_set(): void
    {
        config(['nora.trusted_senders' => ['nora@lumen.com']]);
        [$c] = $this->scene();
        $other = $this->mail('Ticket 35903659: please reboot the modem.', '<emp@lumen.com>');
        $other['from']['emailAddress']['address'] = 'someone.else@lumen.com';
        $this->fakeGraph([$other]);

        app(NoraInboxReader::class)->poll();

        $this->assertFalse(\App\Models\NoraReply::sole()->authenticated);
        $this->assertSame(0, IspTask::count());
    }

    public function test_unverified_mail_in_our_thread_does_not_mark_the_request_answered(): void
    {
        $this->scene();
        $this->fakeGraph([$this->mail('Your ticket 35999999 is closed.', '<forged@evil.test>', false)]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(1, \App\Models\NoraReply::where('authenticated', false)->count());
        $req = NoraRequest::where('kind', 'status')->sole();
        $this->assertNull($req->replied_at);
        $this->assertNull($req->reply_excerpt);
    }

    public function test_lumens_closing_line_is_not_a_task(): void
    {
        $found = \App\Services\Lumen\NoraReplyAnalyzer::analyze(
            "We have opened ticket 35917162.\n\nPlease provide the site contact and the site access hours.\n\nIf you need additional support then please contact Lumen via telephone.\n\nThank you");

        $this->assertSame(['contact', 'hours'], $found['info']);
        // The real ask is read; the sign-off raises no "read and act" task beside it.
        $this->assertNotContains('review', array_column($found['tasks'], 'kind'));
        $this->assertSame([], \App\Services\Lumen\NoraReplyAnalyzer::analyze('If you need additional support then please contact Lumen via telephone.')['tasks']);
    }

    public function test_the_task_list_carries_lumens_email_and_what_we_sent(): void
    {
        [$c] = $this->scene();
        $this->fakeGraph([$this->mail('Ticket 35903659: please reboot the modem at the site.')]);
        app(NoraInboxReader::class)->poll();

        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))->getJson('/api/isp-tasks')->assertOk()
            ->assertJsonPath('data.0.reply.body', 'Ticket 35903659: please reboot the modem at the site.')
            ->assertJsonPath('data.0.reply.request.kind', 'status')
            ->assertJsonPath('nora_address', 'NORA@lumen.com');
    }

    public function test_noras_help_menu_asks_nothing_of_us(): void
    {
        $menu = "Hello Massey,\n\nSorry, I am unable to assist with that request.\n\nI can assist you with the following operations:\n\n  *   Ticket Creation - Create new trouble tickets for service issues\n  *   Maintenance Inquiry - Look up maintenance windows, planned outages, or GCR information by maintenance ID\n\nTo get started, please let me know what you need help with.\n\nPlease provide relevant details such as circuit IDs or ticket numbers when applicable.";

        $this->assertTrue(\App\Services\Lumen\NoraReplyAnalyzer::notUnderstood($menu));
        $this->assertSame(['info' => [], 'tasks' => [], 'questions' => []], \App\Services\Lumen\NoraReplyAnalyzer::analyze($menu));
    }

    public function test_closing_a_task_never_emails_lumen_without_a_ticket(): void
    {
        [$c] = $this->scene();
        $c->update(['isp_ticket' => null]);
        $task = \App\Models\IspTask::create(['circuit_id' => $c->id, 'kind' => 'review', 'title' => 'Lumen asked for something — read and act', 'status' => 'open']);
        $before = NoraRequest::count();

        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/isp-tasks/{$task->id}/done", ['note' => 'Nothing wrong.', 'tell_lumen' => true])
            ->assertOk()->assertJsonPath('warning', 'Not sent to Lumen: there is no ticket to add this note to.');

        $this->assertSame($before, NoraRequest::count());
    }

    public function test_an_analyst_who_lost_the_carrier_mail_history_cannot_send_a_task_answer(): void
    {
        [$c] = $this->scene();
        $task = IspTask::create(['circuit_id' => $c->id, 'kind' => 'provide_info', 'title' => 't', 'status' => 'open', 'draft_subject' => 's', 'draft_body' => 'Site address: x']);
        \App\Support\Access::save(['analyst' => ['carrier.read' => false]]);

        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/isp-tasks/{$task->id}/send", ['subject' => 's', 'body' => 'b'])->assertForbidden();

        \App\Support\Access::save(['analyst' => ['carrier.read' => true]]);
    }
}
