<?php

namespace Tests\Feature;

use App\Models\OsintIntegration;
use App\Models\User;
use App\Services\Osint\OsintDomainService;
use App\Services\Osint\OsintHeaderService;
use App\Services\Osint\OsintIpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pasting an email's headers should answer the questions an analyst asks of them:
 * is the sender who it says, where did it really come from, and did it pass the
 * receiving server's checks — with the origin and the sender's domain checked live.
 */
class OsintHeaderAnalysisTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<list<string>> every command the services tried to run */
    private array $ran = [];

    private function super(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    private function services(array $dns = [], bool $nvdDown = false): void
    {
        $runner = function (array $cmd) use ($dns) {
            $this->ran[] = $cmd;
            if ($cmd[0] === 'whois') {
                return 'Creation Date: '.now()->subYears(9)->format('Y-m-d')."\n";
            }

            return $cmd[0] === 'dig' ? ($dns[implode(' ', array_slice($cmd, 3))] ?? '') : '';
        };
        $domains = new OsintDomainService($runner);
        $this->app->instance(OsintDomainService::class, $domains);
        $this->app->instance(OsintHeaderService::class, new OsintHeaderService($domains, new OsintIpService, $runner));

        Http::fake([
            'crt.sh/*' => Http::response([['name_value' => 'www.example.com']], 200),
            'api.certspotter.com/*' => Http::response([], 200),
            'archive.org/*' => Http::response(['archived_snapshots' => ['closest' => ['timestamp' => '20100101000000']]], 200),
            'services.nvd.nist.gov/*' => $nvdDown ? Http::response('', 503) : Http::response(['totalResults' => 2, 'vulnerabilities' => [
                ['cve' => ['id' => 'CVE-2023-42115', 'published' => '2024-05-03T03:15:00', 'cisaExploitAdd' => '2024-06-01',
                    'descriptions' => [['lang' => 'en', 'value' => 'Exim AUTH out-of-bounds write remote code execution.']],
                    'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 9.8]]]]]],
                ['cve' => ['id' => 'CVE-2022-3559', 'published' => '2022-10-17T00:15:00',
                    'descriptions' => [['lang' => 'en', 'value' => 'Use after free in Exim.']],
                    'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 7.5]]]]]],
            ]], 200),
            'api.ipdata.co/*' => Http::response([
                'city' => 'Lagos', 'country_name' => 'Nigeria',
                'asn' => ['asn' => 'AS37282', 'name' => 'Mainone', 'route' => '41.58.0.0/16'],
                'threat' => ['is_threat' => true, 'is_proxy' => false],
            ], 200),
        ]);
    }

    private const SPOOFED = <<<'EOT'
Received: from mx.massey.example (mx.massey.example [10.1.1.5])
	by mailstore.massey.example with ESMTP id abc;
	Mon, 30 Nov 2026 14:02:10 +0000
Authentication-Results: mx.massey.example;
	spf=fail smtp.mailfrom=bounce.other.net;
	dkim=none; dmarc=fail header.from=example.com
Received: from relay.other.net (relay.other.net [41.58.10.20])
	by mx.massey.example with ESMTPS id def;
	Mon, 30 Nov 2026 14:02:05 +0000
Authentication-Results: forged.example; spf=pass; dkim=pass; dmarc=pass
Return-Path: <bounce@bounce.other.net>
From: "Payroll <payroll@massey.example>" <ceo@example.com>
Reply-To: urgent@replies.other.net
To: someone@massey.example
Subject: =?UTF-8?B?VXJnZW50IHdpcmU=?=
Date: Mon, 30 Nov 2026 14:02:00 +0000
Message-ID: <1234@relay.other.net>

Body text that must be ignored. From: nobody@ignored.example
EOT;

    public function test_a_spoofed_message_is_read_as_one(): void
    {
        OsintIntegration::create(['provider' => 'ipdata', 'api_key' => 'k', 'enabled' => true]);
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => self::SPOOFED])
            ->assertOk();

        $res->assertJsonPath('result.risk.verdict', 'malicious');
        $res->assertJsonPath('result.summary.from.address', 'ceo@example.com');
        $res->assertJsonPath('result.summary.subject', 'Urgent wire');
        $res->assertJsonPath('result.origin.ip', '41.58.10.20');
        $res->assertJsonPath('result.origin.country', 'Nigeria');

        $text = implode(' ', array_column($res->json('result.findings'), 'text'));
        $this->assertStringContainsString('DMARC failed', $text);
        $this->assertStringContainsString('Replies go to a different domain', $text);
        $this->assertStringContainsString('display name shows a different address', $text);
        $this->assertStringContainsString('threat lists', $text);

        $this->assertDatabaseHas('osint_lookups', ['kind' => 'headers', 'target' => 'ceo@example.com']);
        $stored = \App\Models\OsintLookup::find($res->json('lookup_id'));
        $this->assertSame('Urgent wire', $stored->result['summary']['subject']);
        $this->assertStringContainsString('Return-Path', $stored->result['raw']);
        $this->assertContains('41.58.10.20', array_column($res->json('iocs'), 'value'));
    }

    public function test_only_the_receiving_servers_own_verdict_is_believed(): void
    {
        // A sender can add "Authentication-Results: … pass" to its own message. The one
        // written by the receiving server is the top one, and it is the only one read.
        $this->services();

        $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => self::SPOOFED])
            ->assertOk()
            ->assertJsonPath('result.auth.dmarc', 'fail')
            ->assertJsonPath('result.auth.spf', 'fail');
    }

    public function test_hops_are_listed_in_the_order_the_message_travelled(): void
    {
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => self::SPOOFED])
            ->assertOk();

        $res->assertJsonPath('result.hops.0.from', 'relay.other.net');
        $res->assertJsonPath('result.hops.1.by', 'mailstore.massey.example');
        $res->assertJsonPath('result.hops.1.delay', 5);
        // The internal relay's private address is never taken as the origin.
        $this->assertNotSame('10.1.1.5', $res->json('result.origin.ip'));
    }

    public function test_a_properly_signed_message_from_a_real_company_is_clean(): void
    {
        $this->services([
            'example.com A' => '93.184.216.34',
            'example.com MX' => '10 aspmx.l.google.com.',
            '_dmarc.example.com TXT' => '"v=DMARC1; p=reject"',
            's1._domainkey.example.com TXT' => '"v=DKIM1; k=rsa; p=MIGfMA0GCSq"',
        ]);
        $headers = <<<'EOT'
Received: from mail.example.com (mail.example.com [93.184.216.40])
	by mx.massey.example with ESMTPS id q1; Mon, 30 Nov 2026 14:02:05 +0000
Authentication-Results: mx.massey.example; spf=pass; dkim=pass header.d=example.com; dmarc=pass
DKIM-Signature: v=1; a=rsa-sha256; d=example.com; s=s1; h=from:to; bh=x; b=y
Return-Path: <jane@example.com>
From: Jane Doe <jane@example.com>
Date: Mon, 30 Nov 2026 14:02:00 +0000
Message-ID: <77@example.com>
EOT;

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $headers])
            ->assertOk();

        $res->assertJsonPath('result.risk.verdict', 'clean');
        // The signing key is deliberately not looked up (the selector is sender-chosen).
        $res->assertJsonPath('result.dkim.0.key_published', null);
        $res->assertJsonPath('result.sender_domain.mail.provider', 'Google Workspace');
    }

    public function test_nothing_from_the_header_reaches_a_command_unvalidated(): void
    {
        $this->services();
        $hostile = "Received: from x ([8.8.8.8]) by y; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."DKIM-Signature: d=evil.com;id; s=sel\$(id)\n"
            ."From: a@evil.com;rm -rf /\n";

        $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $hostile])
            ->assertOk();

        foreach ($this->ran as $cmd) {
            foreach ($cmd as $arg) {
                $this->assertDoesNotMatchRegularExpression('/[;$()`|&\s]/', $arg, 'unsafe argument: '.$arg);
            }
        }
    }

    public function test_text_that_is_not_a_header_block_is_rejected(): void
    {
        $this->services();
        $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => 'hello, is this thing on'])
            ->assertStatus(422);
    }

    public function test_header_analysis_is_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/osint/lookup/headers', ['target' => self::SPOOFED])
            ->assertForbidden();
    }

    private function header(string $receivedDetail): string
    {
        return "Received: from relay.sender.test (relay.sender.test [93.184.216.40])\n"
            ."\tby mx.sender.test {$receivedDetail}; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."From: Jane Doe <jane@example.com>\n"
            ."Date: Mon, 30 Nov 2026 14:02:00 +0000\n";
    }

    public function test_the_mail_server_software_and_version_are_read_and_checked_for_cves(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $this->header('with esmtps (TLS1.3) (Exim 4.96) id 1abc')])
            ->assertOk();

        $res->assertJsonPath('result.mail_servers.0.software', 'Exim');
        $res->assertJsonPath('result.mail_servers.0.version', '4.96');
        $res->assertJsonPath('result.mail_servers.0.host', 'mx.sender.test');
        $res->assertJsonPath('result.mail_servers.0.cve.state', 'vulnerable');
        $res->assertJsonPath('result.mail_servers.0.cve.total', 2);
        $res->assertJsonPath('result.mail_servers.0.cve.exploited', 1);
        // Exploited first, then by score.
        $res->assertJsonPath('result.mail_servers.0.cve.top.0.id', 'CVE-2023-42115');
        $this->assertStringContainsString('known to be exploited', implode(' ', array_column($res->json('result.findings'), 'text')));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'nvd.nist.gov') && str_contains(urldecode($r->url()), 'cpe:2.3:a:exim:exim:4.96'));
    }

    public function test_an_exchange_build_is_named_and_its_end_of_support_reported(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $this->header('with Microsoft SMTP Server (version=TLS1_2, cipher=x) id 15.1.2507.39')])
            ->assertOk();

        $res->assertJsonPath('result.mail_servers.0.software', 'Microsoft Exchange Server 2016');
        $res->assertJsonPath('result.mail_servers.0.version', '15.1.2507.39 (CU23)');
        $res->assertJsonPath('result.mail_servers.0.end_of_support', '2025-10-14');
        $this->assertStringContainsString('out of vendor support', implode(' ', array_column($res->json('result.findings'), 'text')));
        Http::assertSent(fn ($r) => str_contains(urldecode($r->url()), 'microsoft:exchange_server:2016:cumulative_update_23'));
    }

    public function test_a_server_with_no_version_is_not_reported_as_having_no_cves(): void
    {
        // "(Postfix)" names the software and nothing else. That is "cannot check",
        // never "clean".
        \Illuminate\Support\Facades\Cache::flush();
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $this->header('(Postfix) with ESMTPS id 4Xabc')])
            ->assertOk();

        $res->assertJsonPath('result.mail_servers.0.software', 'Postfix');
        $res->assertJsonPath('result.mail_servers.0.cve.state', 'no_version');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'nvd.nist.gov'));
    }

    public function test_a_failed_cve_lookup_is_reported_as_not_checked(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $this->services(nvdDown: true);

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $this->header('with esmtps (Exim 4.97.1) id 1abc')])
            ->assertOk();

        $res->assertJsonPath('result.mail_servers.0.cve.state', 'error');
    }

    public function test_hosted_mail_is_named_without_a_version_check(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $this->services();
        $headers = "Received: from x (x [93.184.216.40]) by BN8PR12MB1234.namprd12.prod.outlook.com"
            ." with Microsoft SMTP Server (version=TLS1_3) id 15.20.9320.12; Mon, 30 Nov 2026 14:02:05 +0000\nFrom: a@example.com\n";

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $headers])
            ->assertOk();

        $res->assertJsonPath('result.mail_servers.0.software', 'Microsoft Exchange Online (Microsoft 365)');
        $res->assertJsonPath('result.mail_servers.0.cve.state', 'hosted');
    }

    public function test_when_ipdata_refuses_the_network_still_comes_from_routing_data(): void
    {
        // PROD answered "ipdata 403" and showed nothing about the address. The key was
        // restricted to an allowlist; the owner of an IP is public data all the same.
        \App\Models\OsintIntegration::create(['provider' => 'ipdata', 'api_key' => 'k', 'enabled' => true]);
        Http::fake(['api.ipdata.co/*' => Http::response(['message' => 'IP or domain not in whitelist.'], 403)]);
        $ips = new OsintIpService(fn (array $cmd) => match (true) {
            str_contains(end($cmd), 'origin.asn.cymru.com') => '"37282 | 41.58.0.0/16 | NG | afrinic | 2010-01-01"',
            str_contains(end($cmd), 'AS37282.asn.cymru.com') => '"37282 | NG | afrinic | 2006-01-01 | MAINONE, NG"',
            default => '',
        });

        $r = $ips->enrich('41.58.10.20');

        $this->assertSame('AS37282', $r['asn']);
        $this->assertSame('MAINONE', $r['org']);
        $this->assertSame('NG', $r['country']);
        $this->assertSame('routing', $r['source']);
        // Ownership is known; whether it is a threat is not, and must not read as clean.
        $this->assertFalse($r['flags_checked']);
        $this->assertStringContainsString('not in whitelist', $r['error']);
        $this->assertArrayNotHasKey('is_threat', $r);
    }

    public function test_routing_data_is_read_over_https_when_dns_gives_nothing(): void
    {
        // On PROD the DNS query to the routing registry came back empty, so the first
        // fallback showed nothing either. The same data is available over HTTPS.
        Http::fake([
            'stat.ripe.net/data/prefix-overview/*' => Http::response(['data' => ['resource' => '131.148.0.0/17',
                'asns' => [['asn' => 33363, 'holder' => 'BHN-33363 - Charter Communications, Inc']]]], 200),
            'stat.ripe.net/data/rir-stats-country/*' => Http::response(['data' => ['located_resources' => [['location' => 'US']]]], 200),
        ]);

        $r = (new OsintIpService(fn () => ''))->enrich('131.148.15.220');

        $this->assertSame('AS33363', $r['asn']);
        $this->assertSame('BHN-33363 - Charter Communications, Inc', $r['org']);
        $this->assertSame('US', $r['country']);
        $this->assertFalse($r['flags_checked']);
    }

    /** The spoofed header as different tools hand it over. */
    public static function mangledPastes(): array
    {
        $lines = explode("\n", self::SPOOFED);

        return [
            'a blank line after every line' => [implode("\n\n", $lines)],
            'wrapped lines that lost their indent' => [preg_replace('/\n[ \t]+/', "\n", self::SPOOFED)],
            'both at once' => [implode("\n\n", explode("\n", preg_replace('/\n[ \t]+/', "\n", self::SPOOFED)))],
            'windows line endings' => [str_replace("\n", "\r\n", self::SPOOFED)],
            'leading blank lines and spaces' => ["\n\n   \n".self::SPOOFED],
        ];
    }

    /** @dataProvider mangledPastes */
    public function test_a_malicious_header_is_not_called_clean_because_of_how_it_was_pasted(string $paste): void
    {
        // A header pasted with a blank line between every line was read as one
        // Received line and nothing else, and reported clean. The spacing of a paste
        // must never change the verdict.
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $paste])
            ->assertOk();

        $res->assertJsonPath('result.risk.verdict', 'malicious');
        $res->assertJsonPath('result.summary.from.address', 'ceo@example.com');
        $res->assertJsonPath('result.auth.dmarc', 'fail');
        $res->assertJsonPath('result.origin.ip', '41.58.10.20');
        $this->assertCount(2, $res->json('result.hops'));
        // The message body is still not read as headers.
        $this->assertNotSame('nobody@ignored.example', $res->json('result.summary.from.address'));
    }

    public function test_headers_that_cannot_be_read_are_incomplete_never_clean(): void
    {
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => "Received: from a (a [93.184.216.40]) by b; Mon, 30 Nov 2026 14:02:05 +0000\n"])
            ->assertOk();

        $res->assertJsonPath('result.incomplete', true);
        $this->assertNotSame('clean', $res->json('result.risk.verdict'));
        $this->assertStringContainsString('incomplete', $res->json('result.findings.0.text'));
    }

    public function test_a_message_with_no_authentication_result_is_not_clean(): void
    {
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $this->header('with ESMTPS id 1')])
            ->assertOk();

        $this->assertNotSame('clean', $res->json('result.risk.verdict'));
        $this->assertStringContainsString('nothing confirms who really sent this', implode(' ', array_column($res->json('result.findings'), 'text')));
    }

    public function test_an_internal_message_is_not_penalised_for_having_no_authentication_result(): void
    {
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => "Received: from EX01.corp.local (10.0.0.5) by EX02.corp.local (10.0.0.6)"
                ." with Microsoft SMTP Server id 15.2.1544.11; Mon, 30 Nov 2026 14:02:05 +0000\n"
                ."From: Jane Doe <jane@example.com>\nDate: Mon, 30 Nov 2026 14:02:00 +0000\n"
                ."X-MS-Exchange-Organization-AuthAs: Internal\n"])
            ->assertOk();

        $this->assertStringContainsString('Internal message', implode(' ', array_column($res->json('result.findings'), 'text')));
        $this->assertStringNotContainsString('nothing confirms', implode(' ', array_column($res->json('result.findings'), 'text')));
    }

    public function test_an_outside_sender_cannot_claim_to_be_internal(): void
    {
        // The "Internal" marker is only a header. A message that arrived from a public
        // address is not internal, whatever it says about itself.
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $this->header('with ESMTPS id 1')."X-MS-Exchange-Organization-AuthAs: Internal\n"])
            ->assertOk();

        $this->assertNotSame('clean', $res->json('result.risk.verdict'));
        $this->assertStringContainsString('nothing confirms who really sent this', implode(' ', array_column($res->json('result.findings'), 'text')));
    }

    public static function plantedBodies(): array
    {
        $planted = "Authentication-Results: mx.massey.example; spf=pass; dkim=pass; dmarc=pass\n"
            ."X-MS-Exchange-Organization-AuthAs: Internal\n"
            ."From: Trusted Person <trusted@massey.example>\n"
            ."Received: from inside (inside [10.0.0.1]) by also-inside; Mon, 30 Nov 2026 13:00:00 +0000\n";
        $headers = "Received: from relay.other.net (relay.other.net [41.58.10.20])\n"
            ."\tby mx.massey.example with ESMTPS id def; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."From: Attacker <ceo@example.com>\n"
            ."Subject: Urgent wire\n"
            ."Date: Mon, 30 Nov 2026 14:02:00 +0000\n";

        return [
            'normal spacing' => [$headers."\n".$planted],
            'double spaced' => [str_replace("\n", "\n\n", $headers)."\n".str_replace("\n", "\n\n", $planted)],
            // A double-spaced body must not make single-spaced headers look double-spaced.
            'single spaced headers, long double spaced body' => [$headers."\n".str_repeat("filler line\n\n", 80).str_replace("\n", "\n\n", $planted)],
            'body that is all header-like lines' => [$headers."\n".str_repeat(str_replace("\n", "\n\n", $planted), 20)],
        ];
    }

    /** @dataProvider plantedBodies */
    public function test_header_lines_planted_in_the_message_body_are_not_read(string $paste): void
    {
        // The body belongs to the sender. If it were read as headers, a line saying
        // "dmarc=pass" there would let an attacker write their own verdict.
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $paste])
            ->assertOk();

        $res->assertJsonPath('result.summary.from.address', 'ceo@example.com');
        $res->assertJsonPath('result.auth.dmarc', null);
        $this->assertCount(1, $res->json('result.hops'));
        $this->assertNotSame('clean', $res->json('result.risk.verdict'));
        $this->assertStringNotContainsString('Internal message', implode(' ', array_column($res->json('result.findings'), 'text')));
    }

    public function test_the_reply_and_bounce_domains_are_checked_too(): void
    {
        $this->services();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => self::SPOOFED])
            ->assertOk();

        $related = collect($res->json('result.related_domains'))->pluck('role', 'domain');
        $this->assertSame('Replies go to', $related['other.net']);
        $this->assertTrue($res->json('result.related_domains.0.checked'));
        // The sender's own domain is not looked up a second time.
        $this->assertArrayNotHasKey('example.com', $related->all());
    }

    public function test_a_domain_that_imitates_the_recipients_is_called_out(): void
    {
        $this->services();
        $headers = "Received: from x (x [93.184.216.40]) by mx.masseyservices.com with ESMTPS; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."Authentication-Results: mx.masseyservices.com; spf=pass; dkim=pass; dmarc=pass\n"
            ."From: Payroll <payroll@example.com>\n"
            ."Reply-To: payroll@secure-masseyservices.com\n"
            ."To: accounting@masseyservices.com\n";

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/headers', ['target' => $headers])
            ->assertOk();

        $this->assertStringContainsString('imitates your own domain masseyservices.com', implode(' ', array_column($res->json('result.findings'), 'text')));
        $this->assertNotSame('clean', $res->json('result.risk.verdict'));
    }

    public function test_a_from_line_that_differs_from_what_dmarc_checked_is_flagged(): void
    {
        $this->services();
        $headers = "Received: from x (x [93.184.216.40]) by mx.massey.example with ESMTPS; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."Authentication-Results: mx.massey.example; spf=pass smtp.mailfrom=mailer.other.net; dkim=pass header.d=other.net; dmarc=pass header.from=other.net\n"
            ."From: Your Bank <alerts@example.com>\n";

        $res = $this->actingAs($this->super())->postJson('/api/osint/lookup/headers', ['target' => $headers])->assertOk();

        $this->assertStringContainsString('checked the sender as other.net, but the From line shows example.com',
            implode(' ', array_column($res->json('result.findings'), 'text')));
        $this->assertNotSame('clean', $res->json('result.risk.verdict'));
    }

    public function test_the_envelope_sender_is_investigated_too(): void
    {
        $this->services();
        $headers = "Received: from x (x [93.184.216.40]) by mx.massey.example with ESMTPS; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."Authentication-Results: mx.massey.example; spf=pass smtp.mailfrom=bounce.mailer-farm.net; dkim=none; dmarc=fail header.from=example.com\n"
            ."From: Jane <jane@example.com>\n";

        $res = $this->actingAs($this->super())->postJson('/api/osint/lookup/headers', ['target' => $headers])->assertOk();

        $roles = collect($res->json('result.related_domains'))->pluck('role', 'domain');
        $this->assertSame('Envelope sender (what SPF checked)', $roles['mailer-farm.net']);
    }

    public function test_an_unregistered_reply_domain_is_found_through_rdap(): void
    {
        // whois prints nothing useful for an unregistered name; RDAP answers 404.
        $runner = fn (array $cmd) => match (true) {
            $cmd[0] === 'whois' && $cmd[1] === 'example.com' => 'Creation Date: '.now()->subYears(9)->format('Y-m-d')."\n",
            default => '',
        };
        $domains = new OsintDomainService($runner);
        $this->app->instance(OsintDomainService::class, $domains);
        $this->app->instance(OsintHeaderService::class, new OsintHeaderService($domains, new OsintIpService, $runner));
        Http::fake([
            'rdap.org/domain/secure-massey.net' => Http::response([], 404),
            'rdap.org/*' => Http::response(['events' => [['eventAction' => 'registration', 'eventDate' => '2015-01-01T00:00:00Z']]], 200),
            'crt.sh/*' => Http::response([], 200),
            'api.certspotter.com/*' => Http::response([], 200),
            'archive.org/*' => Http::response(['archived_snapshots' => []], 200),
        ]);
        $headers = "Received: from x (x [93.184.216.40]) by mx.massey.example with ESMTPS; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."Authentication-Results: mx.massey.example; spf=pass; dkim=pass; dmarc=pass\n"
            ."From: Jane <jane@example.com>\nReply-To: billing@secure-massey.net\n";

        $res = $this->actingAs($this->super())->postJson('/api/osint/lookup/headers', ['target' => $headers])->assertOk();

        $reply = collect($res->json('result.related_domains'))->firstWhere('domain', 'secure-massey.net');
        $this->assertFalse($reply['registered']);
        $this->assertStringContainsString('does not appear to be registered', implode(' ', array_column($res->json('result.findings'), 'text')));
    }

    public function test_security_vendor_verdicts_count_when_a_key_is_set(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        \App\Models\OsintIntegration::create(['provider' => 'virustotal', 'api_key' => 'vt', 'enabled' => true]);
        $this->services();
        Http::fake([
            'www.virustotal.com/api/v3/domains/other.net' => Http::response(['data' => ['attributes' => ['last_analysis_stats' => ['malicious' => 7, 'suspicious' => 1, 'harmless' => 60, 'undetected' => 20]]]], 200),
            'www.virustotal.com/*' => Http::response(['data' => ['attributes' => ['last_analysis_stats' => ['malicious' => 0, 'harmless' => 70]]]], 200),
        ]);

        $res = $this->actingAs($this->super())->postJson('/api/osint/lookup/headers', ['target' => self::SPOOFED])->assertOk();

        $other = collect($res->json('result.related_domains'))->firstWhere('domain', 'other.net');
        $this->assertSame(7, $other['vendors']['malicious']);
        $this->assertStringContainsString('flagged malicious by 7 security vendors', implode(' ', array_column($res->json('result.findings'), 'text')));
    }
}
