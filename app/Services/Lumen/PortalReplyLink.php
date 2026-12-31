<?php

namespace App\Services\Lumen;

use App\Models\NoraReply;

/**
 * The "Click here and hit Send to reply" link in a Lumen ticket update.
 *
 * Those updates come from a no-reply address; Lumen reads an answer only when it is
 * sent to the address in that link, under the subject the link carries. This reads
 * the link out of an email we verified came from Lumen, and accepts the address
 * only when it is on our own short list, so a forged email cannot make Nodus send
 * mail anywhere else.
 */
class PortalReplyLink
{
    /** @return array{to: string, subject: string, preface: string}|null */
    public static function from(?NoraReply $reply): ?array
    {
        if (! $reply || ! $reply->authenticated || ! is_string($reply->body)) {
            return null;
        }
        if (! preg_match('/<mailto:([^?>\s]{3,120})\?([^>]{1,4000})>/i', $reply->body, $m)) {
            return null;
        }
        $to = strtolower(rawurldecode($m[1]));
        $allowed = array_filter(array_map(fn ($a) => strtolower(trim($a)), explode(',', (string) config('nora.portal_reply_to'))));
        if (! in_array($to, $allowed, true)) {
            return null;
        }
        parse_str(str_replace('&amp;', '&', $m[2]), $q);
        $clean = fn ($v) => trim((string) preg_replace('/[^\P{C}\n]+/u', ' ', is_string($v) ? $v : ''));
        $subject = str_replace("\n", ' ', $clean($q['subject'] ?? ''));
        if (! preg_match('/Lumen Ticket #:\s*\d{5,12}\b/i', $subject)) {
            return null;
        }

        return ['to' => $to, 'subject' => mb_substr($subject, 0, 200), 'preface' => mb_substr($clean($q['body'] ?? ''), 0, 600)];
    }
}
