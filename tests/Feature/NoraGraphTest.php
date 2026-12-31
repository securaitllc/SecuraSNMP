<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\NoraReply;
use App\Models\NoraRequest;
use App\Models\Site;
use App\Models\User;
use App\Services\Lumen\GraphMailbox;
use App\Services\Lumen\NoraInboxReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * NORA over Microsoft Graph: Nodus sends from the NOC mailbox and reads Lumen's reply
 * from it, so the ticket number lands on the circuit without anyone retyping it.
 */
class NoraGraphTest extends TestCase
{
    use RefreshDatabase;

    private const MBX = 'noc@example.test';

    private const AUTH_PASS = ['name' => 'Authentication-Results', 'value' => 'spf=pass (sender IP is 4.68.1.1) smtp.mailfrom=lumen.com; dkim=pass (signature was verified) header.d=lumen.com;dmarc=pass action=none header.from=lumen.com;compauth=pass reason=100'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'nora.enabled' => true,
            'nora.address' => 'NORA@lumen.com',
            'nora.from_address' => self::MBX,
            'nora.graph' => ['tenant_id' => 'tenant-1', 'client_id' => 'client-1', 'client_secret' => 'not-a-real-secret'],
        ]);
    }

    private function circuit(): Circuit
    {
        $site = Site::factory()->create(['name' => '#037 Lawrenceville GA', 'site_number' => '037']);

        return Circuit::factory()->for($site)->create([
            'isp_name' => 'Lumen', 'circuit_id' => '445453113', 'monitored_ip' => '4.4.252.37',
            'gateway_ip' => '4.4.252.37', 'wan_interface' => 'wan1', 'status' => 'down', 'isp_ticket' => null,
        ]);
    }

    private function fakeGraph(array $inbox = []): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/users/*/messages/*/send' => Http::response(null, 202),
            'graph.microsoft.com/v1.0/users/*/mailFolders/inbox/messages*' => Http::response(['value' => $inbox]),
            'graph.microsoft.com/v1.0/users/*/messages' => Http::response([
                'id' => 'draft-1', 'internetMessageId' => '<draft-1@prod.outlook.com>', 'conversationId' => 'conv-1',
            ], 201),
        ]);
    }

    private function request(Circuit $c, string $kind = 'open_ticket'): NoraRequest
    {
        return NoraRequest::create([
            'circuit_id' => $c->id, 'kind' => $kind, 'message_id' => '<draft-1@prod.outlook.com>',
            'conversation_id' => 'conv-1', 'subject' => 'Repair ticket request', 'body' => 'b', 'sent_at' => now()->subMinutes(5),
        ]);
    }

    private function reply(array $over = []): array
    {
        return array_merge([
            'id' => 'm-1',
            'internetMessageId' => '<reply-1@lumen.com>',
            'conversationId' => 'conv-1',
            'subject' => 'RE: Repair ticket request — 445453113',
            'from' => ['emailAddress' => ['address' => 'NORA@lumen.com']],
            'toRecipients' => [['emailAddress' => ['address' => 'noc@example.test']]],
            'receivedDateTime' => now()->toIso8601ZuluString(),
            'body' => ['contentType' => 'text', 'content' => "Thank you. Circuit 445453113 is being investigated.\nTicket Number: 35912345"],
            'internetMessageHeaders' => [self::AUTH_PASS],
        ], $over);
    }

    public function test_send_goes_out_from_the_noc_mailbox_and_keeps_the_thread_ids(): void
    {
        Mail::fake();
        $this->fakeGraph();
        $c = $this->circuit();

        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/circuits/{$c->id}/nora/send", ['kind' => 'open_ticket'])->assertCreated();

        $row = NoraRequest::first();
        $this->assertSame('<draft-1@prod.outlook.com>', $row->message_id);
        $this->assertSame('conv-1', $row->conversation_id);
        Mail::assertNothingSent();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/users/'.rawurlencode(self::MBX).'/messages')
            && ($r['toRecipients'][0]['emailAddress']['address'] ?? null) === 'NORA@lumen.com'
            && str_contains($r['body']['content'] ?? '', '445453113'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/messages/draft-1/send'));
    }

    public function test_a_dropped_graph_connection_is_a_clear_failure_not_a_500(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out'),
        ]);
        $c = $this->circuit();

        $res = $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/circuits/{$c->id}/nora/send", ['kind' => 'open_ticket']);

        $res->assertStatus(502);
        $this->assertStringStartsWith('Not sent to Lumen:', $res->json('message'));
        $this->assertSame(0, NoraRequest::count());
    }

    public function test_a_graph_failure_is_reported_and_nothing_is_recorded(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorAccessDenied']], 403),
        ]);
        $c = $this->circuit();

        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/circuits/{$c->id}/nora/send", ['kind' => 'open_ticket'])
            ->assertStatus(502)->assertJsonPath('message', 'Graph could not create the message: ErrorAccessDenied');
        $this->assertSame(0, NoraRequest::count());
    }

    public function test_the_ticket_in_noras_reply_lands_on_the_circuit_once(): void
    {
        $c = $this->circuit();
        $req = $this->request($c);
        $this->fakeGraph([$this->reply()]);

        $reader = app(NoraInboxReader::class);
        $this->assertSame(1, $reader->poll());
        $this->assertSame(0, $reader->poll(), 'the overlap re-read must not store the reply twice');

        $this->assertSame('35912345', $c->fresh()->isp_ticket);
        $this->assertSame('35912345', $req->fresh()->ticket_number);
        $this->assertNotNull($req->fresh()->replied_at);
        $this->assertDatabaseHas('circuit_isp_tickets', ['circuit_id' => $c->id, 'ticket_number' => '35912345', 'reason' => 'nora']);
        $this->assertSame(1, NoraReply::count());
        $this->assertTrue(NoraReply::first()->authenticated);
    }

    public function test_a_reply_outside_the_conversation_is_matched_by_in_reply_to(): void
    {
        $c = $this->circuit();
        $req = $this->request($c);
        $this->fakeGraph([$this->reply([
            'conversationId' => 'other-conv',
            'internetMessageHeaders' => [self::AUTH_PASS, ['name' => 'In-Reply-To', 'value' => '<draft-1@prod.outlook.com>']],
        ])]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame($req->id, NoraReply::first()->nora_request_id);
        $this->assertSame('35912345', $c->fresh()->isp_ticket);
    }

    public function test_the_circuit_id_is_never_taken_for_a_ticket(): void
    {
        $reader = app(NoraInboxReader::class);

        $this->assertNull($reader->ticketIn('Circuit 445453113, account 5-0RKLSGBS. We are checking the service.'));
        $this->assertSame('35912345', $reader->ticketIn('Your ticket # 35912345 has been opened for circuit 445453113.'));
        $this->assertSame('35912345', $reader->ticketIn('Case number is 35912345'));
    }

    public function test_unrelated_mail_in_the_shared_mailbox_is_left_alone(): void
    {
        $c = $this->circuit();
        $this->request($c);
        $this->fakeGraph([$this->reply([
            'internetMessageId' => '<hr@example.test>', 'conversationId' => 'conv-x',
            'from' => ['emailAddress' => ['address' => 'someone@example.test']],
            'body' => ['content' => 'Lunch on Friday? Ticket number 12345678 for the raffle.'],
        ])]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame(0, NoraReply::count());
        $this->assertNull($c->fresh()->isp_ticket);
    }

    public function test_a_status_reply_is_kept_but_does_not_change_the_circuits_ticket(): void
    {
        $c = $this->circuit();
        $c->update(['isp_ticket' => '35000000']);
        $this->request($c, 'open_tickets');
        $this->fakeGraph([$this->reply(['body' => ['content' => "Open tickets:\nTicket Number: 35999999\nTicket Number: 35000000"]])]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame('35000000', $c->fresh()->isp_ticket);
        $this->assertSame('35999999', NoraReply::first()->ticket_number);
    }

    public function test_the_token_is_reused_between_calls(): void
    {
        $this->fakeGraph();
        $box = app(GraphMailbox::class);

        $box->inboxSince(now()->subDay());
        $box->inboxSince(now()->subDay());

        Http::assertSentCount(3);   // one sign-in, two reads
    }

    public function test_history_carries_the_replies(): void
    {
        $c = $this->circuit();
        $this->request($c);
        $this->fakeGraph([$this->reply()]);
        app(NoraInboxReader::class)->poll();

        // Carrier mail is read by Help Desk and up. The ids a forged mail would need to
        // quote to land in our thread stay on the server.
        $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson("/api/circuits/{$c->id}/nora")->assertStatus(403);
        $res = $this->actingAs(User::factory()->create(['role' => 'helpdesk']))
            ->getJson("/api/circuits/{$c->id}/nora")->assertOk()
            ->assertJsonPath('data.0.replies.0.ticket_number', '35912345')
            ->assertJsonPath('data.0.replies.0.authenticated', true);
        $this->assertArrayNotHasKey('message_id', $res->json('data.0'));
        $this->assertArrayNotHasKey('conversation_id', $res->json('data.0'));
    }

    public function test_check_reports_missing_configuration(): void
    {
        config(['nora.graph.client_secret' => null]);

        $this->artisan('nora:inbox --check')->assertFailed();
    }

    public function test_graph_check_is_admin_only_and_reads_the_inbox(): void
    {
        $this->fakeGraph([$this->reply()]);

        $this->actingAs(User::factory()->create(['role' => 'analyst']))->getJson('/api/nora/graph-check')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/nora/graph-check')
            ->assertOk()->assertJson(['configured' => true, 'ok' => true, 'inbox_last_7_days' => 1]);
        $this->assertSame(0, NoraReply::count(), 'the check must not store anything');
    }

    public function test_a_forged_reply_in_the_thread_is_kept_but_never_writes_a_ticket(): void
    {
        // Anyone can send mail "From: NORA@lumen.com". Without Exchange's DMARC pass,
        // the reply is shown to the NOC but its ticket number is not applied.
        $c = $this->circuit();
        $req = $this->request($c);
        $this->fakeGraph([$this->reply(['internetMessageHeaders' => [[
            'name' => 'Authentication-Results',
            'value' => 'spf=fail (sender IP is 203.0.113.9) smtp.mailfrom=lumen.com; dkim=none; dmarc=fail action=quarantine header.from=lumen.com;',
        ]]])]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame('35912345', NoraReply::first()->ticket_number);
        $this->assertFalse(NoraReply::first()->authenticated);
        $this->assertNull($req->fresh()->ticket_number);
        $this->assertNull($c->fresh()->isp_ticket);
    }

    public function test_a_burst_larger_than_one_page_is_read_to_the_end(): void
    {
        // A first-page-only read let a burst of mail fill the page; the next pass began
        // inside the same burst, read the same page again, and never got further.
        $c = $this->circuit();
        $this->request($c);
        $page1 = array_map(fn ($i) => $this->reply(['internetMessageId' => "<noise-{$i}@lumen.com>", 'conversationId' => "c-{$i}",
            'body' => ['content' => 'Automated notice'], 'receivedDateTime' => now()->subMinutes(5)->toIso8601ZuluString()]), range(1, 50));
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/next-page*' => Http::response(['value' => [$this->reply()]]),
            'graph.microsoft.com/v1.0/users/*/mailFolders/inbox/messages*' => Http::response(['value' => $page1, '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/next-page?%24skip=50']),
        ]);

        app(NoraInboxReader::class)->poll();

        $this->assertSame('35912345', $c->fresh()->isp_ticket, 'the reply on page two must be reached');
        // The next link's own query is the page marker; it must be sent as given.
        Http::assertSent(fn ($r) => str_contains($r->url(), 'next-page') && str_contains(urldecode($r->url()), '$skip=50'));
    }

    public function test_a_pass_header_written_by_the_sender_is_not_believed(): void
    {
        // Exchange puts its own verdict on top. A spoofer can add a second header
        // saying "pass" below it; only the top one is Exchange's.
        $c = $this->circuit();
        $req = $this->request($c);
        $this->fakeGraph([$this->reply(['internetMessageHeaders' => [
            ['name' => 'Authentication-Results', 'value' => 'spf=fail (sender IP is 203.0.113.9) smtp.mailfrom=lumen.com; dkim=none; dmarc=fail action=quarantine header.from=lumen.com;compauth=fail reason=000'],
            self::AUTH_PASS,
        ]])]);

        app(NoraInboxReader::class)->poll();

        $this->assertNull($req->fresh()->ticket_number);
        $this->assertNull($c->fresh()->isp_ticket);
    }

    public function test_a_look_alike_domain_does_not_pass(): void
    {
        $reader = app(NoraInboxReader::class);
        $mail = fn (string $auth) => ['from' => ['emailAddress' => ['address' => 'NORA@lumen.com']],
            'internetMessageHeaders' => [['name' => 'Authentication-Results', 'value' => $auth]]];

        $this->assertTrue($reader->fromLumen($mail(self::AUTH_PASS['value'])));
        $this->assertFalse($reader->fromLumen($mail('dmarc=pass action=none header.from=lumen.com.evil.test;compauth=pass reason=100')));
        $this->assertFalse($reader->fromLumen($mail('dmarc=pass action=none header.from=lumen.com;compauth=fail reason=001')));
    }

    public function test_the_mailbox_log_is_super_admin_only_and_carries_everything(): void
    {
        $c = $this->circuit();
        $this->request($c);
        $this->fakeGraph([
            $this->reply(),
            $this->reply(['internetMessageId' => '<notice@lumen.com>', 'conversationId' => 'c-other', 'subject' => 'Maintenance notice', 'body' => ['content' => 'Planned work tonight.']]),
        ]);
        app(NoraInboxReader::class)->poll();

        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/nora/mailbox')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->getJson('/api/nora/mailbox')
            ->assertOk()
            ->assertJsonPath('status.configured', true)
            ->assertJsonPath('requests.0.circuit.site.name', '#037 Lawrenceville GA')
            ->assertJsonPath('requests.0.replies.0.ticket_number', '35912345')
            ->assertJsonPath('unmatched.0.subject', 'Maintenance notice')
            ->assertJsonMissingPath('status.client_secret');
    }

    public function test_the_mailbox_page_reports_what_graph_did_not_what_is_configured(): void
    {
        // The chips read "Mailbox connected / Sending on" whenever the credentials
        // were filled in, through an expired secret or a revoked permission.
        $admin = User::factory()->create(['role' => 'super_admin']);
        $c = $this->circuit();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorAccessDenied']], 403),
        ]);

        try {
            app(NoraInboxReader::class)->poll();
        } catch (\Throwable) {
        }
        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/circuits/{$c->id}/nora/send", ['kind' => 'open_ticket'])->assertStatus(502);

        $st = $this->actingAs($admin)->getJson('/api/nora/mailbox')->assertOk()->json('status');
        $this->assertNull($st['read_ok_at']);
        $this->assertStringContainsString('ErrorAccessDenied', $st['read_error']['message']);
        $this->assertFalse($st['last_send']['ok']);
        $this->assertStringContainsString('ErrorAccessDenied', $st['last_send']['error']);

        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeGraph();
        app(NoraInboxReader::class)->poll();
        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/circuits/{$c->id}/nora/send", ['kind' => 'open_ticket'])->assertCreated();

        $st = $this->actingAs($admin)->getJson('/api/nora/mailbox')->assertOk()->json('status');
        $this->assertNotNull($st['read_ok_at']);
        $this->assertTrue($st['last_send']['ok']);
    }
}
