<?php

namespace App\Services\Lumen;

use App\Models\NoraReply;
use App\Support\Roles;

/**
 * The newest status Lumen reported for each ticket, from NORA replies.
 *
 * Verified Lumen mail only (DMARC + compauth pass, see NoraInboxReader::fromLumen).
 * Anyone can write a ticket number and "Current Status: Resolved" into an email, and
 * this text sits next to the ticket where the NOC decides whether to chase the carrier.
 */
class NoraTicketStatus
{
    /** Tickets are compared by their digits, so "#35903659" and "LUMEN-35903659" match. */
    public static function key(?string $ticket): ?string
    {
        $d = preg_replace('/\D/', '', (string) $ticket);

        return strlen($d) >= 6 ? $d : null;
    }

    /**
     * @param  iterable<?string>  $tickets
     * @return array<string, array<string, mixed>> ticket key => status
     */
    public static function forTickets(iterable $tickets): array
    {
        $keys = collect($tickets)->map(fn ($t) => self::key($t))->filter()->unique()->values();
        if ($keys->isEmpty()) {
            return [];
        }

        $replies = NoraReply::where('authenticated', true)->whereIn('ticket_number', $keys)
            ->orderByDesc('received_at')->orderByDesc('id')->limit(300)
            ->get(['id', 'nora_request_id', 'ticket_number', 'received_at', 'body']);

        $out = [];
        foreach ($replies as $r) {
            $k = self::key($r->ticket_number);
            if (! $k || isset($out[$k])) {
                continue;
            }
            $parsed = NoraStatusParser::parse((string) $r->body);
            if ($parsed) {
                $out[$k] = $parsed + [
                    'ticket' => $r->ticket_number,
                    'reported_at' => optional($r->received_at)->toIso8601String(),
                    'reply_id' => $r->id,
                ];
            }
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $map */
    public static function lookup(array $map, ?string $ticket): ?array
    {
        $k = self::key($ticket);
        $status = $k ? ($map[$k] ?? null) : null;
        // The words of the carrier's mail are for Help Desk and up, like the mail
        // itself. Below that a reader gets where the ticket stands, not what was written.
        if ($status !== null && ! self::mayReadMail()) {
            unset($status['activity'], $status['next_action']);
        }

        return $status;
    }

    /** May the signed-in reader see text taken from carrier mail? Background work has no reader and keeps it. */
    public static function mayReadMail(): bool
    {
        $user = auth()->user();

        return $user === null || Roles::rank($user->role) >= Roles::rank('helpdesk');
    }
}
