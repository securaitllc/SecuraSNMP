<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Osint\OsintDomainService;
use App\Services\Osint\OsintHeaderService;
use App\Services\Osint\OsintIpService;
use App\Services\Osint\OsintValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The findings of an independent review of the email check, each pinned by a test:
 * nothing the sender chose may be contacted or used as a lookup key that could tell
 * the sender their email was read, and the check must not be blinded.
 */
class OsintEmailNoContactTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<list<string>> every command started */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $runner = function (array $cmd) {
            $this->ran[] = $cmd;

            return $cmd[0] === 'whois' ? 'Creation Date: '.now()->subYears(3)->format('Y-m-d')."\n" : '';
        };
        $domains = new OsintDomainService($runner);
        $this->app->instance(OsintDomainService::class, $domains);
        $this->app->instance(OsintHeaderService::class, new OsintHeaderService($domains, new OsintIpService($runner), $runner));
        Http::fake(['*' => Http::response([], 200)]);
    }

    private function analyze(string $raw): array
    {
        return $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->postJson('/api/osint/lookup/headers', ['target' => $raw])->assertOk()->json('result');
    }

    private function args(): string
    {
        return implode("\n", array_map(fn ($c) => implode(' ', $c), $this->ran));
    }

    public function test_no_tls_or_other_connection_is_opened_to_the_senders_servers(): void
    {
        $this->analyze("Received: from x (x [93.184.216.40]) by mx.massey.example; Tue, 1 Dec 2026 14:00:00 +0000\nFrom: a@u8231.attacker.example\n");

        $this->assertStringNotContainsString('openssl', $this->args());
        $this->assertStringNotContainsString('subfinder', $this->args());
    }

    public function test_a_per_recipient_hostname_is_never_looked_up(): void
    {
        // u8231.attacker.example could be unique to one recipient; a DNS query for it
        // would reach the attacker's name server and say "this email was opened".
        $this->analyze("Received: from x (x [93.184.216.40]) by mx.massey.example; Tue, 1 Dec 2026 14:00:00 +0000\n"
            ."DKIM-Signature: v=1; d=u8231.attacker.example; s=victim-8231; b=x\n"
            ."Message-ID: <1@u8232.attacker.example>\n"
            ."From: a@u8231.attacker.example\nReply-To: b@u8233.attacker.example\n");

        $this->assertStringNotContainsString('u8231', $this->args());
        $this->assertStringNotContainsString('u8232', $this->args());
        $this->assertStringNotContainsString('u8233', $this->args());
        $this->assertStringNotContainsString('victim-8231', $this->args());
        $this->assertStringNotContainsString('www.attacker.example', $this->args());
        Http::assertNotSent(fn ($r) => str_contains(urldecode($r->url()), 'u823'));
        $this->assertStringContainsString('attacker.example', $this->args());
    }

    public function test_a_sender_written_address_gets_no_reverse_lookup(): void
    {
        $this->analyze("Received: from mx2.massey.example (mx2.massey.example [10.0.0.9]) by mx.massey.example; Tue, 1 Dec 2026 14:00:05 +0000\n"
            ."Received: from relay.example.net (relay.example.net [203.0.113.77]) by mx2.massey.example; Tue, 1 Dec 2026 14:00:03 +0000\n"
            ."Received: from fake (fake [198.51.100.66]) by relay.example.net; Tue, 1 Dec 2026 14:00:00 +0000\n"
            ."X-Originating-IP: [192.0.2.123]\nFrom: a@example.com\n");

        $this->assertStringNotContainsString('192.0.2.123', $this->args());
        $this->assertStringNotContainsString('-x 198.51.100.66', $this->args());
    }

    public function test_second_level_suffixes_are_not_one_domain(): void
    {
        $this->assertSame('evil.co.uk', OsintValidator::baseDomain('login.evil.co.uk'));
        $this->assertSame('massey.co.uk', OsintValidator::baseDomain('massey.co.uk'));
        $this->assertSame('example.com', OsintValidator::baseDomain('a.b.example.com'));
    }

    public function test_a_huge_paste_of_blank_lines_does_not_hang(): void
    {
        $raw = str_repeat("\n", 3_000_000)."Received: from x (x [93.184.216.40]) by mx.massey.example; Tue, 1 Dec 2026 14:00:00 +0000\nFrom: a@example.com\n";
        $t = microtime(true);

        $r = $this->analyze($raw);

        $this->assertSame('a@example.com', $r['summary']['from']['address']);
        $this->assertLessThan(5, microtime(true) - $t);
    }

    public function test_an_oversized_header_does_not_stall_the_check(): void
    {
        $raw = "Received: from x (x [93.184.216.40]) by mx.massey.example; Tue, 1 Dec 2026 14:00:00 +0000\n"
            .'From: '.str_repeat('a', 90_000)."\nReply-To: ".str_repeat('b.', 40_000)."\n"
            .str_repeat("Received: junk\n", 1500);
        $t = microtime(true);

        $r = $this->analyze($raw);

        $this->assertLessThan(5, microtime(true) - $t);
        $this->assertLessThanOrEqual(100, count($r['hops']));
    }

    public function test_encoded_words_are_decoded_without_trusting_the_senders_charset(): void
    {
        $d = fn (string $v) => \App\Services\Osint\HeaderText::decodeWords($v);

        $this->assertSame('Urgent wire', $d('=?UTF-8?B?VXJnZW50IHdpcmU=?='));
        $this->assertSame('Café menu', $d('=?ISO-8859-1?Q?Caf=E9_menu?='));
        $this->assertSame('ab', $d('=?utf-8?Q?a?= =?utf-8?Q?b?='));
        // A rare or invented character set is never handed to a converter.
        $this->assertSame('abc', $d('=?ISO-2022-CN-EXT?B?YWJj?='));
        $this->assertSame('abc', $d('=?X-MADE-UP?B?YWJj?='));
    }

    public function test_a_pasted_email_body_is_neither_read_nor_kept(): void
    {
        // Headers only, by decision: links and attachments are never analysed. If a
        // whole email is pasted anyway, everything after the headers is dropped.
        $raw = "Received: from x (x [93.184.216.40]) by mx.massey.example; Tue, 1 Dec 2026 14:00:00 +0000\nFrom: a@example.com\n"
            ."Content-Type: text/html\n\n".'<a href="https://evil-site.example/login">Open</a> SECRET-BODY-TEXT';

        $res = $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->postJson('/api/osint/lookup/headers', ['target' => $raw])->assertOk();

        $stored = json_encode(\App\Models\OsintLookup::findOrFail($res->json('lookup_id'))->result);
        $this->assertStringNotContainsString('SECRET-BODY-TEXT', $stored);
        $this->assertStringNotContainsString('evil-site.example', $stored);
        $this->assertArrayNotHasKey('content', $res->json('result'));
        $this->assertStringNotContainsString('evil-site', $this->args());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil-site'));
    }

    public function test_a_paste_larger_than_a_header_block_is_refused(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->postJson('/api/osint/lookup/headers', ['target' => "From: a@example.com\n\n".str_repeat('x', 250_000)])
            ->assertStatus(422);
    }

    public function test_a_full_domain_lookup_never_connects_to_the_domain(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->postJson('/api/osint/lookup/domain', ['target' => 'attacker.example'])->assertOk();

        $this->assertStringNotContainsString('openssl', $this->args());
    }

    public function test_an_unregistered_domain_is_not_rated_clean(): void
    {
        // setUp's catch-all fake would answer first; start from a clean HTTP fake.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['rdap.org/*' => Http::response([], 404), '*' => Http::response([], 200)]);
        $this->app->instance(OsintDomainService::class, new OsintDomainService(fn () => ''));

        $res = $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->postJson('/api/osint/lookup/domain', ['target' => 'secure-massey-payroll.example'])->assertOk();

        $this->assertNotSame('clean', $res->json('result.risk.verdict'));
        $this->assertContains('Not a registered domain', $res->json('result.risk.reasons'));
    }
}
