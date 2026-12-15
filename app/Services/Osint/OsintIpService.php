<?php

namespace App\Services\Osint;

use App\Models\OsintIntegration;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

/**
 * IP enrichment via ipdata.co (geo, ASN, proxy/VPN/threat flags). Key stored encrypted.
 *
 * When ipdata has no key or refuses the request, the network and country still come
 * from public routing data (Team Cymru, over DNS, no key). That answers "whose
 * address is this"; it cannot answer "is it a threat", so the flags are reported as
 * not checked rather than as clean.
 */
class OsintIpService
{
    /** @var callable(array,int):string runs a command, returns stdout ('' on failure) */
    private $runner;

    /** Tests must not make real DNS queries unless they hand in their own runner. */
    private bool $fallbackAllowed;

    public function __construct(?callable $runner = null)
    {
        $this->fallbackAllowed = $runner !== null || ! app()->runningUnitTests();
        $this->runner = $runner ?? function (array $cmd, int $timeout): string {
            $p = new Process($cmd);
            $p->setTimeout($timeout);
            try {
                $p->run();
            } catch (\Throwable $e) {
                // keep whatever was captured
            }

            return $p->getOutput();
        };
    }

    /** @param bool $reputation also ask VirusTotal what security vendors say about the address */
    public function enrich(string $rawIp, bool $reputation = false): array
    {
        $out = $this->describe($rawIp);

        return $reputation ? $out + ['vendors' => $this->vendorVerdict($out['ip'])] : $out;
    }

    /** What security vendors say about the address now (VirusTotal). Cached for a day. */
    private function vendorVerdict(string $ip): array
    {
        $key = OsintIntegration::keyFor('virustotal');
        if (! $key) {
            return ['state' => 'no_key'];
        }
        $cacheKey = 'osint:vt:ip:'.$ip;
        if (is_array($hit = \Illuminate\Support\Facades\Cache::get($cacheKey))) {
            return $hit;
        }
        if (! VtBudget::take()) {
            return ['state' => 'error', 'note' => 'VirusTotal lookup limit reached for this minute. Not checked.'];
        }
        try {
            $r = Http::timeout(8)->acceptJson()->withHeaders(['x-apikey' => $key])->get("https://www.virustotal.com/api/v3/ip_addresses/{$ip}");
        } catch (\Throwable $e) {
            return ['state' => 'error', 'note' => 'VirusTotal could not be reached.'];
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

    private function describe(string $rawIp): array
    {
        $ip = OsintValidator::ip($rawIp);
        $key = OsintIntegration::keyFor('ipdata');
        if (! $key) {
            return $this->routing($ip, ['ip' => $ip, 'configured' => false]);
        }

        try {
            $r = Http::timeout(10)->acceptJson()->get("https://api.ipdata.co/{$ip}", ['api-key' => $key]);
        } catch (\Throwable $e) {
            return $this->routing($ip, ['ip' => $ip, 'configured' => true, 'error' => 'ipdata request failed']);
        }
        if (! $r->ok()) {
            // ipdata explains itself in the body ("IP or domain not in whitelist",
            // "quota exceeded"); the bare status code sent people guessing.
            $why = trim((string) $r->json('message'));

            return $this->routing($ip, ['ip' => $ip, 'configured' => true,
                'error' => "ipdata {$r->status()}".($why !== '' ? ': '.mb_substr($why, 0, 160) : '')]);
        }
        $d = $r->json();
        $threat = $d['threat'] ?? [];
        // ipdata's one "is_threat" flag is not the whole answer: an address can sit on
        // named blocklists, or carry a high threat score, with that flag still false
        // (103.150.68.124, 2026-12-14, read "no threat" and the email read clean).
        // ipdata's own catch-all list ("ipdata") names 8.8.8.8 and 1.1.1.1 with both
        // attacker and abuser false (PROD, 2026-12-14), so it is not evidence. A named
        // third-party list is reported, but only ipdata's own verdict makes a threat.
        $rawLists = (array) ($threat['blocklists'] ?? []);
        $lists = array_values(array_filter(array_map(fn ($b) => is_array($b) ? (string) ($b['name'] ?? '') : '', (array) ($threat['blocklists'] ?? [])),
            fn ($n) => $n !== '' && strcasecmp($n, 'ipdata') !== 0));
        $scores = (array) ($threat['scores'] ?? []);

        return [
            'ip' => $ip,
            'configured' => true,
            'source' => 'ipdata',
            'flags_checked' => true,
            'city' => $d['city'] ?? null,
            'country' => $d['country_name'] ?? null,
            'asn' => $d['asn']['asn'] ?? null,
            'org' => $d['asn']['name'] ?? null,
            'route' => $d['asn']['route'] ?? null,
            'is_proxy' => (bool) ($threat['is_proxy'] ?? false),
            'is_vpn' => (bool) ($threat['is_anonymous'] ?? false),
            'is_tor' => (bool) ($threat['is_tor'] ?? false),
            // ipdata's bare flag counts unless its only ground is that catch-all list.
            'is_threat' => (bool) ($threat['is_known_attacker'] ?? false) || (bool) ($threat['is_known_abuser'] ?? false)
                || ((bool) ($threat['is_threat'] ?? false) && ($rawLists === [] || $lists !== [])),
            'is_attacker' => (bool) ($threat['is_known_attacker'] ?? false),
            'is_abuser' => (bool) ($threat['is_known_abuser'] ?? false),
            'is_datacenter' => (bool) ($threat['is_datacenter'] ?? false),
            'blocklists' => array_slice($lists, 0, 10),
            'threat_score' => isset($scores['threat_score']) ? (int) $scores['threat_score'] : null,
            'trust_score' => isset($scores['trust_score']) ? (int) $scores['trust_score'] : null,
        ];
    }

    /** Network and country from public routing data, added to whatever ipdata left us. */
    private function routing(string $ip, array $base): array
    {
        $base += ['flags_checked' => false];
        if (! $this->fallbackAllowed) {
            return $base;
        }

        if (str_contains($ip, ':')) {
            $nibbles = str_split(bin2hex((string) inet_pton($ip)));
            $name = implode('.', array_reverse($nibbles)).'.origin6.asn.cymru.com';
        } else {
            $name = implode('.', array_reverse(explode('.', $ip))).'.origin.asn.cymru.com';
        }
        // "15169 | 8.8.8.0/24 | US | arin | 2023-12-28"
        $origin = array_map('trim', explode('|', trim($this->txt($name), '"')));
        if (! isset($origin[2]) || ! preg_match('/^\d+/', $origin[0], $m)) {
            // DNS to the routing registry is filtered on some networks; the same
            // facts are published over HTTPS.
            return $base + $this->routingOverHttps($ip);
        }
        $asn = $m[0];
        // "15169 | US | arin | 2000-03-30 | GOOGLE, US"
        $owner = array_map('trim', explode('|', trim($this->txt("AS{$asn}.asn.cymru.com"), '"')));

        return $base + [
            'source' => 'routing',
            'asn' => 'AS'.$asn,
            // Team Cymru ends the holder with ", <country>"; the country is its own field.
            'org' => isset($owner[4]) ? preg_replace('/,\s*[A-Z]{2}$/', '', $owner[4]) : null,
            'route' => $origin[1] ?: null,
            'country' => $origin[2] ?: null,
            'city' => null,
        ];
    }

    /** ASN, holder, prefix and country from RIPEstat (covers every registry). */
    private function routingOverHttps(string $ip): array
    {
        try {
            $overview = Http::timeout(8)->acceptJson()
                ->get('https://stat.ripe.net/data/prefix-overview/data.json', ['resource' => $ip])->json('data');
            $asn = $overview['asns'][0] ?? null;
            if (! $asn) {
                return [];
            }
            $country = Http::timeout(6)->acceptJson()
                ->get('https://stat.ripe.net/data/rir-stats-country/data.json', ['resource' => $ip])
                ->json('data.located_resources.0.location');
        } catch (\Throwable $e) {
            return isset($asn) && $asn ? ['source' => 'routing', 'asn' => 'AS'.$asn['asn'], 'org' => $asn['holder'] ?? null,
                'route' => $overview['resource'] ?? null, 'country' => null, 'city' => null] : [];
        }

        return [
            'source' => 'routing',
            'asn' => 'AS'.$asn['asn'],
            'org' => $asn['holder'] ?? null,
            'route' => $overview['resource'] ?? null,
            'country' => is_string($country) ? $country : null,
            'city' => null,
        ];
    }

    private function txt(string $name): string
    {
        $lines = array_filter(array_map('trim', explode("\n", ($this->runner)(['dig', '@1.1.1.1', '+short', 'TXT', $name], 6))),
            fn (string $l) => $l !== '' && ! str_starts_with($l, ';'));

        return (string) (array_values($lines)[0] ?? '');
    }
}
