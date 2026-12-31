<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Circuit;
use App\Models\NoraReply;
use App\Models\NoraRequest;
use App\Services\Lumen\GraphMailbox;
use App\Services\Lumen\NoraComposer;
use App\Services\Lumen\NoraGates;
use App\Services\Lumen\NoraInboxReader;
use App\Services\Lumen\NoraSender;
use App\Services\Lumen\NoraTicketRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * Phase 1 of carrier ticketing via Lumen NORA: Nodus writes the email, a human reads
 * it and clicks Send. The gates warn; they do not block. When NORA replies with a
 * ticket number, the inbox reader (NoraInboxReader, over Microsoft Graph) records it
 * on the circuit; the NOC can still enter it by hand.
 */
class NoraController extends Controller
{
    /** The email as it would be sent, plus the gate warnings, for review. */
    public function preview(Request $request, Circuit $circuit, NoraComposer $composer, NoraGates $gates): JsonResponse
    {
        if (! NoraComposer::handles($circuit)) {
            return response()->json(['message' => 'This circuit\'s carrier is not handled by NORA.'], 422);
        }
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(NoraComposer::KINDS)],
            'impact' => ['nullable', Rule::in(NoraComposer::IMPACTS)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json([
            'enabled' => (bool) config('nora.enabled'),
            'to' => config('nora.address'),
            'from' => config('nora.from_address'),
            'gates' => $this->withDuplicateWarning($gates->evaluate($circuit), $circuit, $data['kind'] ?? 'open_ticket'),
            ...$composer->compose($circuit, $data['kind'] ?? 'open_ticket', $data['impact'] ?? null, $data['note'] ?? null),
        ]);
    }

    /**
     * A repair ticket opened beside one Lumen already has is a duplicate: two tickets,
     * two technicians, one closed as "no trouble found". Lumen also opens tickets by
     * itself (potential trouble), so the number on file is not the whole picture. Before
     * a new ticket the operator is told what Nodus knows, and to ask Lumen first.
     *
     * A warning, not a refusal: a site that is hard down must not wait on an email.
     *
     * @param  array<string, mixed>  $gates
     * @return array<string, mixed>
     */
    private function withDuplicateWarning(array $gates, Circuit $circuit, string $kind): array
    {
        if ($kind !== 'open_ticket') {
            return $gates;
        }
        if (filled($circuit->isp_ticket)) {
            array_unshift($gates['warnings'], "This circuit already has Lumen ticket {$circuit->isp_ticket} on file. Ask for its status or add a note to it. A new ticket would be a second one for the same fault.");

            return $gates;
        }
        $asked = NoraRequest::where('circuit_id', $circuit->id)->where('kind', 'open_tickets')
            ->where('sent_at', '>=', now()->subDay())->latest('sent_at')->first();
        if (! $asked) {
            array_unshift($gates['warnings'], 'Nodus has not asked Lumen which tickets are open on this circuit in the last 24 hours. Send "List open tickets for this circuit" first: Lumen may already have one, opened by itself.');
        } elseif (! $asked->replied_at) {
            array_unshift($gates['warnings'], 'Lumen was asked which tickets are open on this circuit and has not answered yet. A ticket opened now may be a second one.');
        }

        return $gates;
    }

    /** Send it. The body may have been edited in the preview; what is sent is what is stored. */
    public function send(Request $request, Circuit $circuit, NoraComposer $composer, NoraSender $sender): JsonResponse
    {
        if (! config('nora.enabled')) {
            return response()->json(['message' => 'NORA sending is disabled (NORA_ENABLED). The NOC mailbox must be registered with Lumen SMCM first.'], 409);
        }
        if (! NoraComposer::handles($circuit)) {
            return response()->json(['message' => 'This circuit\'s carrier is not handled by NORA.'], 422);
        }
        $data = $request->validate([
            'kind' => ['required', Rule::in(NoraComposer::KINDS)],
            'impact' => ['nullable', Rule::in(NoraComposer::IMPACTS)],
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:8000'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $composed = $composer->compose($circuit, $data['kind'], $data['impact'] ?? null, $data['note'] ?? null);
        $subject = trim($data['subject'] ?? '') ?: $composed['subject'];
        $body = trim($data['body'] ?? '') ?: $composed['body'];
        // Symfony wants the addr-spec BARE and adds the angle brackets itself; handing
        // it "<id@host>" throws RfcComplianceException, which would have 500'd the very
        // first send the moment NORA_ENABLED was flipped on. Store the wire form (with
        // brackets) because that is how it comes back in NORA's In-Reply-To.
        try {
            $req = $sender->send($circuit, $data['kind'], $subject, $body, $composed['impact'], $request->user()?->name);
        } catch (\Throwable $e) {
            // Any failure, not only RuntimeException: a Graph connection or HTTP error used
            // to escape as a bare 500, and the dialog said "Server Error" with nothing in
            // the circuit's history to show the request never left.
            \Illuminate\Support\Facades\Log::warning('NORA send failed', ['circuit' => $circuit->id, 'kind' => $data['kind'], 'error' => $e->getMessage()]);

            // Only our own Graph messages are shown: they are written to be read and name
            // no server. A mail-transport error can carry the SMTP host and account, so it
            // stays in the log above.
            $ours = $e instanceof \RuntimeException && preg_match('/^(Graph |Not replying)/', $e->getMessage());

            return response()->json(['message' => $ours ? $e->getMessage() : 'Not sent to Lumen: the mail system refused it. The reason is in the server log.'], 502);
        }

        return response()->json($req, 201);
    }

    /** Every NORA email about this circuit, newest first. */
    public function history(Circuit $circuit): JsonResponse
    {
        // message_id and conversation_id stay server-side: they are what a mail would
        // need to quote to land in our thread.
        return response()->json(['data' => $circuit->noraRequests()
            ->with('replies:id,nora_request_id,from_address,authenticated,subject,received_at,ticket_number,body')
            ->limit(50)->get()->makeHidden(['message_id', 'conversation_id'])]);
    }

    /** Record the ticket number NORA replied with, against the request and the circuit. */
    public function recordTicket(Request $request, Circuit $circuit, NoraRequest $noraRequest): JsonResponse
    {
        abort_unless($noraRequest->circuit_id === $circuit->id, 404);
        $data = $request->validate(['ticket_number' => ['required', 'string', 'max:64']]);

        return response()->json((new NoraTicketRecorder)->record($noraRequest, $data['ticket_number'], $request->user()?->name));
    }

    /** Sign in to Graph and read the NOC inbox, without sending or storing anything. */
    public function graphCheck(GraphMailbox $graph): JsonResponse
    {
        if (! GraphMailbox::configured()) {
            return response()->json(['configured' => false, 'ok' => false, 'enabled' => (bool) config('nora.enabled'),
                'message' => 'Set NORA_GRAPH_TENANT_ID, NORA_GRAPH_CLIENT_ID, NORA_GRAPH_CLIENT_SECRET and NORA_FROM_ADDRESS.']);
        }
        try {
            $n = count($graph->inboxSince(now()->subDays(7)));

            return response()->json(['configured' => true, 'ok' => true, 'enabled' => (bool) config('nora.enabled'),
                'mailbox' => config('nora.from_address'), 'inbox_last_7_days' => $n]);
        } catch (\Throwable $e) {
            return response()->json(['configured' => true, 'ok' => false, 'enabled' => (bool) config('nora.enabled'),
                'message' => $e->getMessage()]);
        }
    }

    /**
     * The whole NORA conversation log: each request with what was sent and every reply
     * in full, plus Lumen mail that matched no request. The circuit view shows only what
     * the NOC needs; this is the record behind it.
     */
    public function mailbox(): JsonResponse
    {
        $requests = NoraRequest::with([
            'circuit:id,site_id,isp_name,circuit_id,status,isp_ticket',
            'circuit.site:id,name',
            'replies:id,nora_request_id,from_address,authenticated,subject,received_at,ticket_number,body',
        ])->latest('sent_at')->limit(100)->get();

        // Mail that answers no request of ours. Most of it is Lumen's own notices about a
        // circuit Nodus identified; those carry the circuit, so the page can show them as
        // notices and keep "unmatched" for mail it could not place.
        $unmatched = NoraReply::with(['circuit:id,site_id,isp_name,circuit_id,status,isp_ticket', 'circuit.site:id,name'])
            ->whereNull('nora_request_id')->latest('received_at')->limit(50)
            ->get(['id', 'circuit_id', 'from_address', 'authenticated', 'subject', 'received_at', 'ticket_number', 'body']);

        // The status block Lumen wrote, read out of each reply for the reading pane.
        // Shown on any reply; the pane labels unverified mail as such.
        $withStatus = fn ($r) => $r->setAttribute('lumen_status', \App\Services\Lumen\NoraStatusParser::parse((string) $r->body));
        $requests->each(fn ($q) => $q->replies->each($withStatus));
        $unmatched->each($withStatus);

        return response()->json([
            'status' => [
                'configured' => GraphMailbox::configured(),
                'enabled' => (bool) config('nora.enabled'),
                'mailbox' => config('nora.from_address'),
                'nora_address' => config('nora.address'),
                'last_read_through' => Cache::get(NoraInboxReader::WATERMARK),
                // What actually happened, not what is configured.
                'read_ok_at' => Cache::get(NoraInboxReader::READ_OK_AT),
                'read_error' => Cache::get(NoraInboxReader::READ_ERROR),
                'poll_seconds' => (int) config('nora.poll_seconds'),
                'last_send' => Cache::get(\App\Services\Lumen\NoraSender::LAST_SEND),
            ],
            'requests' => $requests,
            'unmatched' => $unmatched,
        ]);
    }
}
