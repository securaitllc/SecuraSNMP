<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OsintCase;
use App\Models\OsintLookup;
use App\Models\User;
use App\Services\Osint\OsintHeaderService;
use App\Services\Osint\OsintIocs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The email check for the Help Desk: paste an email's headers, get a plain verdict
 * and what to do, and hand it to security in one click.
 *
 * It is the same analysis the OSINT console runs, with a deliberately small answer.
 * A Help Desk agent needs "is this safe, why, and what do I do" — not WHOIS records
 * and CVE tables — and has no access to cases, other lookups or the rest of OSINT.
 * The full result is still stored, so security sees everything when it is escalated.
 */
class EmailCheckController extends Controller
{
    private const VERDICT = ['clean' => 'safe', 'suspicious' => 'suspicious', 'malicious' => 'dangerous'];

    private const ADVICE = [
        'safe' => [
            'No warning signs were found in how this message was sent.',
            'This checks who sent it and how, not what it says. If it asks for money, passwords, gift cards or a change of bank details, treat it as suspicious anyway.',
        ],
        'suspicious' => [
            'Do not act on the message yet, and do not click links or open attachments.',
            'If it claims to be from someone you know, confirm by phone using a number you already have, not one in the email.',
            'If anything still looks wrong, send it to security.',
        ],
        'dangerous' => [
            'Do not reply, click links or open attachments.',
            'Tell the person who received it not to act on it.',
            'Send it to security now.',
        ],
        // Not enough was pasted to judge. Saying "safe" here would be a guess.
        'incomplete' => [
            'This could not be checked: the headers are incomplete.',
            'Copy the full headers again, from the first "Received:" line down to the subject, and run the check once more.',
            'Until it has been checked, treat the email as suspicious. If you cannot get the full headers, send it to security.',
        ],
    ];

    public function __construct(private OsintHeaderService $mailHeaders) {}

    public function analyze(Request $request): JsonResponse
    {
        $raw = (string) $request->validate(['target' => ['required', 'string', 'max:'.OsintHeaderService::MAX_BYTES]])['target'];
        try {
            $result = $this->mailHeaders->analyze($raw, deep: false);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $lookup = OsintLookup::create([
            'actor_id' => $request->user()->id,
            'kind' => 'headers',
            'target' => mb_substr($result['summary']['from']['address'] ?? 'unknown sender', 0, 255),
            'verdict' => $result['risk']['verdict'],
            'summary' => "{$result['risk']['score']}/100 · email check",
            'result' => $result,
        ]);

        $verdict = $result['incomplete'] ? 'incomplete' : (self::VERDICT[$result['risk']['verdict']] ?? 'suspicious');
        $origin = $result['origin'];

        // Everything that was looked up, in a line each: the Help Desk sees that the
        // domains and addresses were checked, and what each one turned out to be.
        $domains = [];
        if ($d = $result['sender_domain']) {
            $domains[] = ['role' => 'Sender', 'domain' => $d['base'], 'verdict' => $d['risk']['verdict'], 'score' => $d['risk']['score'],
                'note' => $d['profile'][0] ?? null, 'created_days' => $d['whois']['created_days']];
        }
        foreach ($result['related_domains'] as $d) {
            $domains[] = ['role' => $d['role'], 'domain' => $d['domain'],
                'verdict' => $d['checked'] ? ($d['registered'] ? $d['risk']['verdict'] : 'unregistered') : 'not checked',
                'score' => $d['risk']['score'] ?? null,
                'note' => ! $d['checked'] ? null : ($d['registered'] ? ($d['profile'][0] ?? null) : 'This domain does not appear to be registered.'),
                'created_days' => $d['created_days'] ?? null];
        }
        $ips = [];
        foreach (array_filter(array_merge([$origin ? ['hop' => 1] + $origin : null], $result['path_ips'])) as $ip) {
            $ips[] = ['ip' => $ip['ip'], 'role' => $ip['ip'] === ($origin['ip'] ?? null) ? 'Sent from' : 'Passed through',
                // Routing data already ends the owner's name with its country code.
                'owner' => implode(', ', array_filter([$ip['org'] ?? null,
                    str_ends_with((string) ($ip['org'] ?? ''), ', '.($ip['country'] ?? '')) ? null : ($ip['country'] ?? null)])) ?: null,
                'flags' => array_keys(array_filter(['threat' => $ip['is_threat'] ?? false, 'proxy' => $ip['is_proxy'] ?? false, 'vpn' => $ip['is_vpn'] ?? false, 'tor' => $ip['is_tor'] ?? false])),
                'flags_checked' => (bool) ($ip['flags_checked'] ?? false)];
        }

        $advice = self::ADVICE[$verdict];
        // Said every time: the check reads headers, and a clean sender proves nothing
        // about what the email carries.
        if ($verdict !== 'incomplete') {
            $advice[] = 'This checks who sent the email. It does not check links or attachments: never open them on the strength of this result.';
        }

        return response()->json([
            'lookup_id' => $lookup->id,
            'verdict' => $verdict,
            'advice' => $advice,
            'reasons' => $result['findings'],
            'message' => [
                'from' => $result['summary']['from']['address'],
                'from_name' => $result['summary']['from']['display'],
                'reply_to' => $result['summary']['reply_to']['address'],
                'subject' => $result['summary']['subject'],
                'date' => $result['summary']['date'],
                'sent_from' => $origin ? trim(implode(', ', array_filter([$origin['org'] ?? null, $origin['country'] ?? null])).' ('.$origin['ip'].')') : null,
            ],
            'checks' => $result['auth'],
            // The mail software that handled the message, with its known flaws.
            'mail_servers' => array_map(fn (array $m) => [
                'software' => $m['software'],
                'version' => $m['version'],
                'host' => $m['host'],
                'kind' => $m['kind'],
                'end_of_support' => $m['end_of_support'] ?? null,
                'cve_state' => $m['cve']['state'] ?? null,
                'cve_total' => $m['cve']['total'] ?? null,
                'cve_exploited' => $m['cve']['exploited'] ?? null,
                'cve_critical' => $m['cve']['critical'] ?? null,
                'cve_note' => $m['cve']['note'] ?? null,
                'top_cves' => array_map(fn ($c) => array_intersect_key($c, array_flip(['id', 'score', 'exploited'])), array_slice($m['cve']['top'] ?? [], 0, 3)),
            ], $result['mail_servers']),
            'facts' => $this->facts($result),
            'domains' => $domains,
            'ips' => $ips,
            'score' => $result['risk']['score'],
        ]);
    }

    /**
     * The handful of facts a person reads to decide, each marked when it is the
     * thing that is wrong. "bad" is a reason not to trust the email; "warn" is a
     * reason to look twice. The page highlights them; it does not have to guess.
     *
     * @return list<array{label: string, value: string, flag: ?string, note: ?string}>
     */
    private function facts(array $r): array
    {
        $s = $r['summary'];
        $from = $s['from'];
        $text = implode(' ', array_column($r['findings'], 'text'));
        $facts = [];

        $spoofName = $from['display'] && preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $from['display'], $m)
            && ! str_ends_with(strtolower($m[0]), (string) $from['base']) ? $m[0] : null;
        if ($from['display']) {
            $facts[] = ['label' => 'Claims to be', 'value' => $from['display'], 'flag' => $spoofName ? 'bad' : null,
                'note' => $spoofName ? "The name shows {$spoofName}, but that is not who sent it." : null];
        }

        $d = $r['sender_domain'];
        $senderFlag = match ($d['risk']['verdict'] ?? null) { 'malicious' => 'bad', 'suspicious' => 'warn', default => null };
        if ($spoofName || str_contains($text, 'checked the sender as')) {
            $senderFlag = 'bad';
        } elseif (str_contains($text, 'Nothing ties this message')) {
            $senderFlag ??= 'warn';
        }
        $facts[] = ['label' => 'Really sent by', 'value' => $from['address'] ?? 'unknown', 'flag' => $from['address'] ? $senderFlag : 'bad',
            'note' => $d ? ($d['profile'][0] ?? null) : null];

        $reply = $s['reply_to']['address'];
        $replyOther = $reply && $s['reply_to']['base'] !== $from['base'];
        $facts[] = ['label' => 'Replies go to', 'value' => $reply ?? 'the same address', 'flag' => $replyOther ? 'bad' : null,
            'note' => $replyOther ? 'A reply would go to a different organisation than the sender shown.' : null];

        if ($d) {
            $age = $d['whois']['created_days'];
            $facts[] = ['label' => "Sender's domain", 'value' => $d['base'].($age !== null ? ' · registered '.$this->ago($age) : ''),
                'flag' => $age !== null && $age <= 30 ? 'bad' : ($age !== null && $age <= 365 ? 'warn' : $senderFlag),
                'note' => implode('; ', array_slice($d['risk']['reasons'], 0, 3)) ?: null];
        }

        $a = $r['auth'];
        // Same rule as the analysis: once DMARC has passed, SPF or DKIM failing on its
        // own is what forwarding does, and must not paint the row red.
        $tied = in_array($a['dmarc'], ['pass', 'bestguesspass'], true);
        $authBad = $a['dmarc'] === 'fail' || ($a['compauth'] ?? null) === 'fail'
            || (! $tied && (in_array($a['spf'], ['fail', 'softfail'], true) || $a['dkim'] === 'fail'));
        $authNone = ! $a['spf'] && ! $a['dkim'] && ! $a['dmarc'];
        $facts[] = ['label' => 'Sender checks', 'value' => 'SPF '.($a['spf'] ?? '—').' · DKIM '.($a['dkim'] ?? '—').' · DMARC '.($a['dmarc'] ?? '—'),
            'flag' => $authBad ? 'bad' : ($authNone ? 'warn' : null),
            'note' => $authBad ? 'The receiving server could not confirm the sender.' : ($authNone ? 'No result recorded: the sender is unconfirmed.' : null)];

        if ($o = $r['origin']) {
            $flags = array_keys(array_filter(['on threat lists' => $o['is_threat'] ?? false, 'a proxy' => $o['is_proxy'] ?? false, 'a VPN' => $o['is_vpn'] ?? false, 'a Tor exit' => $o['is_tor'] ?? false]));
            $tor = stripos((string) ($o['org'] ?? ''), 'tor') !== false && preg_match('/\btor\b|torservers/i', (string) $o['org']);
            $facts[] = ['label' => 'Sent from', 'value' => trim(implode(', ', array_filter([$o['org'] ?? null, $o['country'] ?? null])).' ('.$o['ip'].')'),
                'flag' => $flags || $tor ? 'bad' : null,
                'note' => $flags ? 'This address is '.implode(', ', $flags).'.' : ($tor ? 'This network runs Tor exit relays, used to hide where mail really comes from.' : null)];
        }

        return $facts;
    }

    private function ago(int $days): string
    {
        return match (true) {
            $days < 60 => "{$days} days ago",
            $days < 730 => round($days / 30).' months ago',
            default => intdiv($days, 365).' years ago',
        };
    }

    /**
     * Hand a checked email to security as a case. Everything on the case comes from
     * the stored analysis, not from the request, so it cannot be altered on the way.
     */
    public function escalate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lookup_id' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:2000'],
            'mojo_ticket' => OsintCase::TICKET_RULE,
        ], ['mojo_ticket.regex' => 'Enter the Mojo ticket number only, for example 1234567.']);
        $ticket = OsintCase::cleanTicket($data['mojo_ticket'] ?? null);

        // Only the agent's own check, and only once.
        $lookup = OsintLookup::where('id', $data['lookup_id'])
            ->where('actor_id', $request->user()->id)
            ->where('kind', 'headers')
            ->first();
        abort_if(! $lookup || ! is_array($lookup->result), 404, 'That email check was not found.');
        if ($lookup->case_id) {
            return response()->json(['case_number' => $lookup->case->case_number, 'mojo_ticket' => $lookup->case->mojo_ticket, 'already_sent' => true]);
        }

        $result = $lookup->result;
        $subject = $result['summary']['subject'] ?? null;
        $case = OsintCase::create([
            'case_number' => OsintCase::nextCaseNumber(),
            'title' => mb_substr('Reported email — '.$lookup->target.($subject ? ' — "'.$subject.'"' : ''), 0, 200),
            'mojo_ticket' => $ticket,
            'severity' => ['malicious' => 'high', 'suspicious' => 'medium'][$lookup->verdict] ?? 'low',
            'status' => 'open',
            'summary' => 'Reported by '.$request->user()->name.' through the email check on '.now()->format('Y-m-d H:i').' UTC'
                .($ticket ? " (Mojo ticket {$ticket})" : '').'.'
                .(empty($data['note']) ? '' : "\n\n".$data['note']),
            'mitre' => ['T1566'],
            'owner_id' => $request->user()->id,
            'source' => 'email_check',
            'reported_by' => $request->user()->id,
            'reported_verdict' => $lookup->verdict,
        ]);

        foreach (OsintIocs::fromHeaders($result) as $ioc) {
            $case->iocs()->firstOrCreate(
                ['type' => $ioc['type'], 'value' => $ioc['value']],
                ['confidence' => $ioc['confidence'], 'source' => $ioc['source'], 'context' => ['note' => $ioc['note']],
                    'first_seen' => now(), 'added_by' => $request->user()->id],
            );
        }
        $lookup->update(['case_id' => $case->id]);

        // Tell security straight away, on every device that has asked for alerts. The
        // in-app badge, dashboard banner and tab title pick it up on their next poll.
        try {
            \App\Services\PushNotifier::toUsers(
                User::query()->where('role', 'super_admin')->where('is_active', true)->pluck('id')->all(),
                'security_report',
                $lookup->verdict === 'malicious' ? 'critical' : 'warning',
                "Reported email {$case->case_number}".($ticket ? " · Mojo {$ticket}" : ''),
                $request->user()->name.' reported an email from '.$lookup->target.'.',
                ['url' => "/osint/cases/{$case->id}"],
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['case_number' => $case->case_number, 'mojo_ticket' => $ticket, 'already_sent' => false], 201);
    }
}
