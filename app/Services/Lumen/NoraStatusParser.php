<?php

namespace App\Services\Lumen;

use Illuminate\Support\Str;

/**
 * Reads the status block out of a Lumen NORA reply.
 *
 * NORA answers a status (or escalation) request with labelled lines and two short
 * sections, for example:
 *
 *   Current Status: Field — Open (Out-of-Service, Urgent)
 *   Escalation Level: Level 1
 *   Assigned Team: NA - Ethernet Access
 *   Latest Activity
 *   <paragraphs>
 *   Next Action
 *   <paragraphs>
 *
 * Only what Lumen wrote is returned, never a guess: a mail without a "Current Status"
 * line is not a status reply and yields null. Quoted history below the reply is cut
 * off first, so an old status quoted back can never read as the new one.
 */
class NoraStatusParser
{
    private const HEADINGS = 'Latest Activity|Recent Activity|Next Actions?|Next Steps?|Additional Information|Notes?';

    private const QUOTE = '/^\s*(>|-{2,}\s*Original Message|_{5,}|From:\s|On .+wrote:\s*$)/im';

    /** @return array{status: string, stage: string, escalation: ?string, team: ?string, activity: ?string, next_action: ?string}|null */
    public static function parse(string $body): ?array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $body);
        if (preg_match(self::QUOTE, $text, $m, PREG_OFFSET_CAPTURE) && $m[0][1] > 0) {
            $text = substr($text, 0, $m[0][1]);
        }
        // Markdown-ish emphasis that survives Graph's text conversion.
        $text = preg_replace('/\*{1,2}([^*\n]+)\*{1,2}/', '$1', $text);

        $status = self::field($text, 'Current Status|Ticket Status|Status');
        if ($status === null) {
            return null;
        }

        return [
            'status' => $status,
            'stage' => self::stage($status),
            'escalation' => self::field($text, 'Escalation Level|Escalation'),
            'team' => self::field($text, 'Assigned Team|Working Group|Team'),
            'activity' => self::section($text, 'Latest Activity|Recent Activity'),
            'next_action' => self::section($text, 'Next Actions?|Next Steps?'),
        ];
    }

    /** A labelled one-line value: "Label: value". */
    private static function field(string $text, string $labels): ?string
    {
        if (! preg_match('/^[ \t]*(?:'.$labels.')[ \t]*:[ \t]*(\S.*)$/im', $text, $m)) {
            return null;
        }

        return Str::limit(trim($m[1]), 200, '…');
    }

    /** The paragraphs under a heading line, up to the next heading or the sign-off. */
    private static function section(string $text, string $heading): ?string
    {
        if (! preg_match('/^[ \t]*(?:'.$heading.')[ \t]*:?[ \t]*$/im', $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $rest = substr($text, $m[0][1] + strlen($m[0][0]));
        $stop = '/^[ \t]*((?:'.self::HEADINGS.')[ \t]*:?[ \t]*$|If you have any questions|Thank you|Regards|Sincerely)/im';
        if (preg_match($stop, $rest, $s, PREG_OFFSET_CAPTURE)) {
            $rest = substr($rest, 0, $s[0][1]);
        }
        $rest = trim(preg_replace("/\n{3,}/", "\n\n", $rest));

        return $rest === '' ? null : Str::limit($rest, 1500, '…');
    }

    /**
     * A coarse stage for colour only; the status text itself is always shown.
     * resolved = Lumen says it is fixed or closed; field = a technician is on it.
     */
    private static function stage(string $status): string
    {
        $s = strtolower($status);

        return match (true) {
            (bool) preg_match('/\b(resolved|restored|closed|cleared|complete[d]?)\b/', $s) => 'resolved',
            (bool) preg_match('/\b(field|dispatch(ed)?|technician|on[- ]site)\b/', $s) => 'field',
            default => 'open',
        };
    }
}
