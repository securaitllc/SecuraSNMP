<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Osint\OsintDomainService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A job application arrived from an address at a domain nobody had heard of. The
 * lookup answered "clean, 10/100, No DMARC record" and nothing else — for a domain
 * that had a DMARC record, no website, no certificate history, a hidden owner, and
 * mail delivered to an email API instead of a mailbox. Everything that made it worth
 * a second look was missing, and the one finding it did report was wrong.
 */
class OsintMailDomainTest extends TestCase
{
    use RefreshDatabase;

    private function super(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    /** DNS + WHOIS for a mail-only domain on an email API, as the real one answered. */
    private function mailOnlyDomain(array $dns = []): void
    {
        $dns += [
            'mailonly.test MX' => '10 inbound-smtp.us-east-1.amazonaws.com.',
            'mailonly.test TXT' => '"v=spf1 include:amazonses.com ~all"',
            '_dmarc.mailonly.test TXT' => '"v=DMARC1; p=quarantine; rua=mailto:dmarc@mailonly.test"',
        ];
        $this->app->instance(OsintDomainService::class, new OsintDomainService(function (array $cmd) use ($dns) {
            return match ($cmd[0]) {
                'whois' => 'Registrar: Amazon Registrar, Inc.'."\n"
                    .'Creation Date: '.now()->subDays(207)->format('Y-m-d')."\n"
                    .'Registry Expiry Date: '.now()->addDays(158)->format('Y-m-d')."\n"
                    ."Registrant Organization: c/o whoisproxy.com\n"
                    ."Domain Status: ok https://icann.org/epp#ok\n",
                'dig' => $dns[$cmd[3].' '.$cmd[4]] ?? '',
                default => '',
            };
        }));
    }

    private function nothingOnTheWeb(): void
    {
        Http::fake([
            'rdap.org/*' => Http::response('', 500),
            'crt.sh/*' => Http::response([], 200),
            'api.certspotter.com/*' => Http::response([], 200),
            'archive.org/*' => Http::response(['archived_snapshots' => []], 200),
        ]);
    }

    public function test_a_mail_only_domain_on_an_email_api_is_not_called_clean(): void
    {
        $this->mailOnlyDomain();
        $this->nothingOnTheWeb();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/domain', ['target' => 'mailonly.test'])
            ->assertOk();

        $res->assertJsonPath('result.risk.verdict', 'suspicious');
        $res->assertJsonPath('result.mail.provider', 'Amazon SES');
        $res->assertJsonPath('result.mail.kind', 'api');
        $res->assertJsonPath('result.web.present', false);
        $res->assertJsonPath('result.whois.privacy', true);
        $this->assertNotNull($res->json('result.whois.expires'));
        $this->assertStringContainsString('Mail-only domain', implode(' ', $res->json('result.profile')));
    }

    public function test_dmarc_is_read_from_its_own_record_not_the_domain_txt(): void
    {
        $this->mailOnlyDomain();
        $this->nothingOnTheWeb();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/domain', ['target' => 'mailonly.test'])
            ->assertOk();

        $res->assertJsonPath('result.mail.dmarc_policy', 'quarantine');
        $this->assertNotContains('No DMARC record', $res->json('result.risk.reasons'));
    }

    public function test_a_resolver_timeout_is_not_reported_as_a_dns_record(): void
    {
        $this->mailOnlyDomain(['mailonly.test TXT' => ";; communications error to 1.1.1.1#53: timed out\n;; no servers could be reached"]);
        $this->nothingOnTheWeb();

        $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/domain', ['target' => 'mailonly.test'])
            ->assertOk()
            ->assertJsonPath('result.dns.txt', []);
    }

    public function test_web_history_is_unknown_not_absent_when_the_sources_are_down(): void
    {
        // An outage at crt.sh and the archive must not read as "never had a website".
        $this->mailOnlyDomain();
        Http::fake([
            'rdap.org/*' => Http::response('', 500),
            'crt.sh/*' => Http::response('', 502),
            'api.certspotter.com/*' => Http::response('', 503),
            'archive.org/*' => Http::response('', 503),
        ]);

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/domain', ['target' => 'mailonly.test'])
            ->assertOk();

        $res->assertJsonPath('result.web.present', null);
        $this->assertStringNotContainsString('no website', strtolower(implode(' ', $res->json('result.risk.reasons'))));
    }

    public function test_a_domain_with_certificate_and_archive_history_has_a_web_presence(): void
    {
        $this->mailOnlyDomain([
            'realco.test A' => '93.184.216.34',
            'realco.test MX' => '10 aspmx.l.google.com.',
        ]);
        Http::fake([
            'rdap.org/*' => Http::response('', 500),
            'crt.sh/*' => Http::response([['name_value' => 'www.realco.test']], 200),
            'api.certspotter.com/*' => Http::response([], 200),
            'archive.org/*' => Http::response(['archived_snapshots' => ['closest' => ['timestamp' => '20090314120000']]], 200),
        ]);

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/domain', ['target' => 'realco.test'])
            ->assertOk();

        $res->assertJsonPath('result.web.present', true);
        $res->assertJsonPath('result.web.first_archived', '2009-03-14');
        $res->assertJsonPath('result.mail.provider', 'Google Workspace');
        $res->assertJsonPath('result.mail.kind', 'mailbox');
    }

    public function test_an_email_address_is_investigated_through_its_domain(): void
    {
        $this->mailOnlyDomain();
        $this->nothingOnTheWeb();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/email', ['target' => 'Sabrina.Andrade@mailonly.test'])
            ->assertOk();

        $res->assertJsonPath('result.email.address', 'sabrina.andrade@mailonly.test');
        $res->assertJsonPath('result.email.looks_like_a_name', true);
        $res->assertJsonPath('result.mail.kind', 'api');
        $res->assertJsonPath('iocs.0.type', 'email');
        $this->assertStringContainsString('Suspicious, risk', $res->json('explanation'));
        $this->assertStringContainsString('Address under investigation', $res->json('iocs.0.note'));
        $this->assertDatabaseHas('osint_lookups', ['kind' => 'email', 'target' => 'sabrina.andrade@mailonly.test']);
    }

    public function test_a_disposable_mailbox_domain_is_flagged(): void
    {
        $this->mailOnlyDomain(['mailinator.com MX' => '10 mail.mailinator.com.']);
        $this->nothingOnTheWeb();

        $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/email', ['target' => 'someone@mailinator.com'])
            ->assertOk()
            ->assertJsonPath('result.mail.disposable', true);
    }

    public function test_a_free_mailbox_provider_is_named_as_one(): void
    {
        $this->mailOnlyDomain(['gmail.com MX' => '5 gmail-smtp-in.l.google.com.']);
        $this->nothingOnTheWeb();

        $res = $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/email', ['target' => 'someone@gmail.com'])
            ->assertOk();

        $res->assertJsonPath('result.mail.free', true);
        $this->assertStringContainsString('Free public mailbox provider', implode(' ', $res->json('result.profile')));
    }

    public function test_a_malformed_email_is_rejected(): void
    {
        $this->actingAs($this->super())
            ->postJson('/api/osint/lookup/email', ['target' => 'not-an-email; id'])
            ->assertStatus(422);
    }
}
