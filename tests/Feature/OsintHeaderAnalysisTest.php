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
            'rdap.org/*' => Http::response('', 500),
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
        Http::fake(['rdap.org/*' => Http::response('', 500), 'api.ipdata.co/*' => Http::response(['message' => 'IP or domain not in whitelist.'], 403)]);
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
            'rdap.org/*' => Http::response('', 500),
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
            'rdap.org/*' => Http::response('', 500),
            'www.virustotal.com/api/v3/domains/other.net' => Http::response(['data' => ['attributes' => ['last_analysis_stats' => ['malicious' => 7, 'suspicious' => 1, 'harmless' => 60, 'undetected' => 20]]]], 200),
            'www.virustotal.com/*' => Http::response(['data' => ['attributes' => ['last_analysis_stats' => ['malicious' => 0, 'harmless' => 70]]]], 200),
        ]);

        $res = $this->actingAs($this->super())->postJson('/api/osint/lookup/headers', ['target' => self::SPOOFED])->assertOk();

        $other = collect($res->json('result.related_domains'))->firstWhere('domain', 'other.net');
        $this->assertSame(7, $other['vendors']['malicious']);
        $this->assertStringContainsString('flagged malicious by 7 security vendors', implode(' ', array_column($res->json('result.findings'), 'text')));
    }

    /** @return array{verdict: string, text: string} */
    private function check(string $headers): array
    {
        $res = $this->actingAs($this->super())->postJson('/api/osint/lookup/headers', ['target' => $headers])->assertOk();

        return ['verdict' => $res->json('result.risk.verdict'), 'text' => implode(' ', array_column($res->json('result.findings'), 'text')),
            'auth' => $res->json('result.auth')];
    }

    private const RECEIVED = "Received: from mail.example.com (mail.example.com [93.184.216.40]) by mx.massey.example with ESMTPS; Mon, 30 Nov 2026 14:02:05 +0000\n";

    public function test_one_passing_signature_is_a_pass_even_when_another_failed(): void
    {
        $this->services();
        $r = $this->check(self::RECEIVED
            ."Authentication-Results: mx.massey.example; spf=pass smtp.mailfrom=example.com; dkim=fail header.d=list.other.net; dkim=pass header.d=example.com; dmarc=pass header.from=example.com\n"
            ."From: Jane Doe <jane@example.com>\n");

        $this->assertSame('pass', $r['auth']['dkim']);
        $this->assertSame(['example.com'], $r['auth']['dkim_passed']);
        $this->assertStringNotContainsString('DKIM failed', $r['text']);
        $this->assertSame('clean', $r['verdict']);
    }

    public function test_a_forwarded_message_is_not_marked_down_for_spf_when_dmarc_passed(): void
    {
        $this->services();
        $r = $this->check(self::RECEIVED
            ."Authentication-Results: mx.massey.example; spf=softfail smtp.mailfrom=example.com; dkim=pass header.d=example.com; dmarc=pass header.from=example.com\n"
            ."From: Jane Doe <jane@example.com>\n");

        $this->assertStringContainsString('normal for a forwarded message', $r['text']);
        $this->assertSame('clean', $r['verdict']);
    }

    public function test_spf_failing_still_counts_when_dmarc_did_not_pass(): void
    {
        $this->services();
        $r = $this->check(self::RECEIVED
            ."Authentication-Results: mx.massey.example; spf=fail smtp.mailfrom=example.com; dkim=none; dmarc=none header.from=example.com\n"
            ."From: Jane Doe <jane@example.com>\n");

        $this->assertStringContainsString('the sending server is not one the domain authorises', $r['text']);
        $this->assertNotSame('clean', $r['verdict']);
    }

    /** SPF and DKIM pass for the attacker's own domain; the From line names someone else. */
    public function test_checks_passing_for_another_domain_do_not_confirm_the_from_line(): void
    {
        $this->services();
        $r = $this->check(self::RECEIVED
            ."Authentication-Results: mx.massey.example; spf=pass smtp.mailfrom=sender.other.net; dkim=pass header.d=other.net; dmarc=none header.from=example.com\n"
            ."From: The Boss <boss@example.com>\n");

        $this->assertStringContainsString('Nothing ties this message to example.com', $r['text']);
        $this->assertNotSame('clean', $r['verdict']);
    }

    public function test_spf_passing_for_the_from_domain_confirms_it_without_dmarc(): void
    {
        $this->services();
        $r = $this->check(self::RECEIVED
            ."Authentication-Results: mx.massey.example; spf=pass smtp.mailfrom=bounce.example.com; dkim=none; dmarc=none header.from=example.com\n"
            ."From: Jane Doe <jane@example.com>\n");

        $this->assertStringNotContainsString('Nothing ties this message', $r['text']);
        $this->assertSame('clean', $r['verdict']);
    }

    public function test_microsofts_own_failed_verdict_is_read(): void
    {
        $this->services();
        $r = $this->check(self::RECEIVED
            ."Authentication-Results: spf=pass (sender IP is 93.184.216.40) smtp.mailfrom=other.net; dkim=none (message not signed) header.d=none; dmarc=none action=none header.from=example.com; compauth=fail reason=001\n"
            ."From: The Boss <boss@example.com>\n");

        $this->assertStringContainsString('composite authentication failed', $r['text']);
        $this->assertNotSame('clean', $r['verdict']);
    }

    public function test_old_relays_alone_do_not_make_a_signed_message_suspicious(): void
    {
        $this->services();
        $hop = fn (int $n) => "Received: from r{$n}.example.com (r{$n}.example.com [93.184.216.4{$n}]) by r{$n}b.example.com with esmtps (Exim 4.94) id x{$n}; Mon, 30 Nov 2026 14:02:0{$n} +0000\n";
        $r = $this->check($hop(3).$hop(2).$hop(1)
            ."Authentication-Results: mx.massey.example; spf=pass smtp.mailfrom=example.com; dkim=pass header.d=example.com; dmarc=pass header.from=example.com\n"
            ."From: Jane Doe <jane@example.com>\n");

        $this->assertStringContainsString('Exim 4.94', $r['text']);
        $this->assertSame('clean', $r['verdict']);
    }

    public function test_an_unrelated_company_with_a_similar_short_name_is_not_called_an_imitation(): void
    {
        $this->services();
        $r = $this->check("Received: from x (x [93.184.216.40]) by mx.delta.com with ESMTPS; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."Authentication-Results: mx.delta.com; spf=pass smtp.mailfrom=dell.com; dkim=pass header.d=dell.com; dmarc=pass header.from=dell.com\n"
            ."From: Orders <orders@dell.com>\nTo: buyer@delta.com\n");
        $this->assertStringNotContainsString('imitates your own domain', $r['text']);

        // One changed letter still is one.
        $r = $this->check("Received: from x (x [93.184.216.40]) by mx.delta.com with ESMTPS; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."Authentication-Results: mx.delta.com; spf=pass smtp.mailfrom=de1ta.com; dkim=pass header.d=de1ta.com; dmarc=pass header.from=de1ta.com\n"
            ."From: Orders <orders@de1ta.com>\nTo: buyer@delta.com\n");
        $this->assertStringContainsString('imitates your own domain delta.com', $r['text']);
    }

    public function test_a_result_written_inside_a_comment_or_a_value_is_not_read(): void
    {
        $this->services();
        $r = $this->check(self::RECEIVED
            ."Authentication-Results: mx.massey.example; spf=fail (dmarc=pass spf=pass) smtp.mailfrom=\"dkim=pass\"@other.net; dkim=fail (dkim=pass header.d=example.com) header.d=other.net; dmarc=fail header.from=example.com\n"
            ."From: The Boss <boss@example.com>\n");

        $this->assertSame('fail', $r['auth']['spf']);
        $this->assertSame('fail', $r['auth']['dkim']);
        $this->assertSame('fail', $r['auth']['dmarc']);
        $this->assertSame([], $r['auth']['dkim_passed']);
        $this->assertNotSame('clean', $r['verdict']);

        // A quoted sender address carrying its own ";" clause, and an unclosed comment.
        $r = $this->check(self::RECEIVED
            ."Authentication-Results: mx.massey.example; spf=pass smtp.mailfrom=\"x; dmarc=pass; dkim=pass header.d=example.com\"@other.net; dkim=none; dmarc=fail header.from=example.com\n"
            ."From: The Boss <boss@example.com>\n");
        $this->assertSame('fail', $r['auth']['dmarc']);
        $this->assertSame([], $r['auth']['dkim_passed']);

        $r = $this->check(self::RECEIVED
            ."Authentication-Results: mx.massey.example; spf=pass (unclosed; dmarc=pass header.from=example.com\n"
            ."From: The Boss <boss@example.com>\n");
        $this->assertNull($r['auth']['dmarc']);
        $this->assertNotSame('clean', $r['verdict']);
    }

    public function test_look_alike_letters_are_read_as_the_letters_they_imitate(): void
    {
        $this->services();
        $r = $this->check("Received: from x (x [93.184.216.40]) by mx.massey.com with ESMTPS; Mon, 30 Nov 2026 14:02:05 +0000\n"
            ."Authentication-Results: mx.massey.com; spf=pass smtp.mailfrom=rnassey.com; dkim=pass header.d=rnassey.com; dmarc=pass header.from=rnassey.com\n"
            ."From: Payroll <payroll@rnassey.com>\nTo: accounting@massey.com\n");

        $this->assertStringContainsString('imitates your own domain massey.com', $r['text']);
    }

    private const M365_INTERNAL = "Received: from SJ0PR20MB5304.namprd20.prod.outlook.com (::1) by\n CC6PR20MB440062.namprd20.prod.outlook.com with HTTPS; Mon, 14 Dec 2026\n 23:57:47 +0000\n"
        ."Received: from DS6PR20MB994880.namprd20.prod.outlook.com (2603:10b6:8:464::9)\n by SJ0PR20MB5304.namprd20.prod.outlook.com (2603:10b6:a03:485::18) with\n Microsoft SMTP Server (version=TLS1_2,\n cipher=TLS_ECDHE_RSA_WITH_AES_256_GCM_SHA384) id 15.21.709.15; Mon, 14 Dec\n 2026 23:57:42 +0000\n"
        ."Received: from DS6PR20MB994880.namprd20.prod.outlook.com\n ([fe80::a422:ae62:992a:4a3e]) by DS6PR20MB994880.namprd20.prod.outlook.com\n ([fe80::a422:ae62:992a:4a3e%5]) with mapi id 15.21.0709.005; Mon, 14 Dec 2026\n 23:57:41 +0000\n"
        ."From: Pat Example <pat@massey.example>\nTo: Sam Example <sam@massey.example>\nSubject: Fw: notice\n"
        ."Message-ID: <DS6PR20MB994880DD@DS6PR20MB994880.namprd20.prod.outlook.com>\n";

    private const M365_AUTH = "authentication-results: mx.microsoft.com 1; dkim=none (message not signed)\n header.d=none;dmarc=none action=none header.from=massey.example;\n";

    public function test_mail_between_two_mailboxes_of_one_microsoft_365_organisation_is_not_suspicious(): void
    {
        // A real Massey header, 2026-12-14: unsigned, dkim=none, dmarc=none, and every
        // hop an Exchange mailbox server. It read "suspicious: nothing ties this message".
        $r = $this->check(self::M365_INTERNAL."X-MS-Exchange-Organization-AuthAs: Internal\n".self::M365_AUTH);

        $this->assertStringContainsString('Internal message', $r['text']);
        $this->assertStringNotContainsString('Nothing ties this message', $r['text']);
        $this->assertStringNotContainsString('nothing confirms who really sent', $r['text']);
    }

    public function test_the_internal_marker_is_not_believed_when_the_path_left_exchange(): void
    {
        // Same headers, but taken in at the edge from an outside server.
        $edge = "Received: from mail.attacker.example (203.0.113.9) by\n BN1PEPF0000.mail.protection.outlook.com (10.167.243.1) with Microsoft SMTP Server id 15.20.1; Mon, 14 Dec 2026 23:57:40 +0000\n";
        $r = $this->check(self::M365_INTERNAL.$edge."X-MS-Exchange-Organization-AuthAs: Internal\n".self::M365_AUTH);
        $this->assertStringNotContainsString('Internal message', $r['text']);
        $this->assertStringContainsString('Nothing ties this message', $r['text']);

        // And without the marker at all.
        $r = $this->check(self::M365_INTERNAL.self::M365_AUTH);
        $this->assertStringNotContainsString('Internal message', $r['text']);
    }

    private const EDGE_RESULT = "Authentication-Results: mx.microsoft.com 1; spf=pass (sender IP is\n 205.220.178.108) smtp.mailfrom=carrier.example; dkim=pass (signature was verified)\n header.d=carrier.example;dmarc=pass action=none header.from=carrier.example;compauth=pass\n reason=100\n";

    private const EDGE_HOP = "Received: from mx0b.relay.example (205.220.178.108) by\n BY1PEPF000264B4.mail.protection.outlook.com (10.167.242.121) with Microsoft\n SMTP Server id 15.21.731.6; Mon, 14 Dec 2026 17:26:01 +0000\n";

    private const EDGE_TAIL = "From: Pat Example <pat@carrier.example>\nTo: Sam Example <sam@massey.example>\nSubject: RE: check\nMessage-ID: <1@carrier.example>\n";

    public function test_a_result_written_by_the_receiving_server_is_recognised(): void
    {
        // Real Microsoft 365 inbound layout (Massey, 2026-12-14): the result, then the
        // Received line of the edge server that took the message from that address.
        $res = $this->actingAs($this->super())->postJson('/api/osint/lookup/headers', ['target' => self::EDGE_RESULT.self::EDGE_HOP.self::EDGE_TAIL])->assertOk();

        $this->assertTrue($res->json('result.auth.recorded_at_edge'));
        $this->assertStringNotContainsString('not written by the server', implode(' ', array_column($res->json('result.findings'), 'text')));
    }

    public function test_a_result_the_sender_wrote_is_not_believed(): void
    {
        // The same passing result, but below the line of the server that received the
        // message, and from a different address: the sender put it there.
        $real = "Received: from mail.attacker.example (203.0.113.9) by mx.massey.example with ESMTPS; Mon, 14 Dec 2026 17:26:01 +0000\n";
        $r = $this->check($real.self::EDGE_RESULT.self::EDGE_TAIL);

        $this->assertStringContainsString('not written by the server', $r['text']);
        $this->assertNotSame('clean', $r['verdict']);

        // Naming their own real address does not help: the result still sits below
        // the line of the server that took the message from it.
        $own = str_replace('205.220.178.108', '203.0.113.9', self::EDGE_RESULT);
        $this->assertStringContainsString('not written by the server', $this->check($real.$own.self::EDGE_TAIL)['text']);
    }

    private function sample(string $from, string $fromDomain, string $to = 'employee@corporate.example', string $results = ''): string
    {
        return "Received: from smtp.{$fromDomain} (smtp.{$fromDomain} [192.0.2.45]) by mx.corporate.example with ESMTPS; Mon, 14 Dec 2026 14:30:00 -0500\n"
            .($results ?: "Authentication-Results: mx.corporate.example; spf=pass smtp.mailfrom={$fromDomain}; dkim=pass header.d={$fromDomain}; dmarc=pass header.from={$fromDomain}\n")
            ."From: {$from}\nTo: <{$to}>\nSubject: TEST\nMessage-ID: <1@{$fromDomain}>\n";
    }

    public function test_an_outside_sender_named_as_our_executive_is_malicious_even_when_every_check_passes(): void
    {
        $r = $this->check($this->sample('"Corporate Chief Executive Officer" <sender@external.example>', 'external.example', 'finance@corporate.example'));
        $this->assertSame('malicious', $r['verdict']);
        $this->assertStringContainsString('executive of your own organisation', $r['text']);

        // The same title from inside the organisation is not a claim to check.
        $r = $this->check($this->sample('"Corporate Chief Executive Officer" <ceo@corporate.example>', 'corporate.example'));
        $this->assertStringNotContainsString('executive', $r['text']);
    }

    public function test_a_lookalike_of_our_own_domain_is_malicious(): void
    {
        $r = $this->check($this->sample('"IT Department" <sender@corp0rate.example>', 'corp0rate.example'));
        $this->assertSame('malicious', $r['verdict']);
        $this->assertStringContainsString('imitates your own domain', $r['text']);
    }

    public function test_a_passing_result_planted_under_the_receivers_failing_one_is_called_out(): void
    {
        $results = "Authentication-Results: mx.corporate.example; spf=fail smtp.mailfrom=external.example; dkim=fail header.d=corporate.example; dmarc=fail header.from=corporate.example\n"
            ."Authentication-Results: untrusted.external.example; spf=pass smtp.mailfrom=corporate.example; dkim=pass header.d=corporate.example; dmarc=pass header.from=corporate.example\n";
        $r = $this->check($this->sample('"Corporate IT" <security@corporate.example>', 'corporate.example', 'employee@corporate.example', $results));

        $this->assertSame('malicious', $r['verdict']);
        $this->assertSame('fail', $r['auth']['dmarc']);
        $this->assertStringContainsString('from untrusted.external.example, says the message passed', $r['text']);
    }

    public function test_a_clean_sample_on_a_reserved_test_name_reads_clean(): void
    {
        $r = $this->check($this->sample('"Corporate Help Desk" <helpdesk@corporate.example>', 'corporate.example'));
        $this->assertSame('clean', $r['verdict']);
        $this->assertStringContainsString('reserved for documentation and tests', $r['text']);
    }

    private function ipdataSays(array $threat): array
    {
        \App\Models\OsintIntegration::updateOrCreate(['provider' => 'ipdata'], ['api_key' => 'k', 'enabled' => true]);
        \Illuminate\Support\Facades\Http::fake([
            'api.ipdata.co/*' => \Illuminate\Support\Facades\Http::response(['asn' => ['name' => 'Mesh Network'], 'country_name' => 'Bangladesh', 'threat' => $threat]),
            '*' => \Illuminate\Support\Facades\Http::response([], 404),
        ]);

        return $this->check("Received: from smtp.sender.example (smtp.sender.example [103.150.68.124]) by mx.corporate.example with ESMTPS; Mon, 14 Dec 2026 22:15:30 -0500\n"
            ."Authentication-Results: mx.corporate.example; spf=pass smtp.mailfrom=sender.example; dkim=pass header.d=sender.example; dmarc=pass header.from=sender.example\n"
            ."From: \"Jo\" <n@sender.example>\nTo: <employee@corporate.example>\nSubject: x\nMessage-ID: <1@sender.example>\n");
    }

    public function test_a_known_attacker_address_is_a_threat_and_a_named_blocklist_is_a_warning(): void
    {
        $r = $this->ipdataSays(['is_threat' => false, 'is_known_attacker' => true]);
        $this->assertStringContainsString('103.150.68.124 is on current threat lists (known attacker)', $r['text']);
    }

    public function test_a_named_blocklist_without_ipdatas_own_verdict_is_a_warning(): void
    {
        $r = $this->ipdataSays(['is_threat' => false, 'blocklists' => [['name' => 'Blocklist.de', 'type' => 'attacks']]]);
        $this->assertStringContainsString('103.150.68.124 is listed on Blocklist.de', $r['text']);
        $this->assertStringNotContainsString('current threat lists', $r['text']);
    }

    public function test_a_high_threat_score_outranks_a_blocklist_warning(): void
    {
        $r = $this->ipdataSays(['is_threat' => false, 'blocklists' => [['name' => 'Blocklist.de', 'type' => 'attacks']], 'scores' => ['threat_score' => 88]]);
        $this->assertStringContainsString('threat score of 88/100', $r['text']);
        $this->assertSame('malicious', $r['verdict']);
    }

    public function test_ipdatas_own_catch_all_list_is_not_a_threat(): void
    {
        // What ipdata returns for 8.8.8.8 and 1.1.1.1: its bare flag and its own list,
        // with attacker and abuser both false.
        $r = $this->ipdataSays(['is_threat' => true, 'is_known_attacker' => false, 'is_known_abuser' => false, 'blocklists' => [['name' => 'ipdata', 'type' => 'abuse']]]);
        $this->assertStringNotContainsString('threat lists', $r['text']);
        $this->assertStringNotContainsString('is listed on', $r['text']);
    }

    public function test_a_reserved_name_on_mail_from_a_real_address_does_not_switch_the_checks_off(): void
    {
        // Anyone can type a reserved name in a From line. With a real sending address on
        // the path this is not a sample, and a "pass" for a name nobody can register is forged.
        $h = str_replace('192.0.2.45', '103.150.68.124', $this->sample('"Account Services" <n@secure-services.example>', 'secure-services.example'));
        $r = $this->check($h);

        // (Whether it is then called forged depends on a live registration lookup.)
        $this->assertStringNotContainsString('reserved for documentation', $r['text']);
    }

    private function real(string $from, string $to, string $subject = 'Hello'): array
    {
        return $this->check("Received: from relay.local (relay.local [10.0.0.5]) by mx.local with ESMTPS; Mon, 14 Dec 2026 14:30:00 -0500\n"
            ."From: {$from}\nTo: <{$to}>\nSubject: {$subject}\nMessage-ID: <1@relay.local>\n");
    }

    public function test_display_name_claims_seen_in_real_reported_phishing_are_flagged(): void
    {
        // Each is a sender line from a published university phish bowl.
        $r = $this->real('"Microsoft Support" <johnsmith@gmail.com>', 'user@andrew.cmu.edu', 'IT Information');
        $this->assertStringContainsString('claims to be Microsoft, but the message comes from a free gmail.com mailbox', $r['text']);

        $r = $this->real('"Carnegie Mellon University" <jbennett22@johnrwood.com>', 'user@carnegie.example', 'Blackboard Notification');
        $this->assertStringContainsString("uses your organisation's name", $r['text']);

        $r = $this->real('"Farnam Jahanian" <president@exec.services>', 'vp@cmu.edu', 'New Request');
        $this->assertStringContainsString('claims a senior or official role', $r['text']);
        $this->assertStringContainsString('quick favour request', $r['text']);

        $r = $this->real('"Career_Opportunities" <someone@gmail.com>', 'student@uiowa.edu', 'Part-Time Administrative Assistant Opportunity');
        $this->assertStringContainsString('claims an official role, but the message comes from a free gmail.com mailbox', $r['text']);
        $this->assertStringContainsString('unsolicited job offer', $r['text']);

        $r = $this->real('"Barbara" <barbaraburellucedu@gmail.com>', 'student@uc.edu', 'Job Opportunity');
        $this->assertStringContainsString('free mailbox named to look like uc.edu', $r['text']);

        $r = $this->real('"HR" <noreply@mail.tenzro.com>', 'staff@uiowa.edu', 'Assigned Tasks Review and Progress Notes');
        $this->assertStringContainsString('claims a senior or official role', $r['text']);
    }

    public function test_ordinary_senders_raise_no_identity_claim(): void
    {
        foreach ([
            ['"Microsoft Teams" <noreply@email.teams.microsoft.com>', 'Reminder: weekly sync'],
            ['"Tracey Cramp" <tracey.cramp@lumen.com>', 'RE: Service check request'],
            ['"Jane Doe" <jane.doe@gmail.com>', 'Lunch on Friday'],
            ['"Acme Billing" <billing@acme-corp.com>', 'Invoice 1042'],
        ] as [$from, $subject]) {
            $r = $this->real($from, 'rabreu@masseyservices.com', $subject);
            $this->assertStringNotContainsString('The name shown', $r['text'], $from);
            $this->assertStringNotContainsString('common in phishing', $r['text'], $from);
        }
    }

    public function test_sender_names_counted_in_the_phishing_corpus_are_flagged(): void
    {
        // Sender lines from the Nazario phishing corpus, 2024-2025 (CC-BY-4.0).
        foreach ([
            ['"DHL Express" <notification@glommn.com>', 'DHL INVOICE NOTIFICATION', 'claims to be DHL'],
            ['"Geek<>Squad® Support-Team +1-813-776-1410" <dse_na4@docusign.net>', 'Payment Received', 'claims to be Geek Squad'],
            ['"Geek<>Squad® Support-Team +1-813-776-1410" <dse_na4@docusign.net>', 'Payment Received', 'carries a phone number'],
            ['"Roundcube Webmail" <noroudweb@gamemahjong3.club>', 'Webmail Update', 'claims to be Roundcube'],
            ['"Mail Support" <erin@livemala.com>', 'System Alert-Restoration Needed', 'poses as your mail system'],
            ['"jose" <info@newlineevent.com>', 'Review Invoice for New Order PDF', 'is your own mailbox or domain name'],
            ['"Fifth Third Bank" <help@arab-egypt.com>', 'Account Alerts From Fifth Third Bank,Take Action Now.', 'claims to be Fifth Third Bank'],
            ["\"W\u{0435}llsF\u{0430}rg\u{043E} Bank\" <drive-shares-dm-noreply@google.com>", 'Item shared with you', 'look-alike letters from another alphabet'],
            ['"=?UTF-8?Q?Prime Notification?=" <noreply@a7.waraxe5.biz.id>', 'Your Prime membership is Renewing', 'claims to be Amazon'],
            ['"Mailbox Notice" <awet2001awet@hotmail.com>', 'Password Notification monkey.org', 'from a free hotmail.com mailbox'],
        ] as [$from, $subject, $expect]) {
            $r = $this->real($from, 'jose@monkey.org', $subject);
            $this->assertStringContainsString($expect, $r['text'], $from);
            $this->assertNotSame('clean', $r['verdict'], $from);
        }
    }

    public function test_a_brand_writing_from_its_own_domain_is_not_an_identity_claim(): void
    {
        foreach ([
            '"PayPal" <service@paypal.com>', '"PayPal" <paypal@mail.paypal.de>', '"DHL Express" <noreply@dhl.com>',
            '"Chase Smith" <chase.smith@acme-corp.com>', '"Amazon Web Services" <no-reply@sns.amazonaws.com>', '"Startups Weekly" <news@startupsweekly.com>',
        ] as $from) {
            $this->assertStringNotContainsString('claims to be', $this->real($from, 'rabreu@masseyservices.com', 'Your weekly summary')['text'], $from);
        }
    }

    public function test_tricks_seen_in_the_missed_part_of_the_nazario_corpus_are_caught(): void
    {
        // Each sender line is from a real phishing message the check passed as clean.
        $r = $this->real("\"Am\u{E0102}\u{E0102}az\u{E0102}on\u{E0102} Pr\u{E0102}i\u{E0102}me\" <roy@shadibook2.example>", 'jose@monkey.org', 'Your membership');
        $this->assertStringContainsString('hides invisible characters', $r['text']);

        $r = $this->real("\"C\u{200B}h\u{200B}arles S\u{200D}chwab & Co.\" <mail@news-freak.net>", 'jose@monkey.org', 'Important Account Block Notification');
        $this->assertStringContainsString('hides invisible characters', $r['text']);

        $r = $this->real('"Wells Faŕgo" <elso-us@t-online.de>', 'jose@monkey.org', 'Important security information');
        $this->assertStringContainsString('claims to be Wells Fargo', $r['text']);

        $r = $this->real('"Nettlix" <info@nhcargo.com>', 'jose@monkey.org', 'Tu cuenta presenta problema de pago');
        $this->assertStringContainsString('claims to be Netflix', $r['text']);

        foreach (['SUPPORT CENTER', 'ITMaintenance', 'Account  Payable', 'Administradores de correo electrónico'] as $name) {
            $r = $this->real("\"{$name}\" <someone@stranger-shop.example>", 'jose@monkey.org', 'Notice');
            $this->assertMatchesRegularExpression('/The name shown, ".*", (?:poses as your mail system|claims a senior or official role)/', $r['text'], $name);
        }
    }

    public function test_emoji_and_scripts_that_join_letters_are_not_hidden_characters(): void
    {
        // A family emoji uses joiners between emoji, and Persian uses one between letters.
        $r = $this->real("\"Family \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467} Photos\" <pics@photos.example>", 'jose@monkey.org', 'Weekend');
        $this->assertStringNotContainsString('invisible characters', $r['text']);
        $r = $this->real("\"\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}\" <a@persian.example>", 'jose@monkey.org', 'Salam');
        $this->assertStringNotContainsString('invisible characters', $r['text']);
    }

    public function test_legitimate_mail_patterns_from_the_spamassassin_ham_corpus_stay_quiet(): void
    {
        // The older "address (Name)" From form is read.
        $r = $this->real('caolan@csn.ul.ie (Caolan McNamara)', 'ilug@linux.ie', 'Re: C++ and C Mailing Lists');
        $this->assertStringNotContainsString('could not find the From line', $r['text']);

        // Another word that merely starts like the recipient's short name is not a lookalike.
        $r = $this->real('"Rick Moen" <rick@linuxmafia.com>', 'ilug@linux.ie', 'Re: ispell and aspell');
        $this->assertStringNotContainsString('imitates your own domain', $r['text']);
        $r = $this->real('"FRLinux" <frlinux@frlinux.net>', 'ilug@linux.ie', 'Re: cdrecord');
        $this->assertStringNotContainsString("uses your organisation's name", $r['text']);

        // A real word one letter from a brand, and a real bounce.
        $r = $this->real('"The Motley Fool" <fool@motleyfool.com>', 'jm@example.org', 'Personal Finance: Resolutions You Can Keep');
        $this->assertStringNotContainsString('Binance', $r['text']);
        $r = $this->real('"Mail Delivery System" <mailer-daemon@tele-punt.example>', 'jm@example.org', 'Mail delivery failure');
        $this->assertStringNotContainsString('poses as your mail system', $r['text']);
    }

    public function test_brand_bills_and_couriers_from_unrelated_domains(): void
    {
        $r = $this->real('"customer relation" <secretaria@goemt.org.br>', 'jose@monkey.org', 're: Payment reminder - Unpaid Netflix bill');
        $this->assertStringContainsString('about your Netflix account or payment', $r['text']);
        $this->assertNotSame('clean', $r['verdict']);

        $r = $this->real('"Parcel Delivery Services" <grn9zr44@mgsbuildersllc.com>', 'jose@monkey.org', 'Action Required: Verify Your Delivery Information');
        $this->assertStringContainsString('poses as a delivery service', $r['text']);

        // News about a brand is not a claim to be it.
        $r = $this->real('"CNET News.com" <dispatch@cnet.example>', 'jm@example.org', 'How Microsoft plans to take over your living room');
        $this->assertStringNotContainsString('account or payment', $r['text']);
    }
}
