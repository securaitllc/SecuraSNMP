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
 * A second NORA layout says "Status: Field" with separate "Priority:", "Severity:" and
 * "Assigned Technician:" lines and a "Current Activity" section. Lumen's portal also
 * mails "an update has been recorded on Lumen ticket N" notices (ticketing_noreply@):
 * those yield status "Portal update" with the update text as the activity.
 *
 * Only what Lumen wrote is returned, never a guess: a mail without a status line (or a
 * portal update) is not a status reply and yields null. Quoted history below the reply is cut
 * off first, so an old status quoted back can never read as the new one.
 */
class NoraStatusParser
{
    private const HEADINGS = 'Latest Activity|Recent Activity|Current Activity|Background|Next Actions?|Next Steps?|Additional Information|Notes?';


    /** @return array{status: string, stage: string, escalation: ?string, team: ?string, activity: ?string, next_action: ?string}|null */
    public static function parse(string $body): ?array
    {
        $text = NoraText::clean($body);

        if (preg_match('/update has been recorded on Lumen ticket/i', $text)) {
            return self::portalUpdate($text);
        }

        $status = self::field($text, 'Current Status|Ticket Status|Status');
        if ($status === null) {
            return null;
        }
        // "Status: Field" + "Priority: Out-of-Service" + "Severity: Urgent" reads like
        // the first layout's "Field — Open (Out-of-Service, Urgent)".
        $qual = array_filter([self::field($text, 'Priority'), self::field($text, 'Severity')]);
        if (! str_contains($status, '(') && $qual) {
            $status .= ' ('.implode(', ', $qual).')';
        }

        return [
            'status' => $status,
            'stage' => self::stage($status),
            'escalation' => self::field($text, 'Escalation Level|Escalation'),
            'team' => self::field($text, 'Assigned Team|Working Group|Team') ?? self::field($text, 'Assigned Technician|Technician'),
            'activity' => self::section($text, 'Latest Activity|Recent Activity|Current Activity'),
            'next_action' => self::section($text, 'Next Actions?|Next Steps?'),
        ];
    }

    /**
     * A portal notice: only its NEWEST note, the text between "…reply to this email."
     * and Lumen's progress tracker. The notice repeats the whole Notes History below
     * (NoraText cuts it), and an old ask quoted there is not a new one.
     *
     *   Escalation requested to: Level 2 / Requestor Name: … / …
     *   ✔ Creation ✔ Analysis 3 Repair 4 Validation 5 Auto Close 6 Closed
     *   Next update by: 2026-12-14 18:25 GMT
     *
     * Status = the tracker's current step (the first one not ticked), in Lumen's word.
     */
    private static function portalUpdate(string $text): ?array
    {
        if (preg_match('/^.*reply to this e-?mail\.?[ \t]*$/im', $text, $m, PREG_OFFSET_CAPTURE)) {
            $text = substr($text, $m[0][1] + strlen($m[0][0]));
        } elseif (preg_match('/update has been recorded on Lumen ticket[^\n]*/i', $text, $m, PREG_OFFSET_CAPTURE)) {
            $text = substr($text, $m[0][1] + strlen($m[0][0]));
        }

        $step = null;
        $resolved = false;
        if (preg_match('/^.*✔.*$/mu', $text, $t, PREG_OFFSET_CAPTURE)) {
            $line = trim(preg_replace('/\s+/u', ' ', $t[0][0]));
            if (preg_match_all('/(✔|\d+) (.+?)(?= (?:✔|\d+) |$)/u', $line, $steps, PREG_SET_ORDER)) {
                foreach ($steps as $st) {
                    if ($st[1] !== '✔') {
                        $step = trim($st[2]);
                        break;
                    }
                }
                $step ??= trim(end($steps)[2]);   // every step ticked: the last one
                $resolved = (bool) preg_match('/^(validation|auto close|closed)$/i', $step);
            }
        }
        $next = self::field($text, 'Next update by');
        $escalation = self::field($text, 'Escalation requested to');

        // The note itself: above the tracker, without Lumen's sign-off.
        $note = isset($t) && $t ? substr($text, 0, $t[0][1]) : $text;
        $stop = '/^[ \t]*(Thank you|Thanks|Regards|Sincerely|If you have any questions|Please do not reply|Next update by|This (?:e-?mail|message|notification) (?:was|is|has)|Ticket (?:Number|Details|Summary)|Lumen Ticket #)/im';
        if (preg_match($stop, $note, $sm, PREG_OFFSET_CAPTURE)) {
            $note = substr($note, 0, $sm[0][1]);
        }
        if ($escalation !== null) {
            $by = self::field($note, 'Requestor Name');
            $note = "Escalation to {$escalation} requested".($by ? " by {$by}" : '').'.';
        }
        $note = trim(preg_replace(['/[ \t]+/', "/\n{3,}/"], [' ', "\n\n"], $note));
        if ($note === '' && $step === null) {
            return null;
        }

        return [
            'status' => $step ?? 'Portal update',
            // "Resolved" comes from the tracker only. A note is free prose, and "has not been
            // restored" or "once the repair is complete" contain the same words.
            'stage' => $resolved ? 'resolved' : (self::stage($note) === 'field' ? 'field' : 'open'),
            'escalation' => $escalation,
            'team' => null,
            'activity' => $note === '' ? null : Str::limit($note, 1000, '…'),
            'next_action' => $next ? "Lumen's next update due {$next}" : null,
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
        $stop = '/^[ \t]*((?:'.self::HEADINGS.')[ \t]*:?[ \t]*$|If you have any|Thank you|Thanks\b|Regards|Sincerely)/im';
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
