<?php

namespace Tests\Feature;

use App\Models\OsintCase;
use App\Models\OsintLookup;
use App\Models\User;
use App\Services\Osint\OsintDomainService;
use App\Services\Osint\OsintHeaderService;
use App\Services\Osint\OsintIpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Help Desk staff receive the "is this email safe?" questions. They get one tool for
 * it — paste the headers, read a plain verdict, send it to security — and nothing
 * else from the OSINT area.
 */
class EmailCheckTest extends TestCase
{
    use RefreshDatabase;

    private const SPOOFED = "Received: from relay.other.net (relay.other.net [41.58.10.20])\n"
        ."\tby mx.massey.example with ESMTPS id def; Mon, 30 Nov 2026 14:02:05 +0000\n"
        ."Authentication-Results: mx.massey.example; spf=fail; dkim=none; dmarc=fail header.from=example.com\n"
        ."From: \"Payroll <payroll@massey.example>\" <ceo@example.com>\n"
        ."Reply-To: urgent@replies.other.net\n"
        ."Subject: Urgent wire\n"
        ."Date: Mon, 30 Nov 2026 14:02:00 +0000\n";

    protected function setUp(): void
    {
        parent::setUp();
        $runner = fn (array $cmd) => $cmd[0] === 'whois' ? 'Creation Date: '.now()->subYears(9)->format('Y-m-d')."\n" : '';
        $domains = new OsintDomainService($runner);
        $this->app->instance(OsintDomainService::class, $domains);
        $this->app->instance(OsintHeaderService::class, new OsintHeaderService($domains, new OsintIpService, $runner));
        Http::fake([
            'rdap.org/*' => Http::response('', 500),
            'crt.sh/*' => Http::response([], 200),
            'api.certspotter.com/*' => Http::response([], 200),
            'archive.org/*' => Http::response(['archived_snapshots' => []], 200),
        ]);
    }

    private function helpDesk(): User
    {
        return User::factory()->create(['role' => 'viewer', 'can_check_email' => true]);
    }

    public function test_a_help_desk_user_gets_a_plain_verdict_and_what_to_do(): void
    {
        $res = $this->actingAs($this->helpDesk())
            ->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])
            ->assertOk();

        $res->assertJsonPath('verdict', 'dangerous');
        $res->assertJsonPath('message.from', 'ceo@example.com');
        $res->assertJsonPath('message.subject', 'Urgent wire');
        $this->assertStringContainsString('Do not reply', $res->json('advice.0'));
        $this->assertStringContainsString('DMARC failed', implode(' ', array_column($res->json('reasons'), 'text')));
        // The small answer only: no hop table, mail servers or domain records.
        $res->assertJsonMissingPath('result');
        $res->assertJsonMissingPath('hops');
    }

    public function test_the_permission_is_per_user_not_per_role(): void
    {
        $plainViewer = User::factory()->create(['role' => 'viewer']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($plainViewer)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->assertOk();
    }

    public function test_the_permission_opens_nothing_else_in_osint(): void
    {
        $agent = $this->helpDesk();

        $this->actingAs($agent)->getJson('/api/osint/cases')->assertForbidden();
        $this->actingAs($agent)->postJson('/api/osint/lookup/domain', ['target' => 'example.com'])->assertForbidden();
        $this->actingAs($agent)->postJson('/api/osint/lookup/headers', ['target' => self::SPOOFED])->assertForbidden();
        $this->actingAs($agent)->getJson('/api/osint/integrations')->assertForbidden();
    }

    public function test_sending_to_security_opens_a_case_with_the_full_analysis(): void
    {
        $agent = $this->helpDesk();
        $id = $this->actingAs($agent)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->json('lookup_id');

        $res = $this->actingAs($agent)
            ->postJson('/api/email-check/escalate', ['lookup_id' => $id, 'note' => 'User in accounting received this.'])
            ->assertCreated();

        $case = OsintCase::where('case_number', $res->json('case_number'))->firstOrFail();
        $this->assertSame('open', $case->status);
        $this->assertSame('high', $case->severity);
        $this->assertStringContainsString('ceo@example.com', $case->title);
        $this->assertStringContainsString('User in accounting received this.', $case->summary);
        $this->assertStringContainsString($agent->name, $case->summary);
        // Security sees everything: the stored result with the pasted headers, and the indicators.
        $this->assertStringContainsString('Urgent wire', $case->lookups()->first()->result['raw']);
        $this->assertEqualsCanonicalizing(
            ['ceo@example.com', 'urgent@replies.other.net', 'example.com', '41.58.10.20'],
            $case->iocs()->pluck('value')->all(),
        );
    }

    public function test_the_same_email_is_not_sent_to_security_twice(): void
    {
        $agent = $this->helpDesk();
        $id = $this->actingAs($agent)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->json('lookup_id');

        $first = $this->actingAs($agent)->postJson('/api/email-check/escalate', ['lookup_id' => $id])->json('case_number');
        $again = $this->actingAs($agent)->postJson('/api/email-check/escalate', ['lookup_id' => $id])->assertOk();

        $again->assertJsonPath('case_number', $first)->assertJsonPath('already_sent', true);
        $this->assertSame(1, OsintCase::count());
    }

    public function test_an_agent_cannot_escalate_someone_elses_check(): void
    {
        $id = $this->actingAs($this->helpDesk())->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->json('lookup_id');

        $this->actingAs($this->helpDesk())->postJson('/api/email-check/escalate', ['lookup_id' => $id])->assertNotFound();
        $this->assertSame(0, OsintCase::count());
    }

    public function test_an_admin_can_grant_the_permission_and_the_session_reports_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $agent = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($admin)->putJson("/api/users/{$agent->id}", [
            'name' => $agent->name, 'email' => $agent->email, 'role' => 'viewer', 'is_active' => true, 'can_check_email' => true,
        ])->assertOk()->assertJsonPath('can_check_email', true);

        $this->assertTrue($agent->fresh()->canCheckEmail());
        // The app shows the menu entry from what the session reports.
        $this->actingAs($agent->fresh())->getJson('/api/user')->assertOk()->assertJsonPath('can_check_email', true);
    }

    public function test_the_check_is_not_refused_because_of_requests_made_elsewhere(): void
    {
        // Plain throttles share one per-user counter. An agent who had clicked around
        // the app got "Too Many Attempts" on their very first email check.
        $agent = $this->helpDesk();
        $shared = sha1((string) $agent->id);
        for ($i = 0; $i < 60; $i++) {
            \Illuminate\Support\Facades\RateLimiter::hit($shared, 60);
        }

        $this->actingAs($agent)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->assertOk();
    }

    public function test_a_paste_with_blank_lines_gets_the_same_verdict(): void
    {
        $res = $this->actingAs($this->helpDesk())
            ->postJson('/api/email-check/analyze', ['target' => str_replace("\n", "\n\n", self::SPOOFED)])
            ->assertOk();

        $res->assertJsonPath('verdict', 'dangerous');
        $res->assertJsonPath('message.from', 'ceo@example.com');
    }

    public function test_incomplete_headers_are_never_reported_safe(): void
    {
        $res = $this->actingAs($this->helpDesk())
            ->postJson('/api/email-check/analyze', ['target' => "Received: from a (a [93.184.216.40]) by b; Mon, 30 Nov 2026 14:02:05 +0000\n"])
            ->assertOk();

        $res->assertJsonPath('verdict', 'incomplete');
        $this->assertStringContainsString('could not be checked', $res->json('advice.0'));
    }

    public function test_the_help_desk_sees_every_domain_and_address_that_was_checked(): void
    {
        $res = $this->actingAs($this->helpDesk())
            ->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])
            ->assertOk();

        $this->assertEqualsCanonicalizing(['example.com', 'other.net'], array_column($res->json('domains'), 'domain'));
        $res->assertJsonPath('ips.0.ip', '41.58.10.20');
        $res->assertJsonPath('ips.0.role', 'Sent from');
    }

    private function sendToSecurity(?User $agent = null): array
    {
        $agent ??= $this->helpDesk();
        $id = $this->actingAs($agent)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->json('lookup_id');

        return [$agent, $this->actingAs($agent)->postJson('/api/email-check/escalate', ['lookup_id' => $id])->json('case_number')];
    }

    public function test_a_report_waits_for_security_until_acknowledged(): void
    {
        // "Send to security" that nobody notices is worse than no button. The report
        // stays unread, and keeps alerting, until someone in security acknowledges it.
        $security = User::factory()->create(['role' => 'super_admin']);
        [, $number] = $this->sendToSecurity();

        $res = $this->actingAs($security)->getJson('/api/osint/reports')->assertOk();
        $res->assertJsonPath('count', 1);
        $res->assertJsonPath('data.0.case_number', $number);
        $res->assertJsonPath('data.0.verdict', 'malicious');

        $case = OsintCase::where('case_number', $number)->firstOrFail();
        $this->actingAs($security)->postJson("/api/osint/cases/{$case->id}/acknowledge")->assertOk();
        $this->actingAs($security)->getJson('/api/osint/reports')->assertJsonPath('count', 0);
    }

    public function test_starting_work_on_a_report_acknowledges_it(): void
    {
        $security = User::factory()->create(['role' => 'super_admin']);
        [, $number] = $this->sendToSecurity();
        $case = OsintCase::where('case_number', $number)->firstOrFail();

        $this->actingAs($security)->postJson("/api/osint/cases/{$case->id}/status", ['status' => 'investigating'])->assertOk();

        $this->assertNotNull($case->fresh()->acknowledged_at);
        $this->assertSame($security->id, $case->fresh()->acknowledged_by);
    }

    public function test_the_help_desk_cannot_read_the_report_queue(): void
    {
        $this->actingAs($this->helpDesk())->getJson('/api/osint/reports')->assertForbidden();
    }

    public function test_a_report_is_pushed_to_security_devices_only(): void
    {
        $security = User::factory()->create(['role' => 'super_admin']);
        $analyst = User::factory()->create(['role' => 'analyst']);
        foreach ([$security, $analyst] as $u) {
            \App\Models\PushSubscription::create([
                'user_id' => $u->id, 'endpoint' => "https://fcm.googleapis.com/fcm/send/{$u->id}", 'endpoint_hash' => sha1((string) $u->id),
                'p256dh' => 'k', 'auth' => 'a', 'min_severity' => 'critical',
            ]);
        }
        $sentTo = [];
        \App\Services\PushNotifier::fakeSender(function ($sub, string $payload) use (&$sentTo) {
            $sentTo[] = [$sub->user_id, json_decode($payload, true)];

            return ['ok' => true, 'status' => 201];
        });

        try {
            [, $number] = $this->sendToSecurity();
        } finally {
            \App\Services\PushNotifier::fakeSender(null);
        }

        $this->assertSame([$security->id], array_column($sentTo, 0));
        $this->assertStringContainsString($number, json_encode($sentTo[0][1]));
    }

    public function test_the_mojo_ticket_travels_with_the_report(): void
    {
        $security = User::factory()->create(['role' => 'super_admin']);
        $agent = $this->helpDesk();
        $id = $this->actingAs($agent)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->json('lookup_id');

        $this->actingAs($agent)->postJson('/api/email-check/escalate', ['lookup_id' => $id, 'mojo_ticket' => ' #1234567 '])
            ->assertCreated()->assertJsonPath('mojo_ticket', '1234567');

        $this->actingAs($security)->getJson('/api/osint/reports')->assertJsonPath('data.0.mojo_ticket', '1234567');
        $case = OsintCase::firstOrFail();
        $this->assertSame('1234567', $case->mojo_ticket);
        $this->assertStringContainsString('Mojo ticket 1234567', $case->summary);
        $this->actingAs($security)->getJson('/api/osint/cases')->assertJsonPath('data.0.mojo_ticket', '1234567');
    }

    public function test_a_mojo_ticket_is_optional_and_must_look_like_a_ticket_number(): void
    {
        $agent = $this->helpDesk();
        $id = $this->actingAs($agent)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->json('lookup_id');

        $this->actingAs($agent)->postJson('/api/email-check/escalate', ['lookup_id' => $id, 'mojo_ticket' => '<script>x</script>'])
            ->assertStatus(422)->assertJsonValidationErrors('mojo_ticket');
        $this->actingAs($agent)->postJson('/api/email-check/escalate', ['lookup_id' => $id])
            ->assertCreated()->assertJsonPath('mojo_ticket', null);
    }

    public function test_security_can_add_or_correct_the_mojo_ticket_later(): void
    {
        $security = User::factory()->create(['role' => 'super_admin']);
        $agent = $this->helpDesk();
        $id = $this->actingAs($agent)->postJson('/api/email-check/analyze', ['target' => self::SPOOFED])->json('lookup_id');
        $this->actingAs($agent)->postJson('/api/email-check/escalate', ['lookup_id' => $id]);
        $case = OsintCase::firstOrFail();

        $this->actingAs($security)->postJson("/api/osint/cases/{$case->id}/status", ['status' => 'open', 'mojo_ticket' => '7654321'])->assertOk();

        $this->assertSame('7654321', $case->fresh()->mojo_ticket);
    }

    public function test_the_help_desk_sees_the_mail_servers_and_their_cves(): void
    {
        $headers = "Received: from web01.oldcorp.example (web01.oldcorp.example [93.184.216.41])\n"
            ."\tby relay.oldcorp.example with esmtps (TLS1.3) (Exim 4.96) id 1qabc-0001; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."From: Jane <jane@example.com>\nDate: Mon, 30 Nov 2026 14:02:00 +0000\n";
        Http::fake([
            'rdap.org/*' => Http::response('', 500),'services.nvd.nist.gov/*' => Http::response(['totalResults' => 1, 'vulnerabilities' => [
            ['cve' => ['id' => 'CVE-2023-42115', 'published' => '2024-05-03', 'cisaExploitAdd' => '2024-06-01', 'descriptions' => [['lang' => 'en', 'value' => 'x']],
                'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 9.8]]]]]],
        ]], 200)]);

        $res = $this->actingAs($this->helpDesk())->postJson('/api/email-check/analyze', ['target' => $headers])->assertOk();

        $res->assertJsonPath('mail_servers.0.software', 'Exim');
        $res->assertJsonPath('mail_servers.0.version', '4.96');
        $res->assertJsonPath('mail_servers.0.cve_total', 1);
        $res->assertJsonPath('mail_servers.0.top_cves.0.id', 'CVE-2023-42115');
    }
}
