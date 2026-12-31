<?php

namespace App\Services\Osint;

use App\Models\OsintIntegration;
use App\Support\WebhookUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Passive domain enrichment for a phishing investigation: WHOIS, DNS, TLS cert and
 * subdomains (crt.sh + certspotter CT, subfinder, and VirusTotal passive DNS for
 * wildcard-fronted hosts CT can't see). All local tools run through
 * Process with ARRAY args (no shell) on already-validated input; upstream calls go through
 * the Http client so tests can fake them. Read-only — it never touches the target.
 */
class OsintDomainService
{
    /** @var callable(array,int):string runs a command, returns stdout ('' on failure) */
    private $runner;

    /** True only with the default (production) runner — the concurrent subfinder process
     *  runs live tools, which tests (custom fake runner) must not spawn. */
    private bool $liveTools;

    public function __construct(?callable $runner = null)
    {
        $this->liveTools = $runner === null;
        $this->runner = $runner ?? function (array $cmd, int $timeout): string {
            $p = new Process($cmd);
            $p->setTimeout($timeout);
            // Keep partial output on timeout: whois hands back the registrar + creation date
            // early, then the registrar referral hangs — killing it must not discard the data.
            try {
                $p->run();
            } catch (\Throwable $e) {
                // fall through to whatever was captured before the kill
            }

            return $p->getOutput();
        };
    }

    /** @return array structured enrichment for the host + its base domain */
    /**
     * @param  bool  $deep  false skips subdomain enumeration (subfinder, VirusTotal,
     *                      the enum sidecar): the quick pass used for the other
     *                      domains found in an email, where the question is what
     *                      the domain is, not how big it is.
     * @param  \DateTimeInterface|null  $deadline  no lookup starts after this moment.
     *                      The result then carries `complete => false`: its empty
     *                      fields mean "not looked up", not "nothing there".
     */
    public function enrich(string $rawInput, bool $deep = true, bool $reputation = true, ?\DateTimeInterface $deadline = null): array
    {
        $host = OsintValidator::domain($rawInput);
        $base = OsintValidator::baseDomain($rawInput);
        // A domain taken from an email is looked up by its registrable name only. A
        // full hostname can be made unique per recipient (u8231.sender.com), and a DNS
        // query for it would tell the sender's name servers that this email was opened.
        if (! $deep) {
            $host = $base;
        }

        // One instance may look up several domains; nothing carries over between them.
        $this->subSources = [];
        $this->ctCerts = null;
        $this->firstArchived = null;
        $this->archiveAnswered = false;
        $this->deep = $deep;
        $this->deadline = $deadline;
        $this->cutShort = false;

        $vtKey = $deep ? OsintIntegration::keyFor('virustotal') : null;
        $whois = $this->whois($base);

        // whois output is free text and differs by registry, and some of it is typed
        // by the registrant. RDAP is the registries' structured answer: when it gives
        // a registration date, that date is used and the whois text is not. It is also
        // the only reliable way to tell "not registered" from "registered, no details".
        $rdap = $this->rdap($base);
        $rdapDays = $this->daysSince($rdap['created']);
        if ($rdapDays !== null) {
            $whois['created'] = $rdap['created'];
            $whois['created_days'] = $rdapDays;
        }
        // Only a date that could be read proves a registration; other text does not.
        $whois['registered'] = $whois['created_days'] !== null
            ? true
            : ($rdap['registered'] ?? ($whois['nameservers'] !== [] ? true : null));

        // What security vendors say about the domain now (VirusTotal). Cached for a
        // day: the free key allows a handful of lookups a minute.
        $vendors = $reputation ? $this->vendorVerdict($base) : ['state' => 'skipped'];
        $dns = $this->dns($host);
        // DMARC is published at _dmarc.<domain>, never on the domain's own TXT. Looking
        // for it there reported "No DMARC record" for every domain that had one.
        $dns['dmarc'] = $this->dmarc($host, $base);
        $subdomains = $this->subdomains($base, $vtKey);
        // The quick pass never connects to the domain's own servers. Reading its
        // certificate opens a TLS session to it, which tells whoever runs it that this
        // address is investigating them; for a domain found in an email, that is the
        // sender. Certificate history comes from the public CT logs instead.
        // Never connect to the domain's own servers. Reading a certificate opens a TLS
        // session to whoever runs the domain (usually the sender being investigated),
        // tells them this address is looking, and hands their server's reply to a
        // native parser. Certificate history comes from the public CT logs instead.
        $tls = ['issuer' => null, 'not_before' => null, 'has_cert' => false, 'skipped' => true];
        $www = $deep && $dns['a'] === [] ? $this->dns('www.'.$host) : ['a' => [], 'aaaa' => []];
        $mail = $this->mail($host, $dns);
        $web = $this->web($dns, $www, $tls);
        $risk = $this->score($whois, $dns, $subdomains, $mail, $web, $vendors);
        $profile = $this->profile($whois, $mail, $web);
        $sub_sources = $this->subSources;

        // The host IP to enrich (ipdata). A wildcard-only domain — e.g. a phishing
        // platform — has NO apex A record (only *.domain resolves), so dns.a is empty.
        // Fall back to a discovered subdomain (or www) so the Hosting panel still shows
        // where the domain is actually served instead of a misleading "add a key" prompt.
        $hosting_ip = $dns['a'][0] ?? null;
        if (! $hosting_ip) {
            // Prefer www (resolves via the wildcard), then any discovered subdomain that
            // ISN'T the apex itself (CT sources list the base domain among "subdomains").
            $hosting_ip = $www['a'][0] ?? null;
            $probes = array_values(array_filter(
                array_column($subdomains, 'name'),
                fn ($n) => $n !== $host && $n !== $base && $n !== 'www.'.$host
            ));
            // Bounded: every probe is five DNS queries, and a kit can have hundreds of names.
            // Never in the quick pass: those names were chosen by the domain's owner.
            foreach (array_slice($deep ? $probes : [], 0, 5) as $probe) {
                if ($hosting_ip) {
                    break;
                }
                $hosting_ip = $this->lookup($probe, 'A')[0] ?? null;
            }
        }

        $complete = ! $this->cutShort;

        return compact('host', 'base', 'whois', 'dns', 'mail', 'web', 'tls', 'subdomains', 'sub_sources', 'risk', 'profile', 'hosting_ip', 'vendors', 'complete');
    }

    private bool $deep = true;

    /** No lookup starts after this moment. Null: no time limit. */
    private ?\DateTimeInterface $deadline = null;

    /** A lookup was skipped or cut off because the deadline passed. */
    private bool $cutShort = false;

    /** True once the deadline has passed; remembers that the result is partial. */
    private function expired(): bool
    {
        if ($this->deadline !== null && now()->gte($this->deadline)) {
            $this->cutShort = true;
        }

        return $this->cutShort;
    }

    /** Run a local tool, never past the deadline. */
    private function run(array $cmd, int $timeout): string
    {
        if ($this->deadline === null) {
            return ($this->runner)($cmd, $timeout);
        }
        if ($this->expired()) {
            return '';
        }
        $left = (int) ceil(now()->diffInSeconds($this->deadline, false));
        $out = ($this->runner)($cmd, max(1, min($timeout, $left)));
        // A tool still running at the deadline was killed: its answer is partial.
        $this->expired();

        return $out;
    }

    /** Per-source status for subdomain enum, so the UI can say "crt.sh unavailable" honestly. */
    private array $subSources = [];

    private function whois(string $base): array
    {
        $out = $this->run(['whois', $base], 10);
        $get = function (array $keys) use ($out): ?string {
            foreach (explode("\n", $out) as $line) {
                foreach ($keys as $k) {
                    if (stripos($line, $k) === 0 || preg_match('/^\s*'.preg_quote($k, '/').'\s*:/i', $line)) {
                        $v = trim(substr($line, strpos($line, ':') + 1));
                        if ($v !== '') {
                            return $v;
                        }
                    }
                }
            }

            return null;
        };
        $created = $this->whoisCreated($out);

        $registrantOrg = $get(['Registrant Organization', 'Registrant Organisation']);
        $registrantName = $get(['Registrant Name']);

        return [
            'registrar' => $get(['Registrar:', 'Registrar', 'Sponsoring Registrar']),
            'created' => $created,
            'created_days' => $this->daysSince($created),
            'updated' => $get(['Updated Date', 'Last Updated On', 'last-modified']),
            'expires' => $get(['Registry Expiry Date', 'Registrar Registration Expiration Date', 'Expiry Date', 'Expiration Date', 'paid-till']),
            'registrant_org' => $registrantOrg,
            'registrant_name' => $registrantName,
            'registrant_country' => $get(['Registrant Country']),
            // The owner is hidden behind a privacy or proxy service. Common and legal,
            // but it means the registration says nothing about who is behind the domain.
            'privacy' => preg_match('/privacy|proxy|redacted|whoisguard|protect|withheld|not disclosed|data protected|gdpr masked/i', $registrantOrg.' '.$registrantName) === 1,
            'status' => array_map(fn (string $v) => explode(' ', $v)[0], $this->allValues($out, ['Domain Status'])),
            'dnssec' => $get(['DNSSEC']),
            'abuse_email' => $get(['Registrar Abuse Contact Email']),
            'nameservers' => $this->allValues($out, ['Name Server', 'nserver']),
        ];
    }

    /**
     * The creation date from whois text, or null.
     *
     * Some registries print each field as a heading with the value on the lines
     * below it. There the registrant's own name or address is a bare line, and a
     * registrant named "Creation Date: 1999-01-01" would otherwise be read as the
     * registry's field. Lines under a registrant or contact heading are skipped.
     * When more than one date is found the newest wins: reading a domain as
     * younger than it is costs a second look, reading it as older hides a
     * days-old sender.
     */
    private function whoisCreated(string $out): ?string
    {
        $keys = ['Creation Date', 'created', 'Registered On', 'Registration Time'];
        $inContact = false;
        $best = null;
        $bestAt = null;
        $unread = null;
        foreach (explode("\n", $out) as $line) {
            if (trim($line) === '') {
                $inContact = false;

                continue;
            }
            // A heading: a field name with nothing after the colon.
            if (preg_match('/^\s*\[?([^:\]]+)\]?\s*:\s*$/', $line, $m)) {
                $inContact = preg_match('/^(registrant|admin|tech|billing|owner|holder|contact|person|organi[sz]ation|name|address)/i', trim($m[1])) === 1;

                continue;
            }
            if ($inContact) {
                continue;
            }
            foreach ($keys as $k) {
                if (stripos($line, $k) !== 0 && ! preg_match('/^\s*'.preg_quote($k, '/').'\s*:/i', $line)) {
                    continue;
                }
                $v = trim(substr($line, strpos($line, ':') + 1));
                if ($v === '') {
                    continue;
                }
                try {
                    $at = \Illuminate\Support\Carbon::parse($v);
                } catch (\Throwable $e) {
                    // Shown as the registry wrote it, but it never counts as an age.
                    $unread ??= $v;

                    continue;
                }
                if ($bestAt === null || $at->gt($bestAt)) {
                    $best = $v;
                    $bestAt = $at;
                }
            }
        }

        return $best ?? $unread;
    }

    private function dns(string $host): array
    {
        // Resolve via a PUBLIC resolver (@1.1.1.1), not the container's default. On a
        // secured network the local resolver often sinkholes/RPZ-blocks the very domains
        // OSINT investigates (e.g. a known phishing domain), returning empty A records +
        // internal NS — which then breaks host-IP enrichment. Public DNS returns the real
        // records regardless of the local security filter.
        return [
            'a' => $this->lookup($host, 'A'),
            'aaaa' => $this->lookup($host, 'AAAA'),
            'mx' => $this->lookup($host, 'MX'),
            'ns' => $this->lookup($host, 'NS'),
            'txt' => $this->lookup($host, 'TXT'),
        ];
    }

    /**
     * One record type for one name. dig reports its own failures on stdout as lines
     * starting with ";;" ("communications error … timed out"); those are not records,
     * and passing them on showed a resolver timeout as the domain's MX or TXT.
     *
     * @return list<string>
     */
    private function lookup(string $name, string $type): array
    {
        $lines = array_map('trim', explode("\n", $this->run(['dig', '@1.1.1.1', '+short', $name, $type], 8)));
        $lines = array_filter($lines, fn (string $l) => $l !== '' && ! str_starts_with($l, ';'));
        // For a name that is an alias, dig prints the CNAME target before the
        // addresses. Callers of an address lookup expect addresses only.
        if ($type === 'A' || $type === 'AAAA') {
            $lines = array_filter($lines, fn (string $l) => filter_var($l, FILTER_VALIDATE_IP) !== false);
        }

        return array_values($lines);
    }

    /** The DMARC policy record: the host's own, else the one its base domain publishes. */
    private function dmarc(string $host, string $base): ?string
    {
        foreach (array_unique([$host, $base]) as $name) {
            foreach ($this->lookup('_dmarc.'.$name, 'TXT') as $txt) {
                $txt = trim(str_replace('" "', '', $txt), '"');
                if (stripos($txt, 'v=DMARC1') === 0) {
                    return $txt;
                }
            }
        }

        return null;
    }

    /**
     * Who receives mail for a domain, keyed by a fragment of the MX host name.
     * The kind matters more than the brand: a mailbox service means a person reads
     * the mail; an email API hands each message to software; a forwarder or alias
     * service hides the real mailbox behind it.
     */
    private const MAIL_PROVIDERS = [
        'inbound-smtp.' => ['Amazon SES', 'api'],
        'mailgun.org' => ['Mailgun', 'api'],
        'sendgrid.net' => ['SendGrid', 'api'],
        'postmarkapp.com' => ['Postmark', 'api'],
        'mandrillapp.com' => ['Mandrill', 'api'],
        'resend.com' => ['Resend', 'api'],
        'google.com' => ['Google Workspace', 'mailbox'],
        'googlemail.com' => ['Google Workspace', 'mailbox'],
        'outlook.com' => ['Microsoft 365', 'mailbox'],
        'protonmail.ch' => ['Proton Mail', 'mailbox'],
        'zoho.' => ['Zoho Mail', 'mailbox'],
        'icloud.com' => ['iCloud Mail', 'mailbox'],
        'yahoodns.net' => ['Yahoo Mail', 'mailbox'],
        'messagingengine.com' => ['Fastmail', 'mailbox'],
        'secureserver.net' => ['GoDaddy', 'mailbox'],
        'yandex.' => ['Yandex Mail', 'mailbox'],
        'mail.ru' => ['Mail.ru', 'mailbox'],
        'titan.email' => ['Titan', 'mailbox'],
        'pphosted.com' => ['Proofpoint', 'gateway'],
        'mimecast.com' => ['Mimecast', 'gateway'],
        'barracudanetworks.com' => ['Barracuda', 'gateway'],
        'mx.cloudflare.net' => ['Cloudflare Email Routing', 'forwarding'],
        'improvmx.com' => ['ImprovMX', 'forwarding'],
        'forwardemail.net' => ['Forward Email', 'forwarding'],
        'registrar-servers.com' => ['Namecheap forwarding', 'forwarding'],
        'simplelogin.co' => ['SimpleLogin', 'forwarding'],
        'anonaddy.me' => ['addy.io', 'forwarding'],
        'addy.io' => ['addy.io', 'forwarding'],
    ];

    /** Free public mailbox domains: the domain itself says nothing about the person. */
    private const FREE_MAIL = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'yahoo.com', 'ymail.com', 'aol.com', 'icloud.com', 'me.com', 'mac.com', 'proton.me',
        'protonmail.com', 'pm.me', 'gmx.com', 'gmx.net', 'mail.com', 'zoho.com', 'yandex.com',
        'yandex.ru', 'mail.ru', 'tutanota.com', 'tuta.com', 'fastmail.com', 'hey.com', 'comcast.net',
        'att.net', 'verizon.net', 'sbcglobal.net', 'bellsouth.net', 'cox.net', 'charter.net',
    ];

    private function mail(string $host, array $dns): array
    {
        $mx = array_map(fn (string $r) => rtrim(strtolower((string) preg_replace('/^\d+\s+/', '', $r)), '.'), $dns['mx']);
        // "0 ." is the null MX: the domain declares that it accepts no mail.
        $mx = array_values(array_filter($mx, fn (string $h) => $h !== ''));

        $provider = null;
        $kind = $mx === [] ? 'none' : 'self-hosted';
        foreach ($mx as $h) {
            foreach (self::MAIL_PROVIDERS as $needle => [$name, $type]) {
                if (str_contains($h, $needle)) {
                    [$provider, $kind] = [$name, $type];
                    break 2;
                }
            }
        }

        $spf = null;
        foreach ($dns['txt'] as $txt) {
            $txt = trim(str_replace('" "', '', $txt), '"');
            if (stripos($txt, 'v=spf1') === 0) {
                $spf = $txt;
            }
        }
        $policy = $dns['dmarc'] && preg_match('/\bp\s*=\s*(none|quarantine|reject)/i', $dns['dmarc'], $m) ? strtolower($m[1]) : null;

        return [
            'mx' => $mx,
            'provider' => $provider,
            'kind' => $kind,
            'spf' => $spf,
            'dmarc' => $dns['dmarc'],
            'dmarc_policy' => $policy,
            'free' => in_array($host, self::FREE_MAIL, true),
            'disposable' => self::isDisposable($host),
        ];
    }

    /** Is the domain on the public disposable-mailbox list (bundled, ~10k domains)? */
    public static function isDisposable(string $domain): bool
    {
        static $list = null;
        if ($list === null) {
            $file = resource_path('data/disposable_email_domains.txt');
            $list = is_file($file) ? array_flip(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
        }
        $parts = explode('.', strtolower($domain));
        // Check the name and every parent, so a subdomain of a listed service still matches.
        while (count($parts) >= 2) {
            if (isset($list[implode('.', $parts)])) {
                return true;
            }
            array_shift($parts);
        }

        return false;
    }

    /**
     * Does the domain have any web presence, now or in the past? Three independent
     * passive records: an address to serve a site from, certificates ever issued for
     * it (Certificate Transparency), and Internet Archive captures. A real company
     * leaves all three; a domain that exists only to send and receive mail leaves none.
     */
    private function web(array $dns, array $www, array $tls): array
    {
        $hasAddress = $dns['a'] !== [] || $dns['aaaa'] !== [] || $www['a'] !== [] || $www['aaaa'] !== [];
        $certs = $this->ctCerts;
        $first = $this->firstArchived;
        // "No presence" is only claimed when a source actually answered. An outage at
        // crt.sh or archive.org is "unknown", not "never had a website".
        $present = $hasAddress || $tls['has_cert'] || ($certs ?? 0) > 0 || $first !== null;
        $known = $certs !== null && $this->archiveAnswered;

        return [
            'has_address' => $hasAddress,
            'ct_certificates' => $certs,
            'first_archived' => $first,
            'present' => $present ? true : ($known ? false : null),
        ];
    }

    /** Certificates CT has ever logged for the domain; null when no CT source answered. */
    private ?int $ctCerts = null;

    /** Earliest Internet Archive capture (Y-m-d), and whether the archive answered at all. */
    private ?string $firstArchived = null;

    private bool $archiveAnswered = false;

    /**
     * Subdomains from crt.sh + certspotter (CT), VirusTotal passive DNS, and the enum
     * sidecar (subfinder -all + dnsx). ALL run CONCURRENTLY via one HTTP pool so the block
     * costs the slowest single source, not their sum — the old sequential chain hit ~50s on
     * an established domain and blew the UI's 60s abort. Local subfinder is dropped: the enum
     * sidecar runs subfinder -all (keyed + bounded) far better, and it was the 15-20s hog.
     */
    private function subdomains(string $base, ?string $vtKey): array
    {
        if ($this->expired()) {
            return [];
        }
        $found = [];
        $add = function (string $name, string $src) use (&$found, $base) {
            $name = ltrim(strtolower(trim($name)), '*.');
            if ($name !== '' && str_ends_with($name, $base)) {
                $found[$name] = $found[$name] ?? $src;
            }
        };

        $enum = config('services.osint_enum');
        $enumToken = $enum['token'] ?: OsintIntegration::keyFor('osint_enum');
        $enumOn = $this->deep && ! empty($enum['url']) && ! empty($enumToken);

        // subfinder (free CT/passive aggregation — NO VirusTotal quota) runs CONCURRENTLY
        // with the HTTP pool: start it non-blocking here, read it after the pool, so its
        // ~15s overlaps the pool and costs ~no extra wall-time. Skipped under a fake runner
        // (tests) so no real tool spawns.
        $subfinder = null;
        if ($this->liveTools && $this->deep) {
            try {
                $subfinder = new Process(self::subfinderCommand($base), storage_path('app/subfinder'));
                $subfinder->setTimeout(15);
                $subfinder->start();
            } catch (\Throwable $e) {
                $subfinder = null;
            }
        }

        // VirusTotal shares one small per-minute allowance with every other lookup.
        $vtAllowed = $vtKey && VtBudget::take();
        $responses = Http::pool(function ($pool) use ($vtAllowed, $base, $vtKey, $enum, $enumToken, $enumOn) {
            $reqs = [];
            // crt.sh answers with every certificate ever issued under the name, which
            // for a large domain is hundreds of megabytes. Only when asked to go deep.
            if ($this->deep) {
                $reqs[] = $pool->as('crtsh')->timeout(8)->acceptJson()
                    ->get('https://crt.sh/', ['q' => '%.'.$base, 'output' => 'json']);
            }
            $reqs[] =
                $pool->as('certspotter')->timeout(8)->acceptJson()
                    ->get('https://api.certspotter.com/v1/issuances', ['domain' => $base, 'include_subdomains' => 'true', 'expand' => 'dns_names']);
            // Internet Archive: the capture closest to 1996 is the earliest one it holds.
            $reqs[] = $pool->as('archive')->timeout(8)->acceptJson()
                ->get('https://archive.org/wayback/available', ['url' => $base, 'timestamp' => '19960101']);
            if ($vtAllowed) {
                $reqs[] = $pool->as('virustotal')->timeout(10)->acceptJson()->withHeaders(['x-apikey' => $vtKey])
                    ->get("https://www.virustotal.com/api/v3/domains/{$base}/subdomains", ['limit' => 40]);
            }
            if ($enumOn) {
                // No VT key forwarded — the app already queries VirusTotal directly, so
                // passing it here would DOUBLE the VT quota per lookup. enum's subfinder
                // runs on free sources.
                $reqs[] = $pool->as('enum')->timeout(20)->withHeaders(['x-enum-token' => (string) $enumToken])
                    ->post(rtrim($enum['url'], '/').'/enum', ['domain' => $base]);
            }

            return $reqs;
        });

        $resp = fn (string $k) => ($responses[$k] ?? null) instanceof \Illuminate\Http\Client\Response ? $responses[$k] : null;

        // crt.sh (chronically flaky — certspotter is the CT fallback when it 502s).
        if (($r = $resp('crtsh')) && $r->ok() && is_array($r->json())) {
            foreach ($r->json() as $row) {
                foreach (preg_split('/\s+/', (string) ($row['name_value'] ?? '')) as $name) {
                    $add($name, 'crt.sh');
                }
            }
            $this->subSources['crt.sh'] = 'ok';
            $this->ctCerts = count($r->json());
        } else {
            $this->subSources['crt.sh'] = ! $this->deep ? 'skipped' : 'unavailable'.(($r = $resp('crtsh')) ? ' ('.$r->status().')' : '');
        }

        // certspotter.
        if (($r = $resp('certspotter')) && $r->ok() && is_array($r->json())) {
            foreach ($r->json() as $row) {
                foreach ((array) ($row['dns_names'] ?? []) as $name) {
                    $add($name, 'certspotter');
                }
            }
            $this->subSources['certspotter'] = 'ok';
            $this->ctCerts = max($this->ctCerts ?? 0, count($r->json()));
        } else {
            $this->subSources['certspotter'] = 'unavailable';
        }

        if (($r = $resp('archive')) && $r->ok() && is_array($r->json())) {
            $this->archiveAnswered = true;
            $ts = (string) $r->json('archived_snapshots.closest.timestamp', '');
            $this->firstArchived = strlen($ts) >= 8 ? substr($ts, 0, 4).'-'.substr($ts, 4, 2).'-'.substr($ts, 6, 2) : null;
        }

        // VirusTotal passive DNS — the only source that sees subdomains hidden behind a
        // Cloudflare wildcard cert. Page 1 came from the pool; paginate the rest only when a
        // cursor is present (a domain with >40 subs — uncommon), bounded to keep it quick.
        if (! $this->deep) {
            $this->subSources['virustotal'] = 'skipped';
        } elseif (! $vtKey) {
            $this->subSources['virustotal'] = 'no key';
        } elseif (! $vtAllowed) {
            $this->subSources['virustotal'] = 'limit reached, not checked';
        } elseif (($r = $resp('virustotal')) && $r->ok()) {
            foreach ((array) $r->json('data', []) as $row) {
                $add((string) ($row['id'] ?? ''), 'virustotal');
            }
            $this->subSources['virustotal'] = 'ok';
            $cursor = $r->json('meta.cursor');
            $pages = 1;
            while ($cursor && $pages < 3 && VtBudget::take()) {
                try {
                    $vt = Http::withHeaders(['x-apikey' => $vtKey])->timeout(8)->acceptJson()
                        ->get("https://www.virustotal.com/api/v3/domains/{$base}/subdomains", ['limit' => 40, 'cursor' => $cursor]);
                    if (! $vt->ok()) {
                        break;
                    }
                    foreach ((array) $vt->json('data', []) as $row) {
                        $add((string) ($row['id'] ?? ''), 'virustotal');
                    }
                    $cursor = $vt->json('meta.cursor');
                    $pages++;
                } catch (\Throwable $e) {
                    break;
                }
            }
        } else {
            $this->subSources['virustotal'] = 'unavailable';
        }

        // Dedicated enumeration sidecar (enum/ container).
        if (! $this->deep) {
            $this->subSources['enum'] = 'skipped';
        } elseif (! $enumOn) {
            $this->subSources['enum'] = 'not configured';
        } elseif (($r = $resp('enum')) && $r->ok()) {
            foreach ((array) $r->json('subdomains', []) as $name) {
                $add((string) $name, 'enum');
            }
            $this->subSources['enum'] = 'ok';
        } else {
            $this->subSources['enum'] = 'unavailable';
        }

        // Collect the concurrent subfinder — it ran alongside the pool, so it's usually done.
        if ($subfinder) {
            try {
                $subfinder->wait();
                foreach (array_filter(array_map('trim', explode("\n", $subfinder->getOutput()))) as $name) {
                    $add($name, 'subfinder');
                }
                $this->subSources['subfinder'] = 'ok';
            } catch (\Throwable $e) {
                $this->subSources['subfinder'] = 'unavailable';
            }
        }

        ksort($found);

        return array_map(fn ($src, $name) => ['name' => $name, 'source' => $src], $found, array_keys($found));
    }

    /**
     * subfinder writes its config + provider-key files next to its cwd when not told
     * otherwise — under php-fpm that is public/, where nginx served them to anyone.
     * Point it at storage/ and seed the files so it never needs to create its own.
     *
     * @return list<string>
     */
    public static function subfinderCommand(string $base): array
    {
        $dir = storage_path('app/subfinder');
        $config = $dir.'/config.yaml';
        $providers = $dir.'/provider-config.yaml';

        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (! is_file($config)) {
            file_put_contents($config, "# subfinder config file\n");
        }
        if (! is_file($providers)) {
            file_put_contents($providers, "alienvault: []\n");
        }

        return ['subfinder', '-silent', '-d', $base, '-timeout', '8', '-config', $config, '-pc', $providers];
    }

    private function score(array $whois, array $dns, array $subdomains, array $mail, array $web, array $vendors = []): array
    {
        $score = 0;
        $reasons = [];
        if (($vendors['state'] ?? null) === 'ok') {
            if ($vendors['malicious'] >= 2) {
                $score += 60;
                $reasons[] = "Flagged malicious by {$vendors['malicious']} security vendors (VirusTotal)";
            } elseif ($vendors['malicious'] + $vendors['suspicious'] >= 1) {
                $score += 25;
                $reasons[] = ($vendors['malicious'] + $vendors['suspicious']).' security vendor(s) flag this domain (VirusTotal)';
            }
        }
        if (($whois['registered'] ?? null) === false) {
            // Mail can name a domain nobody owns: replies and bounces to it go nowhere
            // anyone can be held to, and anyone could register it tomorrow.
            $score += 45;
            $reasons[] = 'Not a registered domain';
        }
        $age = $whois['created_days'];
        if ($age !== null && $age <= 7) {
            $score += 60;  // sub-week registration is a strong phishing signal
            $reasons[] = "Registered {$age} days ago";
        } elseif ($age !== null && $age <= 30) {
            $score += 45;
            $reasons[] = "Registered {$age} days ago";
        } elseif ($age !== null && $age <= 365) {
            $score += 15;
            $reasons[] = "Registered {$age} days ago — under a year old";
        }
        if (! $dns['dmarc']) {
            $score += 10;
            $reasons[] = 'No DMARC record';
        }
        if (count($subdomains) >= 10) {
            $score += 15;
            $reasons[] = count($subdomains).' subdomains — possible kit';
        }
        if ($mail['disposable']) {
            $score += 50;
            $reasons[] = 'Listed as a disposable mailbox service';
        }
        // A domain that takes mail but has never had a website was set up for mail alone.
        if ($mail['kind'] !== 'none' && $web['present'] === false && ! $mail['free']) {
            $score += 25;
            $reasons[] = 'Receives mail but has no website and no certificate or archive history';
        }
        if ($mail['kind'] === 'api') {
            $score += 20;
            $reasons[] = "Mail is received by {$mail['provider']}, an email API — software reads it, not a mailbox";
        } elseif ($mail['kind'] === 'forwarding') {
            $score += 10;
            $reasons[] = "Mail is forwarded by {$mail['provider']} — the real mailbox is hidden";
        }
        $score = min(100, $score);
        $verdict = $score >= 70 ? 'malicious' : ($score >= 35 ? 'suspicious' : 'clean');

        return compact('score', 'verdict', 'reasons');
    }

    /**
     * What the domain is, in plain sentences — the facts an investigator would write
     * down, whether or not they add to the score.
     *
     * @return list<string>
     */
    private function profile(array $whois, array $mail, array $web): array
    {
        $out = [];
        if ($mail['free']) {
            $out[] = 'Free public mailbox provider. Anyone can open an address here, so the domain says nothing about the person.';
        }
        if ($web['present'] === false) {
            $out[] = $mail['kind'] === 'none'
                ? 'No website and no mail: the domain is registered but unused.'
                : 'Mail-only domain: no website, no certificate ever issued, never captured by the Internet Archive.';
        } elseif ($web['present'] === null && ! $web['has_address']) {
            $out[] = 'No website address. Certificate or archive history could not be checked, so past use is unknown.';
        }
        $out[] = match ($mail['kind']) {
            'none' => 'The domain cannot receive mail (no MX record).',
            'api' => "Incoming mail goes to {$mail['provider']}, an email API. Messages are handed to software, which is how automated and bulk-created inboxes are built.",
            'forwarding' => "Incoming mail is forwarded by {$mail['provider']}. The mailbox that finally receives it is not visible.",
            'gateway' => "Incoming mail passes through {$mail['provider']}, a corporate mail security gateway.",
            'mailbox' => "Mail is hosted by {$mail['provider']}, a normal mailbox service.",
            default => 'Mail is received by the domain\'s own server ('.($mail['mx'][0] ?? 'unknown').').',
        };
        if ($whois['privacy']) {
            $out[] = 'The owner is hidden behind a privacy or proxy service ('.trim((string) $whois['registrant_org']).').';
        } elseif ($whois['registrant_org']) {
            $out[] = 'Registered to '.$whois['registrant_org'].($whois['registrant_country'] ? ' ('.$whois['registrant_country'].')' : '').'.';
        }

        return $out;
    }

    /**
     * Registration facts from RDAP. registered: true, false (the registry has no such
     * domain), or null (no answer).
     *
     * @return array{registered: ?bool, created: ?string}
     */
    private function rdap(string $base): array
    {
        if ($this->expired()) {
            return ['registered' => null, 'created' => null];
        }
        try {
            $r = Http::timeout(6)->acceptJson()->get('https://rdap.org/domain/'.$base);
        } catch (\Throwable $e) {
            return ['registered' => null, 'created' => null];
        }
        if ($r->status() === 404) {
            return ['registered' => false, 'created' => null];
        }
        if (! $r->ok() || ! is_array($r->json())) {
            return ['registered' => null, 'created' => null];
        }
        $created = null;
        foreach ((array) $r->json('events', []) as $e) {
            if (($e['eventAction'] ?? '') === 'registration') {
                $created = (string) ($e['eventDate'] ?? '') ?: null;
            }
        }

        return ['registered' => true, 'created' => $created];
    }

    /**
     * How many security vendors on VirusTotal currently call the domain malicious or
     * suspicious. Never reported as clean when it was not checked.
     *
     * @return array{state: string, malicious?: int, suspicious?: int, harmless?: int, total?: int, note?: string}
     */
    private function vendorVerdict(string $base): array
    {
        $key = OsintIntegration::keyFor('virustotal');
        if (! $key) {
            return ['state' => 'no_key', 'note' => 'Add a VirusTotal key in Integrations to see what security vendors say.'];
        }
        $cacheKey = 'osint:vt:domain:'.$base;
        if (is_array($hit = \Illuminate\Support\Facades\Cache::get($cacheKey))) {
            return $hit;
        }
        if ($this->expired()) {
            return ['state' => 'error', 'note' => 'The check ran out of time. Not checked.'];
        }
        if (! VtBudget::take()) {
            return ['state' => 'error', 'note' => 'VirusTotal lookup limit reached for this minute. Not checked.'];
        }
        try {
            $r = Http::timeout(8)->acceptJson()->withHeaders(['x-apikey' => $key])
                ->get("https://www.virustotal.com/api/v3/domains/{$base}");
        } catch (\Throwable $e) {
            return ['state' => 'error', 'note' => 'VirusTotal could not be reached.'];
        }
        if ($r->status() === 429) {
            return ['state' => 'error', 'note' => 'VirusTotal lookup limit reached. Try again in a minute.'];
        }
        if ($r->status() === 404) {
            // VirusTotal has never seen it. That is information, not a clean bill.
            $out = ['state' => 'unknown', 'note' => 'VirusTotal has no record of this domain.'];
            \Illuminate\Support\Facades\Cache::put($cacheKey, $out, now()->addHours(6));

            return $out;
        }
        if (! $r->ok()) {
            return ['state' => 'error', 'note' => "VirusTotal answered {$r->status()}."];
        }
        $stats = (array) $r->json('data.attributes.last_analysis_stats', []);
        $out = [
            'state' => 'ok',
            'malicious' => (int) ($stats['malicious'] ?? 0),
            'suspicious' => (int) ($stats['suspicious'] ?? 0),
            'harmless' => (int) ($stats['harmless'] ?? 0),
            'total' => array_sum(array_map('intval', $stats)),
        ];
        \Illuminate\Support\Facades\Cache::put($cacheKey, $out, now()->addDay());

        return $out;
    }

    private function allValues(string $out, array $keys): array
    {
        $vals = [];
        foreach (explode("\n", $out) as $line) {
            foreach ($keys as $k) {
                if (preg_match('/^\s*'.preg_quote($k, '/').'\s*:\s*(.+)$/i', $line, $m)) {
                    $vals[strtolower(trim($m[1]))] = trim($m[1]);
                }
            }
        }

        return array_values($vals);
    }

    private function daysSince(?string $date): ?int
    {
        if (! $date) {
            return null;
        }
        try {
            return (int) now()->diffInDays(\Illuminate\Support\Carbon::parse($date), true);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
