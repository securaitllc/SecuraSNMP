<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OsintLookup;
use App\Services\Osint\OsintDomainService;
use App\Services\Osint\OsintHeaderService;
use App\Services\Osint\OsintIpService;
use App\Services\Osint\OsintPhoneService;
use App\Services\Osint\OsintValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class OsintController extends Controller
{
    public function __construct(
        private OsintDomainService $domains,
        private OsintIpService $ips,
        private OsintPhoneService $phones,
        private OsintHeaderService $mailHeaders,
    ) {}

    public function domain(Request $request): JsonResponse
    {
        $target = (string) $request->validate(['target' => ['required', 'string', 'max:255']])['target'];
        try {
            $result = $this->enrichDomain($target);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $iocs = $this->domainIocs($result);
        $lookupId = $this->log($request, 'domain', $result['host'], $result['risk']['verdict'],
            "{$result['risk']['score']}/100 · ".count($result['subdomains']).' subdomains', $result);

        return response()->json(['result' => $result, 'iocs' => $iocs, 'lookup_id' => $lookupId,
            'explanation' => $this->explain($result['host'], $result['risk'], array_merge($result['profile'], $result['risk']['reasons']))]);
    }

    /**
     * An address is investigated through its domain: who runs the mail, whether the
     * domain is anything more than a mail drop, and what the mailbox name itself shows.
     * Nothing is sent to the address or its mail server.
     */
    public function email(Request $request): JsonResponse
    {
        $target = (string) $request->validate(['target' => ['required', 'string', 'max:254']])['target'];
        try {
            $email = OsintValidator::email($target);
            $result = $this->enrichDomain($email['domain']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $local = $email['local'];
        $result['email'] = $email + [
            // Shared mailboxes are answered by whoever is on duty, not by one person.
            'role_account' => in_array(preg_replace('/[^a-z]/', '', $local), self::ROLE_ACCOUNTS, true),
            'looks_like_a_name' => preg_match('/^[a-z]+[._-][a-z]+$/', $local) === 1,
            'plus_tag' => str_contains($local, '+'),
        ];

        $iocs = array_merge(
            [['type' => 'email', 'value' => $email['address'], 'confidence' => 'high', 'source' => 'analyst',
                'note' => 'Address under investigation. '.($result['profile'][0] ?? '')]],
            $this->domainIocs($result),
        );
        $lookupId = $this->log($request, 'email', $email['address'], $result['risk']['verdict'], "{$result['risk']['score']}/100", $result);

        return response()->json(['result' => $result, 'iocs' => $iocs, 'lookup_id' => $lookupId,
            'explanation' => $this->explain($email['address'], $result['risk'], array_merge($result['profile'], $result['risk']['reasons']))]);
    }

    /**
     * A pasted email header block: who sent it, the path it took, what the receiving
     * server concluded, and live checks on the origin address and the sender's domain.
     */
    public function headers(Request $request): JsonResponse
    {
        $raw = (string) $request->validate(['target' => ['required', 'string', 'max:'.OsintHeaderService::MAX_BYTES]])['target'];
        try {
            $result = $this->mailHeaders->analyze($raw);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $from = $result['summary']['from'];
        $iocs = [];
        $roles = ['from' => 'Sender shown in the From line', 'reply_to' => 'Address replies are sent to', 'return_path' => 'Bounce address (Return-Path)'];
        foreach ($roles as $k => $role) {
            if ($a = $result['summary'][$k]['address']) {
                $iocs[$a] ??= ['type' => 'email', 'value' => $a, 'confidence' => 'high', 'source' => 'header', 'note' => $role.'.'];
            }
        }
        if ($from['base']) {
            $d = $result['sender_domain'];
            $iocs[$from['base']] = ['type' => 'domain', 'value' => $from['base'], 'confidence' => 'high', 'source' => 'header',
                'note' => $d ? $this->domainNote($d) : 'Domain of the sender shown in the From line.'];
        }
        if ($ip = $result['origin']['ip'] ?? null) {
            $iocs[$ip] = ['type' => 'ip', 'value' => $ip, 'confidence' => 'medium', 'source' => 'header',
                'note' => 'IP the message was sent from. '.$this->ipNote($result['origin'])];
        }
        // The pasted headers are the evidence; they are kept with the stored lookup.
        $lookupId = $this->log($request, 'headers', $from['address'] ?? 'unknown sender', $result['risk']['verdict'],
            "{$result['risk']['score']}/100 · ".count($result['hops']).' hops', $result + ['raw' => $raw]);

        $subject = 'Email from '.($from['address'] ?? 'unknown sender').($result['summary']['subject'] ? ' — "'.$result['summary']['subject'].'"' : '');

        return response()->json(['result' => $result, 'iocs' => array_values($iocs), 'lookup_id' => $lookupId,
            'explanation' => $this->explain($subject, $result['risk'], array_column($result['findings'], 'text'))]);
    }

    private const ROLE_ACCOUNTS = [
        'admin', 'administrator', 'info', 'sales', 'support', 'help', 'contact', 'hello', 'office',
        'hr', 'jobs', 'careers', 'recruiting', 'billing', 'accounts', 'noreply', 'donotreply',
        'postmaster', 'abuse', 'webmaster', 'security', 'team', 'marketing',
    ];

    /** Domain enrichment plus hosting detail for the address it is served from. */
    private function enrichDomain(string $target): array
    {
        $result = $this->domains->enrich($target);

        // Enrich the host IP inline so the operator sees hosting without a second search.
        // Falls back to a subdomain-resolved IP when the apex has no A (wildcard-only domain).
        $firstIp = $result['dns']['a'][0] ?? $result['hosting_ip'] ?? null;
        if ($firstIp) {
            $result['ip_enrichment'] = $this->ips->enrich($firstIp);
        }

        return $result;
    }

    public function ip(Request $request): JsonResponse
    {
        $target = (string) $request->validate(['target' => ['required', 'string', 'max:64']])['target'];
        try {
            $result = $this->ips->enrich($target);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        // No threat data is "not checked", never "clean".
        $verdict = ($result['flags_checked'] ?? false) ? (($result['is_threat'] ?? false) ? 'malicious' : 'clean') : null;
        $lookupId = $this->log($request, 'ip', $result['ip'], $verdict, $result['org'] ?? null, $result);

        $note = $this->ipNote($result);

        return response()->json(['result' => $result, 'iocs' => [
            ['type' => 'ip', 'value' => $result['ip'], 'confidence' => 'high', 'source' => 'ipdata', 'note' => $note],
        ], 'lookup_id' => $lookupId, 'explanation' => $this->explain($result['ip'], null, $note !== '' ? [$note] : [])]);
    }

    public function phone(Request $request): JsonResponse
    {
        $target = (string) $request->validate(['target' => ['required', 'string', 'max:32']])['target'];
        try {
            $result = $this->phones->lookup($target);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $lookupId = $this->log($request, 'phone', $result['phone'], $result['verdict'] ?? 'error',
            isset($result['fraud_score']) ? "fraud {$result['fraud_score']}" : null, $result);

        $note = isset($result['fraud_score'])
            ? trim(($result['line_type'] ?? 'Unknown line type').', '.($result['carrier'] ?? 'unknown carrier').". Fraud score {$result['fraud_score']}/100.")
            : '';

        return response()->json(['result' => $result, 'iocs' => [
            ['type' => 'phone', 'value' => $result['phone'], 'confidence' => ($result['fraud_score'] ?? 0) >= 75 ? 'high' : 'medium', 'source' => 'ipqs', 'note' => $note],
        ], 'lookup_id' => $lookupId, 'explanation' => $this->explain($result['phone'], null, $note !== '' ? [$note] : [])]);
    }

    private function domainIocs(array $r): array
    {
        $iocs = [
            ['type' => 'domain', 'value' => $r['base'], 'confidence' => 'high', 'source' => 'whois', 'note' => $this->domainNote($r)],
        ];
        if ($r['host'] !== $r['base']) {
            $iocs[] = ['type' => 'host', 'value' => $r['host'], 'confidence' => 'high', 'source' => 'dns', 'note' => "Host investigated, under {$r['base']}."];
        }
        foreach ($r['dns']['a'] as $ip) {
            $iocs[] = ['type' => 'ip', 'value' => $ip, 'confidence' => 'high', 'source' => 'dns', 'note' => "Address {$r['host']} resolves to."];
        }
        if ($asn = $r['ip_enrichment']['asn'] ?? null) {
            $iocs[] = ['type' => 'asn', 'value' => 'AS'.preg_replace('/^AS/i', '', (string) $asn), 'confidence' => 'medium', 'source' => 'ipdata',
                'note' => 'Network hosting the domain: '.($r['ip_enrichment']['org'] ?? 'unknown').'.'];
        }

        return $iocs;
    }

    /** Why a domain is on a case, in one line: verdict first, then the reasons. */
    private function domainNote(array $r): string
    {
        $why = $r['risk']['reasons'] !== [] ? implode('; ', $r['risk']['reasons']) : ($r['profile'][0] ?? 'No strong signals');

        return mb_substr(ucfirst($r['risk']['verdict'])." {$r['risk']['score']}/100. {$why}.", 0, 500);
    }

    private function ipNote(array $ip): string
    {
        $where = implode(', ', array_filter([$ip['org'] ?? null, $ip['city'] ?? null, $ip['country'] ?? null]));
        $flags = implode(', ', array_keys(array_filter([
            'on threat lists' => $ip['is_threat'] ?? false, 'proxy' => $ip['is_proxy'] ?? false,
            'VPN' => $ip['is_vpn'] ?? false, 'Tor exit' => $ip['is_tor'] ?? false,
        ])));

        return trim(($where !== '' ? $where.'.' : '').($flags !== '' ? ' Flagged: '.$flags.'.' : ''));
    }

    /**
     * The written finding for a lookup — what goes into a case so that whoever opens
     * it later reads why the indicators are there, not just a list of them.
     */
    private function explain(string $subject, ?array $risk, array $lines): string
    {
        $head = $subject.($risk ? ' — '.ucfirst($risk['verdict']).", risk {$risk['score']}/100" : '');
        $lines = array_values(array_unique(array_filter($lines)));

        return $head.($lines !== [] ? "\n- ".implode("\n- ", $lines) : '');
    }

    /** Record the lookup with everything it found; the id lets a case claim it later. */
    private function log(Request $request, string $kind, string $target, ?string $verdict, ?string $summary, array $result = []): int
    {
        return OsintLookup::create([
            'actor_id' => $request->user()->id,
            'kind' => $kind,
            'target' => mb_substr($target, 0, 255),
            'verdict' => $verdict,
            'summary' => $summary,
            'result' => $result ?: null,
        ])->id;
    }
}
