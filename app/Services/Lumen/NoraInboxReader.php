<?php

namespace App\Services\Lumen;

use App\Models\Circuit;
use App\Models\IncidentTicket;
use App\Models\NoraReply;
use App\Models\NoraRequest;
use App\Models\TroubleshootingNote;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Reads NORA's replies from the NOC mailbox and ties each one to the request it
 * answers: by Graph conversation id first, then by our Message-ID quoted in its
 * In-Reply-To / References headers.
 *
 * Only mail that answers one of our requests, or comes from lumen.com, is kept. The
 * mailbox is shared with people, and the rest of it is none of Nodus's business.
 * Nothing is marked read or moved: the NOC still reads the same mail in Outlook.
 *
 * A ticket number found in the reply to an open_ticket request is recorded on the
 * circuit, but only when the mail is provably from Lumen: a lumen.com sender whose
 * DMARC check passed in Exchange's Authentication-Results. Anyone can put a From
 * header on a mail, and a forged "reply" in the right thread would otherwise write a
 * ticket number of the sender's choosing onto a circuit. Anything less is kept on the
 * reply for a human to read and enter. Replies to other requests (status, open
 * tickets...) can name several tickets, so those are never applied automatically.
 */
class NoraInboxReader
{
    public const WATERMARK = 'nora:inbox:watermark';

    /**
     * When Graph last answered an inbox read, and the last read it refused. The
     * mailbox page shows these instead of "credentials are filled in", which stayed
     * green through an expired secret or a revoked mailbox permission.
     */
    public const READ_OK_AT = 'nora:inbox:read_ok_at';

    public const READ_ERROR = 'nora:inbox:read_error';

    /** Re-read a little behind the watermark; duplicates are dropped by message id. */
    private const OVERLAP_MINUTES = 10;

    public function __construct(private GraphMailbox $mailbox) {}

    /** @return int replies stored this pass */
    public function poll(): int
    {
        $since = Carbon::parse(Cache::get(self::WATERMARK, now()->subDays(2)->toIso8601String()))
            ->subMinutes(self::OVERLAP_MINUTES);
        $stored = 0;
        $latest = null;

        try {
            $messages = $this->mailbox->inboxSince($since);
        } catch (\Throwable $e) {
            Cache::forever(self::READ_ERROR, ['at' => now()->toIso8601String(), 'message' => Str::limit($e->getMessage(), 300)]);

            throw $e;
        }
        Cache::forever(self::READ_OK_AT, now()->toIso8601String());

        foreach ($messages as $m) {
            $latest = $m['receivedDateTime'] ?? $latest;
            // One mail that cannot be stored must not stop the ones behind it. It used to:
            // the exception ended the pass before the bookmark moved, so every later pass
            // failed on the same mail and no Lumen reply was read again. A failed mail is
            // retried while it is inside the overlap window, then left behind.
            try {
                if ($this->ingest($m)) {
                    $stored++;
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('NORA inbox: one message could not be read, skipped', [
                    'received' => $m['receivedDateTime'] ?? null, 'error' => Str::limit($e->getMessage(), 200)]);
            }
        }
        if ($latest) {
            try {
                Cache::forever(self::WATERMARK, Carbon::parse($latest)->toIso8601String());
            } catch (\Throwable $e) {
                // an unreadable date on the last mail: keep the old bookmark
            }
        }
        $this->catchUp();

        return $stored;
    }

    /** @param array<string, mixed> $m one Graph message */
    public function ingest(array $m): ?NoraReply
    {
        $mid = (string) ($m['internetMessageId'] ?? '');
        // Longer than the column: no real mail system writes one, and it cannot be stored.
        if ($mid === '' || strlen($mid) > 255 || NoraReply::where('internet_message_id', $mid)->exists()) {
            return null;
        }
        $from = strtolower((string) data_get($m, 'from.emailAddress.address', ''));
        if ($from === strtolower((string) config('nora.from_address'))) {
            return null;   // our own message, not a reply
        }

        $req = $this->match($m);
        if (! $req && ! Str::endsWith($from, '@lumen.com')) {
            return null;
        }

        // The body is fetched only now, for mail that passed the gate above: the inbox
        // listing no longer carries bodies, so a flood of large mail from anyone cannot
        // exhaust the reader. Cut to what is kept (by bytes: the column is 64 KB) before
        // any pattern runs over it.
        $body = array_key_exists('body', $m)
            ? (string) data_get($m, 'body.content', '')
            : $this->mailbox->bodyOf((string) ($m['id'] ?? ''));
        $body = mb_strcut(Str::limit(trim($body), 20000, ''), 0, 60000);
        $ticket = $this->ticketIn((string) ($m['subject'] ?? '').' '.$body, $req);
        // Proof of who wrote a mail is not proof it was written to us. A genuine Lumen
        // mail meant for another customer can be re-sent here unchanged and still pass
        // the sender checks. Outside our own threads it is acted on only when this
        // mailbox is among its To/Cc recipients; otherwise it is kept, unverified.
        $authenticated = $this->fromLumen($m) && ($req !== null || $this->addressedToUs($m));
        if (! $authenticated && $this->fromLumen($m)) {
            // Genuine Lumen mail that reached us by Bcc or an unlisted alias lands here.
            Log::warning('NORA: Lumen mail kept unverified, this mailbox is not among its To/Cc recipients. If it arrives through a distribution list, add that address to NORA_RECIPIENT_ALIASES.', ['message_id' => $mid]);
        }

        $reply = NoraReply::create([
            'nora_request_id' => $req?->id,
            'internet_message_id' => $mid,
            'conversation_id' => $m['conversationId'] ?? null,
            'from_address' => $from ?: null,
            'authenticated' => $authenticated,
            'subject' => Str::limit((string) ($m['subject'] ?? ''), 250, ''),
            'received_at' => Carbon::parse($m['receivedDateTime'] ?? now()),
            'ticket_number' => $ticket,
            'body' => $body,
        ]);

        if ($authenticated) {
            // Only verified Lumen mail marks the request answered. Unverified mail in the
            // thread is kept for the record and changes nothing.
            if ($req) {
                $req->update(['replied_at' => $req->replied_at ?? $reply->received_at, 'reply_excerpt' => Str::limit($body, 2000)]);
            }
            $this->applyTicket($req, (string) ($m['subject'] ?? '').' '.$body, $ticket);
            $this->followUp($reply, $req, (string) ($m['subject'] ?? '').' '.$body, $ticket);
        }

        return $reply;
    }

    /**
     * Put a Lumen ticket number on the circuit it belongs to, from verified Lumen mail.
     *
     * The reply to our "open ticket" request is the clear case. Beyond it, Lumen's own
     * mail (a ticket opened by phone or in the portal, a reply to a status request)
     * fills the circuit's ISP ticket only when all of these hold: the circuit is
     * identified (our thread, its circuit ID, or our master ticket number), it is in
     * an outage, it has no ISP ticket yet, and the mail names exactly one ticket. A
     * mail listing several tickets is for a person to read, never to guess from.
     */
    private function applyTicket(?NoraRequest $req, string $text, ?string $first): void
    {
        if ($req && $first && $req->kind === 'open_ticket' && ! $req->ticket_number) {
            $onFile = (string) $req->circuit?->isp_ticket;
            if ($onFile !== '' && $onFile !== $first) {
                // The circuit already carries a different ticket. Lumen's answer to our
                // own request is the newer fact, so it is recorded, but the swap must
                // not go unseen: the timeline names both numbers.
                TroubleshootingNote::create([
                    'site_id' => $req->circuit->site_id,
                    'circuit_id' => $req->circuit->id,
                    'user_id' => null,
                    'author_name' => 'Nodus',
                    'body' => "Lumen answered the ticket request with ticket {$first}. This circuit already had ISP ticket {$onFile}, which {$first} now replaces. Put {$onFile} back if that was wrong.",
                ]);
            }
            (new NoraTicketRecorder)->record($req, $first, 'NORA reply');

            return;
        }

        $circuit = $req?->circuit ?? $this->circuitNamedIn($text);
        if (! $circuit || filled($circuit->isp_ticket) || ! $this->inOutage($circuit)) {
            return;
        }
        $tickets = $this->ticketsIn($text, $circuit->circuit_id);
        if (count($tickets) !== 1) {
            return;
        }

        (new NoraTicketRecorder)->recordForCircuit($circuit, $tickets[0], 'Lumen email', 'Taken from Lumen email', $req);
    }

    /**
     * Verified Lumen mail about one of our circuits: put it on the circuit's timeline,
     * raise tasks for what Lumen asks us to do, answer what can be answered. A failure
     * here must never cost the reply itself, which is already stored.
     */
    private function followUp(NoraReply $reply, ?NoraRequest $req, string $text, ?string $ticket, bool $mayAnswer = true): void
    {
        // Marked first: a reply that makes follow-up throw must not be retried every poll.
        $reply->forceFill(['followed_up_at' => now()])->save();
        try {
            $circuit = $this->circuitFor($req, $text, $ticket);
            if ($circuit) {
                // Kept on the mail itself, so a notice Lumen sent on its own is shown with its circuit.
                $reply->forceFill(['circuit_id' => $circuit->id])->save();
                app(NoraFollowUp::class)->handle($reply, $circuit, $mayAnswer);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('NORA follow-up failed', ['reply' => $reply->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Verified Lumen mail from the last 12 hours that was never acted on — it arrived
     * before follow-up existed, or while it was broken. It goes on the timeline and
     * raises tasks like a new reply, but never makes Nodus email Lumen on its own:
     * an information request this old gets a draft for a person instead.
     */
    private function catchUp(): void
    {
        NoraReply::with('request.circuit')
            ->where('authenticated', true)
            ->whereNull('followed_up_at')
            ->where('received_at', '>=', now()->subHours(12))
            ->oldest('received_at')
            ->limit(20)
            ->get()
            ->each(fn (NoraReply $r) => $this->followUp($r, $r->request, $r->subject.' '.$r->body, $r->ticket_number, false));
    }

    /** The one circuit a Lumen mail is about: our thread, what it names, or its ticket number. */
    public function circuitFor(?NoraRequest $req, string $text, ?string $ticket): ?Circuit
    {
        $circuit = $req?->circuit ?? $this->circuitNamedIn($text);
        if (! $circuit && $ticket) {
            $byTicket = Circuit::where('isp_ticket', $ticket)->get();
            $circuit = $byTicket->count() === 1 ? $byTicket->first() : null;
        }

        return $circuit;
    }

    /** The one circuit a mail names, by our master ticket or by its circuit ID. */
    private function circuitNamedIn(string $text): ?Circuit
    {
        if (preg_match_all('/\bMSTK\d{8}\b/', $text, $m)) {
            $ids = IncidentTicket::whereIn('master_ticket_number', array_unique($m[0]))->whereNull('closed_at')->pluck('circuit_id')->unique();
            if ($ids->count() === 1) {
                return Circuit::find($ids->first());
            }
        }

        $named = Circuit::where('monitoring_enabled', true)->whereNotNull('circuit_id')->get()
            ->filter(fn (Circuit $c) => NoraComposer::handles($c) && strlen($c->circuit_id) >= 6
                && preg_match('/(?<![\w.\/-])'.preg_quote($c->circuit_id, '/').'(?![\w\/-])/i', $text) === 1);

        return $named->count() === 1 ? $named->first() : null;
    }

    private function inOutage(Circuit $circuit): bool
    {
        return $circuit->status === 'down' || $circuit->alerts()->whereNull('ended_at')->exists();
    }

    /**
     * A lumen.com sender that Exchange authenticated.
     *
     * Only the TOPMOST Authentication-Results header counts: Exchange Online prepends
     * its own verdict when the mail arrives, above anything the sender wrote. A forged
     * mail can carry its own "dmarc=pass" header further down, so taking any header
     * that says pass would let the sender vouch for itself. The verdict must show both
     * DMARC and Microsoft's composite authentication passing for lumen.com exactly.
     *
     * @param  array<string, mixed>  $m
     */
    public function fromLumen(array $m): bool
    {
        $from = strtolower((string) data_get($m, 'from.emailAddress.address', ''));
        if (! Str::endsWith($from, '@lumen.com')) {
            return false;
        }
        // When the NOC has listed the exact Lumen senders it deals with, only those
        // count: lumen.com is a large company, and any mailbox in it is not NORA.
        $trusted = array_filter(array_map(fn ($a) => strtolower(trim((string) $a)), (array) config('nora.trusted_senders', [])));
        if ($trusted !== [] && ! in_array($from, $trusted, true)) {
            return false;
        }

        $verdict = collect($m['internetMessageHeaders'] ?? [])
            ->first(fn ($h) => strtolower($h['name'] ?? '') === 'authentication-results');
        $v = (string) ($verdict['value'] ?? '');

        return (bool) preg_match('/\bdmarc=pass\b[^;]*\bheader\.from=lumen\.com(?=[\s;]|$)/i', $v)
            && (bool) preg_match('/\bcompauth=pass\b/i', $v);
    }

    /**
     * Was this mail sent to the NOC mailbox? True when our address, or one of the
     * aliases listed in config, is among its To or Cc recipients. A mail that shows
     * no recipients proves nothing, so it does not count.
     *
     * @param  array<string, mixed>  $m
     */
    public function addressedToUs(array $m): bool
    {
        $ours = array_filter(array_map(fn ($a) => strtolower(trim((string) $a)),
            [config('nora.from_address'), ...(array) config('nora.recipient_aliases', [])]));
        if ($ours === []) {
            return false;
        }

        return collect([...(array) ($m['toRecipients'] ?? []), ...(array) ($m['ccRecipients'] ?? [])])
            ->contains(fn ($r) => in_array(strtolower(trim((string) data_get($r, 'emailAddress.address', ''))), $ours, true));
    }

    /** @param array<string, mixed> $m */
    private function match(array $m): ?NoraRequest
    {
        if (! empty($m['conversationId'])) {
            $req = NoraRequest::where('conversation_id', $m['conversationId'])->latest('sent_at')->first();
            if ($req) {
                return $req;
            }
        }

        $refs = collect($m['internetMessageHeaders'] ?? [])
            ->filter(fn ($h) => in_array(strtolower($h['name'] ?? ''), ['in-reply-to', 'references'], true))
            ->pluck('value')->implode(' ');
        preg_match_all('/<[^>\s]+>/', $refs, $ids);

        return $ids[0] ? NoraRequest::whereIn('message_id', $ids[0])->latest('sent_at')->first() : null;
    }

    /**
     * The ticket number in a reply. It must be labelled as a ticket, because the same
     * mail quotes the circuit id (9 digits) and the account number.
     */
    public function ticketIn(string $text, ?NoraRequest $req = null): ?string
    {
        return $this->ticketsIn($text, $req?->circuit?->circuit_id)[0] ?? null;
    }

    /** @return list<string> every distinct labelled ticket number, the circuit id excluded */
    public function ticketsIn(string $text, ?string $circuitId = null): array
    {
        // Possessive quantifiers: each part is read once and never re-tried. The plain
        // form re-split a long run of spaces after "ticket" in every possible way, hit
        // the engine's backtrack limit and returned false, which read as "no ticket".
        $found = preg_match_all('/\b(?:ticket|case)\s*+(?:number|num|no\.?|id|#)?+\s*+(?:is|:|#|-)?+\s*+#?+\s*+(\d{7,10})\b/i', $text, $m);
        if ($found === false) {
            \Illuminate\Support\Facades\Log::warning('NORA inbox: the ticket number search failed on a mail, read it by hand', ['error' => preg_last_error_msg()]);

            return [];
        }
        if ($found === 0) {
            return [];
        }

        return array_values(array_unique(array_filter($m[1], fn ($n) => $n !== $circuitId)));
    }
}
