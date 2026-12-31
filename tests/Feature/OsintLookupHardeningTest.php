<?php

namespace Tests\Feature;

use App\Services\Osint\OsintDomainService;
use App\Services\Osint\OsintHeaderService;
use App\Services\Osint\OsintIpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Lookups read text that the party being investigated can shape or slow down.
 * None of it may turn a young domain old, or an unanswered question into "clean".
 */
class OsintLookupHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function fakeHttp(array $extra = []): void
    {
        Http::fake($extra + [
            'rdap.org/*' => Http::response('', 500),
            '*' => Http::response([], 200),
        ]);
    }

    private function domains(string $whois, array $dig = []): OsintDomainService
    {
        return new OsintDomainService(function (array $cmd) use ($whois, $dig) {
            if ($cmd[0] === 'whois') {
                return $whois;
            }

            return $dig[$cmd[4] ?? ''] ?? '';
        });
    }

    public function test_an_alias_target_is_not_taken_for_the_address(): void
    {
        $this->fakeHttp();
        $whois = 'Creation Date: '.now()->subYears(4)->format('Y-m-d')."\n";

        $r = $this->domains($whois, ['A' => "edge.sc900-cdn.example.\n10.24.5.7\n10.24.5.8\n"])
            ->enrich('sc900-shop.com', deep: false, reputation: false);

        $this->assertSame(['10.24.5.7', '10.24.5.8'], $r['dns']['a']);
        $this->assertSame('10.24.5.7', $r['hosting_ip']);
    }

    public function test_a_date_typed_by_the_registrant_is_not_the_creation_date(): void
    {
        $this->fakeHttp();
        $real = now()->subDays(3)->format('d-M-Y');
        $whois = "    Domain name:\n        sc900-pay.co.uk\n\n"
            ."    Registrant:\n        Creation Date: 1999-01-01\n\n"
            ."    Registrant's address:\n        Created: 1998-05-05\n        SC900 Lane\n\n"
            ."    Relevant dates:\n        Registered on: {$real}\n";

        $r = $this->domains($whois)->enrich('sc900-pay.co.uk', deep: false, reputation: false);

        $this->assertSame(3, $r['whois']['created_days']);
        $this->assertNotSame('clean', $r['risk']['verdict']);
    }

    public function test_a_registrant_line_alone_gives_no_creation_date(): void
    {
        $this->fakeHttp();
        $whois = "    Registrant:\n        Creation Date: 1999-01-01\n\n    Name servers:\n        ns1.sc900-dns.example\n";

        $r = $this->domains($whois)->enrich('sc900-pay.co.uk', deep: false, reputation: false);

        $this->assertNull($r['whois']['created']);
        $this->assertNull($r['whois']['created_days']);
    }

    public function test_the_newest_of_two_whois_dates_is_used(): void
    {
        $this->fakeHttp();
        $whois = "Creation Date: 1999-01-01\nCreated: ".now()->subDays(5)->format('Y-m-d')."\n";

        $r = $this->domains($whois)->enrich('sc900-pay.com', deep: false, reputation: false);

        $this->assertSame(5, $r['whois']['created_days']);
    }

    public function test_the_registry_date_wins_over_whois_text(): void
    {
        $this->fakeHttp(['rdap.org/*' => Http::response(['events' => [
            ['eventAction' => 'registration', 'eventDate' => now()->subDays(3)->toIso8601String()],
        ]], 200)]);

        $r = $this->domains("Creation Date: 1999-01-01\n")->enrich('sc900-pay.com', deep: false, reputation: false);

        $this->assertSame(3, $r['whois']['created_days']);
        $this->assertNotSame('clean', $r['risk']['verdict']);
    }

    public function test_text_that_is_not_a_date_does_not_stop_the_registry_being_asked(): void
    {
        $this->fakeHttp(['rdap.org/*' => Http::response(['events' => [
            ['eventAction' => 'registration', 'eventDate' => now()->subDays(2)->toIso8601String()],
        ]], 200)]);

        $r = $this->domains("Created: by me\n")->enrich('sc900-pay.com', deep: false, reputation: false);

        $this->assertSame(2, $r['whois']['created_days']);
    }

    private const HEADERS = "Received: from out.sc900-mail.com (out.sc900-mail.com [198.51.100.20])\n"
        ."\tby mx.sc900-corp.com with ESMTPS id abc; Mon, 30 Nov 2026 14:02:05 +0000\n"
        ."Authentication-Results: mx.sc900-corp.com; spf=pass smtp.mailfrom=bounce.sc900-env.com; dkim=pass header.d=sc900-sign.com; dmarc=pass header.from=sc900-mail.com\n"
        ."Return-Path: <b@sc900-bounce.com>\n"
        ."From: Accounts <accounts@sc900-mail.com>\n"
        ."Reply-To: accounts@sc900-reply.com\n"
        ."To: someone@sc900-corp.com\n"
        ."Subject: Statement\n"
        ."Date: Mon, 30 Nov 2026 14:02:00 +0000\n";

    /** @param int $whoisSeconds how long every whois call appears to take */
    private function analyze(int $whoisSeconds, array &$whoisFor): array
    {
        $this->fakeHttp();
        $runner = function (array $cmd) use ($whoisSeconds, &$whoisFor) {
            if ($cmd[0] !== 'whois') {
                return '';
            }
            $whoisFor[] = $cmd[1];
            $this->travel($whoisSeconds)->seconds();

            return 'Creation Date: '.now()->subYears(9)->format('Y-m-d')."\nName Server: ns1.sc900-dns.example\n";
        };
        $domains = new OsintDomainService($runner);

        return (new OsintHeaderService($domains, new OsintIpService($runner), $runner))->analyze(self::HEADERS, deep: false);
    }

    public function test_fast_lookups_are_all_done(): void
    {
        $whoisFor = [];
        $r = $this->analyze(0, $whoisFor);

        $this->assertSame([], $r['not_checked']);
        $this->assertNotNull($r['sender_domain']);
        $this->assertNotContains(false, array_column($r['related_domains'], 'checked'));
        $this->assertGreaterThanOrEqual(3, count($whoisFor));
    }

    public function test_slow_lookups_stop_at_the_deadline_and_are_not_called_clean(): void
    {
        $whoisFor = [];
        $fast = $this->analyze(0, $whoisFor);
        $all = count($whoisFor);

        $whoisFor = [];
        $r = $this->analyze(20, $whoisFor);

        // 45 s budget at 20 s a lookup: the third one overruns and nothing starts after it.
        $this->assertLessThanOrEqual(3, count($whoisFor));
        $this->assertLessThan($all, count($whoisFor));
        $this->assertNotSame([], $r['not_checked']);
        $unchecked = array_filter($r['related_domains'], fn (array $d) => ! $d['checked']);
        $this->assertNotSame([], $unchecked);
        foreach ($unchecked as $d) {
            $this->assertArrayNotHasKey('risk', $d, 'a domain that was not looked up carries no verdict');
        }
        $this->assertNotSame('clean', $r['risk']['verdict']);
        $this->assertGreaterThan($fast['risk']['score'], $r['risk']['score']);
        $this->assertStringContainsString('ran out of time', implode(' ', array_column($r['findings'], 'text')));
    }

    public function test_a_sender_domain_cut_short_is_not_checked(): void
    {
        $whoisFor = [];
        $r = $this->analyze(50, $whoisFor);

        $this->assertSame(['sc900-mail.com'], $whoisFor);
        $this->assertNull($r['sender_domain']);
        $this->assertStringContainsString("the sender's domain sc900-mail.com", implode(' ', $r['not_checked']));
        $this->assertNotSame('clean', $r['risk']['verdict']);
    }
}
