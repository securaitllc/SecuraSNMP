<?php

namespace App\Services\Lumen;

use App\Mail\NoraRequestMail;
use App\Models\Circuit;
use App\Models\NoraReply;
use App\Models\NoraRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Sends one NORA email and records it. One path for the NOC clicking Send and for
 * the automatic status check, so both are matched to replies the same way.
 */
class NoraSender
{
    /** The last send's outcome, for the mailbox page: {at, ok, error?}. */
    public const LAST_SEND = 'nora:send:last';

    public function __construct(private GraphMailbox $graph) {}

    /**
     * @param  NoraReply|null  $inReplyTo  answer IN THE THREAD of this Lumen email (Graph only)
     *
     * @throws \RuntimeException when Graph refuses the send
     */
    public function send(Circuit $circuit, string $kind, string $subject, string $body, string $impact, ?string $sentBy, ?NoraReply $inReplyTo = null, ?string $to = null): NoraRequest
    {
        $to ??= (string) config('nora.address');
        // Symfony wants the addr-spec BARE and adds the angle brackets itself; handing
        // it "<id@host>" throws RfcComplianceException, which would have 500'd the very
        // first send the moment NORA_ENABLED was flipped on. Store the wire form (with
        // brackets) because that is how it comes back in NORA's In-Reply-To.
        $addrSpec = 'nodus-'.Str::uuid().'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'nodus.local');
        $messageId = '<'.$addrSpec.'>';

        // Through Microsoft Graph when the NOC mailbox is configured: the draft hands
        // back its own Message-ID and conversation id, which is how the inbox reader
        // matches NORA's reply. Otherwise the Laravel mailer, with our Message-ID.
        $conversationId = null;
        if (GraphMailbox::configured()) {
            try {
                $sent = $inReplyTo && filled($inReplyTo->internet_message_id)
                    ? $this->graph->reply($inReplyTo->internet_message_id, $body, $to)
                    : $this->graph->send($to, $subject, $body);
            } catch (\Throwable $e) {
                Cache::forever(self::LAST_SEND, ['at' => now()->toIso8601String(), 'ok' => false, 'error' => Str::limit($e->getMessage(), 300)]);

                throw $e;
            }
            Cache::forever(self::LAST_SEND, ['at' => now()->toIso8601String(), 'ok' => true]);
            $messageId = $sent['internet_message_id'] ?: $messageId;
            $conversationId = $sent['conversation_id'];
        } else {
            Mail::to($to)->send(new NoraRequestMail($subject, $body, $addrSpec));
        }

        $openTicket = $circuit->ispTickets()->whereNull('closed_at')->latest('opened_at')->first();

        return NoraRequest::create([
            'circuit_id' => $circuit->id,
            'circuit_isp_ticket_id' => $openTicket?->id,
            'kind' => $kind,
            'message_id' => $messageId,
            'conversation_id' => $conversationId,
            'subject' => $subject,
            'body' => $body,
            'impact' => $impact,
            'sent_by' => $sentBy,
            'sent_at' => now(),
        ]);
    }
}
