<?php

namespace App\Services\Lumen;

/**
 * Lumen's "Potential Trouble Detected" notice (ticketing_noreply@lumen.com).
 *
 * Lumen's own monitoring saw something on the service and opened a POTENTIAL ticket.
 * Nothing is being worked: it closes by itself after 72 hours unless we convert it to
 * a customer trouble ticket in the Lumen portal. The notice is not a question. Its
 * line "When converting the ticket, please provide a local contact and access hours"
 * describes the portal form, and "Direct email replies to this email are not
 * monitored" means an emailed answer reaches nobody (ticket 35969706, 2026-12-24,
 * was read as an information request and a reply was drafted).
 */
class LumenPotentialTrouble
{
    public static function matches(string $text): bool
    {
        return (bool) preg_match('/\bPotential Trouble (?:has been )?detected\b/i', $text);
    }

    /**
     * @return array{issue: ?string, detected: ?string, link: ?string}
     */
    public static function parse(string $body): array
    {
        // Lumen's mail has CRLF line ends: the value stops before the \r.
        $field = function (string $label) use ($body): ?string {
            return preg_match('/^[ \t>]*'.preg_quote($label, '/').':[ \t]*(\S[^\r\n]*?)[ \t]*\r?$/mi', $body, $m) ? trim($m[1]) : null;
        };

        // Only Lumen's own portal: the link is shown to an operator as a place to sign in.
        $link = preg_match('~https://connect\.lumen\.com/[^\s<>"\')]+~i', $body, $m) ? $m[0] : null;

        return ['issue' => $field('Issue'), 'detected' => $field('Time Detected'), 'link' => $link];
    }
}
