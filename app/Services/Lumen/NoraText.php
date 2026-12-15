<?php

namespace App\Services\Lumen;

/**
 * What Lumen actually wrote in a reply, without what wraps it.
 *
 * Cut: our own request quoted back below a rule or "From:" line, and NORA's feedback
 * footer ("Thanks for checking on ticket … How did I do? … Tap a rating below"). Its
 * mailto links carry text like "body=Share comments…", which read as Lumen asking us
 * to share information (2026-12-14). A portal notice repeats the ticket's whole Notes
 * History below its newest note, so Lumen's Dec 11 "Please check the RAD onsite for
 * power" came back as a new ask in every notice: cut there too. Links are dropped, and
 * so is markdown emphasis.
 */
class NoraText
{
    private const CUT = '/^\s*(>|-{2,}\s*Original Message|_{5,}|From:\s|On .+wrote:\s*$|How did I do\?|Tap a rating below|Thanks for (?:checking|requesting)\b.*\btoday\.?\s*$|Notes History:|This notification is sent from an unmonitored|Need help fast\?)/im';

    public static function clean(string $body): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $body);
        if (preg_match(self::CUT, $text, $m, PREG_OFFSET_CAPTURE) && $m[0][1] > 0) {
            $text = substr($text, 0, $m[0][1]);
        }
        $text = preg_replace('/<(?:mailto:|tel:|https?:)[^>]*>/i', '', $text);
        $text = preg_replace('/\*{1,2}([^*\n]+)\*{1,2}/', '$1', $text);

        return rtrim($text);
    }
}
