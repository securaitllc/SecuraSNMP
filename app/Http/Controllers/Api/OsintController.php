<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OsintLookup;
use App\Services\Osint\OsintDomainService;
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
        $this->log($request, 'domain', $result['host'], $result['risk']['verdict'],
            "{$result['risk']['score']}/100 · ".count($result['subdomains']).' subdomains');

        return response()->json(['result' => $result, 'iocs' => $iocs]);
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
            [['type' => 'email', 'value' => $email['address'], 'confidence' => 'high', 'source' => 'analyst']],
            $this->domainIocs($result),
        );
        $this->log($request, 'email', $email['address'], $result['risk']['verdict'], "{$result['risk']['score']}/100");

        return response()->json(['result' => $result, 'iocs' => $iocs]);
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
        $verdict = ($result['is_threat'] ?? false) ? 'malicious' : 'clean';
        $this->log($request, 'ip', $result['ip'], $verdict, $result['org'] ?? null);

        return response()->json(['result' => $result, 'iocs' => [
            ['type' => 'ip', 'value' => $result['ip'], 'confidence' => 'high', 'source' => 'ipdata'],
        ]]);
    }

    public function phone(Request $request): JsonResponse
    {
        $target = (string) $request->validate(['target' => ['required', 'string', 'max:32']])['target'];
        try {
            $result = $this->phones->lookup($target);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->log($request, 'phone', $result['phone'], $result['verdict'] ?? 'error',
            isset($result['fraud_score']) ? "fraud {$result['fraud_score']}" : null);

        return response()->json(['result' => $result, 'iocs' => [
            ['type' => 'phone', 'value' => $result['phone'], 'confidence' => ($result['fraud_score'] ?? 0) >= 75 ? 'high' : 'medium', 'source' => 'ipqs'],
        ]]);
    }

    private function domainIocs(array $r): array
    {
        $iocs = [
            ['type' => 'domain', 'value' => $r['base'], 'confidence' => 'high', 'source' => 'whois'],
        ];
        if ($r['host'] !== $r['base']) {
            $iocs[] = ['type' => 'host', 'value' => $r['host'], 'confidence' => 'high', 'source' => 'dns'];
        }
        foreach ($r['dns']['a'] as $ip) {
            $iocs[] = ['type' => 'ip', 'value' => $ip, 'confidence' => 'high', 'source' => 'dns'];
        }
        if ($asn = $r['ip_enrichment']['asn'] ?? null) {
            $iocs[] = ['type' => 'asn', 'value' => 'AS'.$asn, 'confidence' => 'medium', 'source' => 'ipdata'];
        }

        return $iocs;
    }

    private function log(Request $request, string $kind, string $target, ?string $verdict, ?string $summary): void
    {
        OsintLookup::create([
            'actor_id' => $request->user()->id,
            'kind' => $kind,
            'target' => $target,
            'verdict' => $verdict,
            'summary' => $summary,
        ]);
    }
}
