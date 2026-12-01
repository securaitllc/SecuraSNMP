<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OsintCase;
use App\Models\OsintLookup;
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
    ];

    public function __construct(private OsintHeaderService $mailHeaders) {}

    public function analyze(Request $request): JsonResponse
    {
        $raw = (string) $request->validate(['target' => ['required', 'string', 'max:'.OsintHeaderService::MAX_BYTES]])['target'];
        try {
            $result = $this->mailHeaders->analyze($raw);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $lookup = OsintLookup::create([
            'actor_id' => $request->user()->id,
            'kind' => 'headers',
            'target' => mb_substr($result['summary']['from']['address'] ?? 'unknown sender', 0, 255),
            'verdict' => $result['risk']['verdict'],
            'summary' => "{$result['risk']['score']}/100 · email check",
            'result' => $result + ['raw' => $raw],
        ]);

        $verdict = self::VERDICT[$result['risk']['verdict']] ?? 'suspicious';
        $origin = $result['origin'];

        return response()->json([
            'lookup_id' => $lookup->id,
            'verdict' => $verdict,
            'advice' => self::ADVICE[$verdict],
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
        ]);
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
        ]);

        // Only the agent's own check, and only once.
        $lookup = OsintLookup::where('id', $data['lookup_id'])
            ->where('actor_id', $request->user()->id)
            ->where('kind', 'headers')
            ->first();
        abort_if(! $lookup || ! is_array($lookup->result), 404, 'That email check was not found.');
        if ($lookup->case_id) {
            return response()->json(['case_number' => $lookup->case->case_number, 'already_sent' => true]);
        }

        $result = $lookup->result;
        $subject = $result['summary']['subject'] ?? null;
        $case = OsintCase::create([
            'case_number' => OsintCase::nextCaseNumber(),
            'title' => mb_substr('Reported email — '.$lookup->target.($subject ? ' — "'.$subject.'"' : ''), 0, 200),
            'severity' => ['malicious' => 'high', 'suspicious' => 'medium'][$lookup->verdict] ?? 'low',
            'status' => 'open',
            'summary' => 'Reported by '.$request->user()->name.' through the email check on '.now()->format('Y-m-d H:i').' UTC.'
                .(empty($data['note']) ? '' : "\n\n".$data['note']),
            'mitre' => ['T1566'],
            'owner_id' => $request->user()->id,
        ]);

        foreach (OsintIocs::fromHeaders($result) as $ioc) {
            $case->iocs()->firstOrCreate(
                ['type' => $ioc['type'], 'value' => $ioc['value']],
                ['confidence' => $ioc['confidence'], 'source' => $ioc['source'], 'context' => ['note' => $ioc['note']],
                    'first_seen' => now(), 'added_by' => $request->user()->id],
            );
        }
        $lookup->update(['case_id' => $case->id]);

        return response()->json(['case_number' => $case->case_number, 'already_sent' => false], 201);
    }
}
