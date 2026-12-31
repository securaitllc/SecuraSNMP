<?php

namespace App\Services\Osint;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Which mail server software handled a message, and whether that version has
 * published vulnerabilities.
 *
 * Mail servers sign their work: each Received line usually names the software that
 * wrote it, often with a version ("(Exim 4.96)", "Microsoft SMTP Server id
 * 15.2.1118.40"). That is read here, then the version is checked live against NVD.
 *
 * Three limits are stated wherever the result is shown, because each one can make a
 * clean-looking answer wrong:
 *
 *   - a line written before the message reached us was written by the sender's side
 *     and can be forged;
 *   - Linux distributions patch old versions without changing the number, so a listed
 *     CVE may already be fixed on that server;
 *   - "no CVEs" is only claimed when NVD answered for a product name known to work.
 *     No version, an unsupported product or a failed lookup is "could not check".
 */
class OsintMailServerService
{
    private const NVD = 'https://services.nvd.nist.gov/rest/json/cves/2.0';

    /**
     * Software named inside a Received line.
     * [label, kind, NVD "vendor:product" or null when no reliable match exists, pattern]
     * The first capture group, when there is one, is the version.
     */
    private const SOFTWARE = [
        ['Exim', 'self-hosted', 'exim:exim', '/\(Exim (\d+(?:\.\d+){1,3})\)/i'],
        ['Postfix', 'self-hosted', 'postfix:postfix', '/\(Postfix(?: (\d+(?:\.\d+){1,3}))?[,)]/i'],
        ['Sendmail', 'self-hosted', 'sendmail:sendmail', '/\((\d+\.\d+\.\d+)\/\d+\.\d+\.\d+\)|Sendmail (\d+\.\d+\.\d+)/i'],
        ['Haraka', 'self-hosted', 'haraka_project:haraka', '/Haraka\/(\d+(?:\.\d+){1,3})|\(Haraka\b/'],
        ['Zimbra', 'self-hosted', 'synacor:zimbra_collaboration_suite', '/\bZimbra (\d+\.\d+\.\d+)|\(Zimbra\b/i'],
        ['MDaemon', 'self-hosted', 'mdaemon:mdaemon', '/MDaemon(?: PRO)?(?: v?(\d+(?:\.\d+){1,3}))?/i'],
        ['IceWarp', 'self-hosted', 'icewarp:mail_server', '/IceWarp(?: (\d+(?:\.\d+){1,3}))?/i'],
        ['OpenSMTPD', 'self-hosted', null, '/\(OpenSMTPD\)/i'],
        ['qmail', 'self-hosted', null, '/\(qmail \d+ invoked/i'],
        ['hMailServer', 'self-hosted', null, '/hMailServer/i'],
        ['CommuniGate Pro', 'self-hosted', null, '/CommuniGate Pro(?: SMTP)?(?: (\d+(?:\.\d+){1,3}))?/i'],
        ['Kerio Connect', 'self-hosted', null, '/Kerio Connect(?: (\d+(?:\.\d+){1,3}))?/i'],
        ['HCL Domino', 'self-hosted', null, '/(?:Lotus|HCL) Domino(?: Release (\d+(?:\.\d+){1,3}))?/i'],
        ['PowerMTA', 'bulk sender', null, '/PowerMTA/i'],
    ];

    /** Hosted mail, recognised by the server's name. The provider patches it, not the sender. */
    private const HOSTED = [
        'outlook.com' => 'Microsoft Exchange Online (Microsoft 365)',
        'office365.com' => 'Microsoft Exchange Online (Microsoft 365)',
        'google.com' => 'Gmail / Google Workspace',
        'googlemail.com' => 'Gmail / Google Workspace',
        'amazonses.com' => 'Amazon SES',
        'amazonaws.com' => 'Amazon SES',
        'sendgrid.net' => 'SendGrid',
        'mailgun.org' => 'Mailgun',
        'mailgun.net' => 'Mailgun',
        'pphosted.com' => 'Proofpoint',
        'mimecast.com' => 'Mimecast',
        'barracudanetworks.com' => 'Barracuda',
        'icloud.com' => 'iCloud Mail',
        'yahoo.com' => 'Yahoo Mail',
        'protonmail.ch' => 'Proton Mail',
        'zoho.com' => 'Zoho Mail',
        'messagingengine.com' => 'Fastmail',
        'secureserver.net' => 'GoDaddy',
    ];

    /** Exchange cumulative updates by the third number of the build. */
    private const EXCHANGE_CU = [
        '15.2' => [1748 => 15, 1544 => 14, 1258 => 13, 1118 => 12, 986 => 11, 922 => 10, 858 => 9, 792 => 8, 721 => 7, 659 => 6, 595 => 5, 529 => 4, 464 => 3, 397 => 2, 330 => 1],
        '15.1' => [2507 => 23, 2375 => 22, 2308 => 21, 2242 => 20, 2176 => 19, 2106 => 18, 2044 => 17, 1979 => 16, 1913 => 15, 1847 => 14, 1779 => 13, 1713 => 12, 1591 => 11, 1531 => 10, 1466 => 9, 1415 => 8, 1261 => 7, 1034 => 6, 845 => 5, 669 => 4, 544 => 3, 466 => 2, 396 => 1],
    ];

    private const EXCHANGE_YEAR = ['15.2' => '2019', '15.1' => '2016', '15.0' => '2013', '14.3' => '2010', '14.2' => '2010', '14.1' => '2010', '14.0' => '2010', '8.3' => '2007'];

    /** Out of vendor support: no further security fixes, whatever NVD lists. */
    private const EXCHANGE_END_OF_SUPPORT = ['2007' => '2017-04-11', '2010' => '2020-10-13', '2013' => '2023-04-11', '2016' => '2025-10-14', '2019' => '2025-10-14'];

    /**
     * @param  list<string>  $received  raw Received values in travel order (first hop first)
     * @return list<array<string, mixed>>
     */
    /** Distinct product versions looked up per check. */
    private const MAX_CVE_LOOKUPS = 6;

    public function analyze(array $received): array
    {
        $servers = [];
        foreach (array_slice($received, 0, 40) as $i => $line) {
            $found = $this->identify($line);
            if (! $found) {
                continue;
            }
            $key = $found['software'].'|'.($found['version'] ?? '').'|'.($found['host'] ?? '');
            if (isset($servers[$key])) {
                continue;
            }
            $servers[$key] = $found + ['hop' => $i + 1];
        }

        // One NVD question per distinct product and version, not per hop.
        $checked = [];
        foreach ($servers as &$server) {
            $cpe = $server['cpe'] ?? null;
            unset($server['cpe']);
            if (! $cpe) {
                continue;
            }
            // A paste decides how many Received lines there are, so it must not decide
            // how many outside lookups one check makes.
            if (! isset($checked[$cpe]) && count($checked) >= self::MAX_CVE_LOOKUPS) {
                $server['cve'] = ['state' => 'error', 'note' => 'Not looked up: this message names more mail servers than one check asks about.'];

                continue;
            }
            $server['cve'] = $checked[$cpe] ??= $this->cves($cpe);
        }

        return array_values($servers);
    }

    private function identify(string $line): ?array
    {
        $host = preg_match('/\bby\s+([A-Za-z0-9.\-]{1,255})/i', $line, $b) ? strtolower($b[1]) : null;

        // Exchange names itself by protocol text, and its build number is the version.
        if (preg_match('/Microsoft SMTP Server(?:\s*\([^)]*\))?\s+id\s+(\d+)\.(\d+)\.(\d+)\.(\d+)/i', $line, $m)) {
            return $this->exchange($host, $m);
        }
        if (stripos($line, 'Microsoft SMTP') !== false) {
            return ['software' => 'Microsoft Exchange Server', 'kind' => 'self-hosted', 'version' => null, 'host' => $host,
                'cve' => ['state' => 'no_version', 'note' => 'The header does not give the build, so the version cannot be checked.']];
        }

        foreach (self::HOSTED as $suffix => $name) {
            if ($host && ($host === $suffix || str_ends_with($host, '.'.$suffix))) {
                return ['software' => $name, 'kind' => 'hosted service', 'version' => null, 'host' => $host,
                    'cve' => ['state' => 'hosted', 'note' => 'Hosted service: the provider runs and patches it. There is no version to check.']];
            }
        }

        foreach (self::SOFTWARE as [$label, $kind, $cpe, $pattern]) {
            if (! preg_match($pattern, $line, $m)) {
                continue;
            }
            $version = null;
            foreach (array_slice($m, 1) as $group) {
                if ($group !== '' && $group !== null) {
                    $version = $group;
                    break;
                }
            }
            $out = ['software' => $label, 'kind' => $kind, 'version' => $version, 'host' => $host];
            if (! $version) {
                $out['cve'] = ['state' => 'no_version', 'note' => 'The header names the software but not its version, so it cannot be checked.'];
            } elseif (! $cpe) {
                $out['cve'] = ['state' => 'unsupported', 'note' => 'CVE lookup is not available for this product yet. Check the vendor advisories for this version.'];
            } else {
                $out['cpe'] = $cpe.':'.$version;
            }

            return $out;
        }

        return null;
    }

    private function exchange(?string $host, array $m): array
    {
        $build = "{$m[1]}.{$m[2]}.{$m[3]}.{$m[4]}";
        $line = "{$m[1]}.{$m[2]}";

        // 15.20 is the build line Microsoft runs in its own cloud.
        if ($line === '15.20') {
            return ['software' => 'Microsoft Exchange Online (Microsoft 365)', 'kind' => 'hosted service', 'version' => $build, 'host' => $host,
                'cve' => ['state' => 'hosted', 'note' => 'Hosted service: Microsoft runs and patches it.']];
        }

        $year = self::EXCHANGE_YEAR[$line] ?? null;
        $out = [
            'software' => 'Microsoft Exchange Server'.($year ? ' '.$year : ''),
            'kind' => 'self-hosted', 'version' => $build, 'host' => $host,
            'end_of_support' => $year ? (self::EXCHANGE_END_OF_SUPPORT[$year] ?? null) : null,
        ];

        $cu = null;
        foreach (self::EXCHANGE_CU[$line] ?? [] as $third => $number) {
            if ((int) $m[3] >= $third) {
                $cu = $number;
                break;
            }
        }
        if ($year && $cu) {
            $out['version'] = "{$build} (CU{$cu})";
            $out['cpe'] = "microsoft:exchange_server:{$year}:cumulative_update_{$cu}";
            $out['cve_scope'] = "CVEs listed for Exchange {$year} CU{$cu}. Security updates installed on top of the CU are not visible in a header, so some may already be fixed.";
        } else {
            $out['cve'] = ['state' => 'unsupported', 'note' => 'This Exchange build cannot be matched to a CVE list automatically.'];
        }

        return $out;
    }

    /**
     * CVEs NVD lists for one product version ("vendor:product:version[:update]").
     * Cached for a day: NVD allows few requests, and the answer rarely changes.
     */
    private function cves(string $cpe): array
    {
        $cached = Cache::get($key = 'osint:mailserver:cve:'.md5($cpe));
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $req = Http::timeout(8)->acceptJson();
            if ($apiKey = config('vuln.nvd_api_key')) {
                $req = $req->withHeaders(['apiKey' => $apiKey]);
            }
            $r = $req->get(self::NVD, ['virtualMatchString' => 'cpe:2.3:a:'.$cpe, 'resultsPerPage' => 200]);
        } catch (\Throwable $e) {
            return ['state' => 'error', 'note' => 'The CVE database could not be reached. Not checked.'];
        }
        if (! $r->ok() || ! is_array($r->json('vulnerabilities'))) {
            return ['state' => 'error', 'note' => "The CVE database answered {$r->status()}. Not checked."];
        }

        $list = [];
        foreach ($r->json('vulnerabilities') as $row) {
            $cve = $row['cve'] ?? [];
            $metric = $cve['metrics']['cvssMetricV31'][0]['cvssData']
                ?? $cve['metrics']['cvssMetricV40'][0]['cvssData']
                ?? $cve['metrics']['cvssMetricV30'][0]['cvssData']
                ?? $cve['metrics']['cvssMetricV2'][0]['cvssData'] ?? [];
            $summary = '';
            foreach ($cve['descriptions'] ?? [] as $d) {
                if (($d['lang'] ?? '') === 'en') {
                    $summary = (string) $d['value'];
                    break;
                }
            }
            $list[] = [
                'id' => (string) ($cve['id'] ?? ''),
                'score' => isset($metric['baseScore']) ? (float) $metric['baseScore'] : null,
                'published' => substr((string) ($cve['published'] ?? ''), 0, 10),
                // CISA lists it as exploited in real attacks.
                'exploited' => isset($cve['cisaExploitAdd']),
                'summary' => mb_substr($summary, 0, 300),
            ];
        }
        usort($list, fn (array $a, array $b) => [$b['exploited'], $b['score'] ?? 0, $b['published']] <=> [$a['exploited'], $a['score'] ?? 0, $a['published']]);

        $total = (int) $r->json('totalResults', count($list));
        $result = [
            'state' => $total > 0 ? 'vulnerable' : 'none_listed',
            'total' => $total,
            'exploited' => count(array_filter($list, fn (array $c) => $c['exploited'])),
            'critical' => count(array_filter($list, fn (array $c) => ($c['score'] ?? 0) >= 9)),
            'highest' => $list === [] ? null : max(array_map(fn (array $c) => $c['score'] ?? 0, $list)),
            'top' => array_slice($list, 0, 8),
            'note' => $total > 0 ? null : 'NVD lists no CVEs for this exact version.',
        ];
        Cache::put($key, $result, now()->addDay());

        return $result;
    }
}
