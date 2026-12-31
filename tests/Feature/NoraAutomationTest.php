<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\IncidentTicket;
use App\Models\IspProvider;
use App\Models\NoraRequest;
use App\Models\Site;
use App\Models\User;
use App\Services\Lumen\NoraComposer;
use App\Services\Lumen\NoraInboxReader;
use App\Services\Lumen\NoraStatusScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What NORA does without a click: the master ticket travels in every email, an open
 * ticket's status is asked for on the carrier's schedule, and a ticket number in
 * verified Lumen mail reaches the circuit even when it did not answer our thread.
 */
class NoraAutomationTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH_PASS = ['name' => 'Authentication-Results', 'value' => 'spf=pass smtp.mailfrom=lumen.com; dkim=pass header.d=lumen.com;dmarc=pass action=none header.from=lumen.com;compauth=pass reason=100'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'nora.enabled' => true,
            'nora.address' => 'NORA@lumen.com',
            'nora.from_address' => 'noc@example.test',
            'nora.graph' => ['tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 'not-a-real-secret'],
        ]);
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/users/*/messages/*/send' => Http::response(null, 202),
            'graph.microsoft.com/v1.0/users/*/messages' => Http::response(['id' => 'd', 'internetMessageId' => '<d@x>', 'conversationId' => 'conv-auto'], 201),
        ]);
    }

    private function circuit(array $attrs = [], ?int $hours = 4): Circuit
    {
        $provider = IspProvider::firstOrCreate(['name' => 'Lumen']);
        $provider->update(['status_check_hours' => $hours]);
        $c = Circuit::factory()->for(Site::factory()->create(['name' => '#107 GU Palm Harbor FL']))->create(array_merge([
            'isp_name' => 'Lumen', 'isp_provider_id' => $provider->id, 'circuit_id' => '445453185',
            'status' => 'down', 'isp_ticket' => '35826358', 'monitoring_enabled' => true,
        ], $attrs));
        CircuitAlert::create(['circuit_id' => $c->id, 'cause' => 'hard_down', 'started_at' => now()->subHours(6)]);

        return $c;
    }

    private function sent(Circuit $c, int $hoursAgo, string $kind = 'open_ticket'): void
    {
        NoraRequest::create(['circuit_id' => $c->id, 'kind' => $kind, 'message_id' => '<m'.$c->id.'-'.$hoursAgo.'@x>', 'subject' => 's', 'body' => 'b', 'sent_at' => now()->subHours($hoursAgo)]);
    }

    private function lumenMail(string $body, array $over = []): array
    {
        return array_merge([
            'internetMessageId' => '<portal-'.md5($body).'@lumen.com>', 'conversationId' => 'conv-unrelated',
            'subject' => 'Lumen Repair Ticket Created', 'from' => ['emailAddress' => ['address' => 'noreply@lumen.com']],
            'toRecipients' => [['emailAddress' => ['address' => 'noc@example.test']]],
            'receivedDateTime' => now()->toIso8601ZuluString(), 'body' => ['content' => $body],
            'internetMessageHeaders' => [self::AUTH_PASS],
        ], $over);
    }

    public function test_every_email_carries_our_master_ticket(): void
    {
        $c = $this->circuit();
        IncidentTicket::create(['circuit_id' => $c->id, 'master_ticket_number' => 'MSTK00071790', 'opened_at' => now()->subHours(6)]);

        $this->assertStringContainsString('Our reference: MSTK00071790', app(NoraComposer::class)->compose($c, 'status')['body']);
    }

    public function test_status_is_asked_for_once_the_providers_interval_has_passed(): void
    {
        $due = $this->circuit();
        $this->sent($due, 5);
        $recent = $this->circuit(['circuit_id' => '445453186']);
        $this->sent($recent, 1);

        $this->assertSame(1, app(NoraStatusScheduler::class)->run());

        $auto = NoraRequest::where('sent_by', NoraStatusScheduler::SENDER)->sole();
        $this->assertSame($due->id, $auto->circuit_id);
        $this->assertSame('status', $auto->kind);
        $this->assertSame(0, app(NoraStatusScheduler::class)->run());   // the clock restarted
    }

    public function test_no_status_requests_when_off_recovered_without_ticket_or_in_a_fleet_event(): void
    {
        $off = $this->circuit(['circuit_id' => '445453101'], null);
        $this->sent($off, 9);
        IspProvider::where('name', 'Lumen')->update(['status_check_hours' => 4]);
        $off->update(['isp_provider_id' => IspProvider::create(['name' => 'Lumen Wholesale'])->id]);

        $noTicket = $this->circuit(['circuit_id' => '445453102', 'isp_ticket' => null]);
        $this->sent($noTicket, 9);

        $up = $this->circuit(['circuit_id' => '445453103', 'status' => 'up']);
        CircuitAlert::where('circuit_id', $up->id)->update(['ended_at' => now()]);
        $this->sent($up, 9);

        $this->assertSame(0, app(NoraStatusScheduler::class)->run());

        config(['nora.breaker_min' => 2, 'nora.breaker_pct' => 10]);
        $a = $this->circuit(['circuit_id' => '445453104']);
        $b = $this->circuit(['circuit_id' => '445453105']);
        $this->sent($a, 9);
        $this->sent($b, 9);

        $this->assertSame(0, app(NoraStatusScheduler::class)->run());
    }

    public function test_a_portal_ticket_email_fills_the_circuit_by_its_circuit_id(): void
    {
        $c = $this->circuit(['isp_ticket' => null]);

        app(NoraInboxReader::class)->ingest($this->lumenMail("A repair ticket has been opened.\nCircuit: 445453185\nTicket Number: 35999001"));

        $this->assertSame('35999001', $c->fresh()->isp_ticket);
        $this->assertSame('Taken from Lumen email', $c->ispTickets()->sole()->note);
    }

    public function test_our_master_ticket_in_lumen_mail_identifies_the_circuit(): void
    {
        $c = $this->circuit(['isp_ticket' => null]);
        IncidentTicket::create(['circuit_id' => $c->id, 'master_ticket_number' => 'MSTK00071790', 'opened_at' => now()]);

        app(NoraInboxReader::class)->ingest($this->lumenMail("Re your reference MSTK00071790: Ticket # 35999002 opened."));

        $this->assertSame('35999002', $c->fresh()->isp_ticket);
    }

    public function test_lumen_mail_never_overwrites_a_ticket_or_guesses_between_several(): void
    {
        $has = $this->circuit();
        $none = $this->circuit(['circuit_id' => '445453199', 'isp_ticket' => null]);
        $reader = app(NoraInboxReader::class);

        $reader->ingest($this->lumenMail("Circuit 445453185 Ticket Number: 35999003"));
        $reader->ingest($this->lumenMail("Circuit 445453199\nTicket Number: 35999004\nTicket Number: 35999005"));

        $this->assertSame('35826358', $has->fresh()->isp_ticket);
        $this->assertNull($none->fresh()->isp_ticket);
    }

    public function test_unverified_or_outage_free_mail_writes_nothing(): void
    {
        $c = $this->circuit(['isp_ticket' => null]);
        $reader = app(NoraInboxReader::class);

        $reader->ingest($this->lumenMail('Circuit 445453185 Ticket Number: 35999006', ['internetMessageHeaders' => []]));
        $this->assertNull($c->fresh()->isp_ticket);

        $c->update(['status' => 'up']);
        CircuitAlert::where('circuit_id', $c->id)->update(['ended_at' => now()]);
        $reader->ingest($this->lumenMail('Circuit 445453185 Ticket Number: 35999007'));
        $this->assertNull($c->fresh()->isp_ticket);
    }

    public function test_the_interval_is_set_on_the_isp_provider_by_an_admin(): void
    {
        $p = IspProvider::create(['name' => 'Lumen']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->putJson("/api/isp-providers/{$p->id}", ['name' => 'Lumen', 'status_check_hours' => 4])->assertOk();
        $this->assertSame(4, $p->fresh()->status_check_hours);
        $this->actingAs($admin)->putJson("/api/isp-providers/{$p->id}", ['name' => 'Lumen', 'status_check_hours' => 1])->assertUnprocessable();
        $this->actingAs($admin)->putJson("/api/isp-providers/{$p->id}", ['name' => 'Lumen', 'status_check_hours' => null])->assertOk();
        $this->assertNull($p->fresh()->status_check_hours);
    }

    public function test_a_note_that_only_mentions_restored_is_not_read_as_resolved(): void
    {
        $s = \App\Services\Lumen\NoraStatusParser::parse("An update has been recorded on Lumen ticket 35903659.\n\nThe technician found a fibre cut. Service has not been restored. We will update once the repair is complete.\n\n\u{2714} Creation \u{2714} Analysis 3 Repair 4 Validation 5 Auto Close 6 Closed\nNext update by: 2026-12-14 18:25 GMT");

        $this->assertNotNull($s);
        $this->assertNotSame('resolved', $s['stage']);
    }
}
