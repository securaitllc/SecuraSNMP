<?php

namespace App\Services\Lumen;

/**
 * Reads what a Lumen NORA reply asks OF US.
 *
 * Two kinds of ask:
 *   - information Lumen wants (site address, site contact, account number, access hours)
 *   - work someone on our side has to do (reboot the modem, check power, give the
 *     technician access, confirm the service is back)
 *
 * Deterministic rules, no language model: the mail is from outside, and what it says
 * decides whether Nodus emails the carrier back on its own. Only sentences that are
 * addressed to us count — a request cue ("please", "can you", "we need you to") must be
 * in the same sentence. What Lumen says it will do itself ("the Lumen team is
 * coordinating", "a LEC referral is needed") is not a task for us, and the closing
 * boilerplate ("If you have any questions ... reply to this email") is skipped.
 */
class NoraReplyAnalyzer
{
    /** Facts Nodus has on record and may send without a person. */
    public const ANSWERABLE = ['address', 'contact', 'account', 'circuit'];

    public const TASK_TITLES = [
        'reboot_cpe' => 'Reboot the modem / CPE',
        'confirm_power' => 'Check power and lights on the equipment',
        'site_access' => 'Arrange site access for the Lumen technician',
        'test_confirm' => 'Test the service and confirm to Lumen',
        'provide_info' => 'Send Lumen the information it asked for',
        'potential_trouble' => 'Lumen detected a possible problem: confirm or let it expire',
        'review' => 'Lumen asked for something — read and act',
    ];

    private const CUE = '/\b(please|kindly|can you|could you|would you|will you|we (?:will |would )?need (?:you|the customer|someone|a contact|an? (?:on[- ]?site|local))|need (?:you|the customer|someone) to|we require|requires? (?:a |an )?(?:customer|site|local|on[- ]?site)|let us know|provide us|reply with|confirm (?:if|whether|that|the)|at your (?:end|site)|on your (?:end|side))\b/i';

    private const BOILERPLATE = '/^(if you have any questions|thank you|thanks|regards|sincerely|best regards|you can reach)/i';

    /**
     * An offer to be contacted, wherever it sits in the sentence: "In the meantime, if
     * you have any questions or supporting information ... please feel free to contact
     * me" (Lumen portal notices, 2026-12-14) is a sign-off, not an ask.
     */
    private const OFFER = '/\b(if you (?:need|require|would like) (?:any |more |additional |further )?(?:support|assistance|help)|(?:please )?(?:contact|call) (?:lumen|us|the lumen [a-z ]{0,30}) (?:via|by|on|at) (?:tele)?phone|please correct anything that is wrong|please review the results|if you have any (?:questions|concerns|supporting information|additional information)|(?:please )?feel free to (?:contact|reach|call|email|reply)|do(?:n\'t| not) hesitate to|you can reach (?:us|me|the)|reply to this (?:e-?mail|notification)|contact (?:me|us) (?:via|by|at))\b/i';


    /**
     * NORA's own list of what it needs before it opens a ticket (#004, 2026-12-14):
     *
     *   We still need the following before we can raise the ticket:
     *     1.  Has the operation of the local equipment been validated? [Yes/No]
     *     2.  May we perform remote intrusive testing? [...]
     *
     * The items are bare questions with no "please", so the sentence rules never saw
     * them and the ticket sat unopened with nothing on our side saying why.
     */
    private const QUESTIONS_HEAD = '/^.*\b(?:we (?:still )?need the following|before we can (?:raise|open|create|log) (?:the|a|your) ticket|please (?:answer|confirm|provide) the following)\b.*$/im';

    /** Where NORA's automated diagnostics begin: findings and generic advice, not asks of us. */
    private const DIAGNOSTICS = '/^\s*(?:The diagnostics? results|Results Summary\b|Most Probable Root Cause|Recommended Next Actions|Additional non-intrusive test details)/im';

    /**
     * NORA did not understand the request and answered with its menu of operations
     * ("Sorry, I am unable to assist with that request. I can assist you with the
     * following operations: ..."). Every line of that menu reads like an ask; none is.
     */
    private const HELP_MENU = '/\b(?:unable to assist with that request|I can assist you with the following operations|To get started, please let me know what you need help with)\b/i';

    /** True when the reply is NORA's help menu: our request was not carried out. */
    public static function notUnderstood(string $body): bool
    {
        return (bool) preg_match(self::HELP_MENU, NoraText::clean($body));
    }

    /**
     * @return array{info: list<string>, tasks: list<array{kind: string, sentence: string}>, questions: list<string>}
     *               info = requested facts (ANSWERABLE values, or 'hours' / 'other_info')
     *               questions = NORA's numbered "we still need" list, verbatim
     */
    public static function analyze(string $body): array
    {
        $text = NoraText::clean($body);
        if (preg_match(self::HELP_MENU, $text)) {
            return ['info' => [], 'tasks' => [], 'questions' => []];
        }
        if (preg_match(self::DIAGNOSTICS, $text, $d, PREG_OFFSET_CAPTURE) && $d[0][1] > 0) {
            $text = substr($text, 0, $d[0][1]);
        }
        [$text, $questions] = self::takeQuestions($text);

        $info = [];
        $tasks = [];
        foreach (self::sentences($text) as $s) {
            if (preg_match(self::BOILERPLATE, $s) || preg_match(self::OFFER, $s) || ! preg_match(self::CUE, $s)) {
                continue;
            }
            $kinds = self::actionKinds($s);
            $asked = self::infoKinds($s);
            // "Reboot the modem and let us know once done" asks for work, not facts.
            if ($kinds !== []) {
                $asked = array_values(array_diff($asked, ['other_info']));
            }
            foreach ($kinds as $k) {
                $tasks[] = ['kind' => $k, 'sentence' => $s];
            }
            $info = array_merge($info, $asked);
            // Addressed to us, asks for something, but nothing we can name: a person reads it.
            if ($kinds === [] && $asked === [] && preg_match('/\b(you|your|customer)\b/i', $s)) {
                $tasks[] = ['kind' => 'review', 'sentence' => $s];
            }
        }

        return ['info' => array_values(array_unique($info)), 'tasks' => self::uniqueTasks($tasks), 'questions' => $questions];
    }

    /**
     * Lift the numbered question list out of the text (so its "[... please provide a
     * date ...]" hints are not read again as asks).
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function takeQuestions(string $text): array
    {
        if (! preg_match(self::QUESTIONS_HEAD, $text, $h, PREG_OFFSET_CAPTURE)) {
            return [$text, []];
        }
        $start = $h[0][1];
        $after = substr($text, $start + strlen($h[0][0]));
        $questions = [];
        $consumed = 0;
        foreach (preg_split('/(?<=\n)/', $after) as $line) {
            if (trim($line) === '') {
                if ($questions !== [] && ! preg_match('/^\s*\d{1,2}[.)]\s+/', substr($after, $consumed + strlen($line)))) {
                    $consumed += strlen($line);
                    break;
                }
                $consumed += strlen($line);

                continue;
            }
            if (! preg_match('/^\s*\d{1,2}[.)]\s+(.+?)\s*$/', $line, $q)) {
                break;
            }
            $questions[] = $q[1];
            $consumed += strlen($line);
        }
        if ($questions === []) {
            return [$text, []];
        }

        return [substr($text, 0, $start).substr($after, $consumed), $questions];
    }

    /** @return list<string> */
    private static function actionKinds(string $s): array
    {
        $k = [];
        $equip = '(modem|cpe|router|equipment|device|ont|nid|rad|edge ?connect|firewall|gateway|unit|box|demarc)';
        if (preg_match('/\b(reboot|power[- ]?cycle|restart|reset|unplug)\b.*\b'.$equip.'\b|\b'.$equip.'\b.*\b(reboot|power[- ]?cycle|restart|reset)/i', $s)) {
            $k[] = 'reboot_cpe';
        }
        // "power cycle" is a reboot, not a power check.
        if (preg_match('/\b(verify|confirm|check)\b.*\b(power(?![- ]?cycl)|lights?|leds?|alarm lights?)\b|\b(power(?![- ]?cycl)|lights?|leds?)\b.*\b(verify|confirm|check)\b/i', $s)) {
            $k[] = 'confirm_power';
        }
        if (preg_match('/\b(site access|access to the (?:site|building|premises|equipment|demarc)|escort|let the tech(?:nician)? in|someone (?:on[- ]?site|available|to meet)|meet the tech|on[- ]?site contact|dispatch .* access)\b/i', $s)) {
            $k[] = 'site_access';
        }
        if (preg_match('/\b(test|verify|confirm)\b.*\b(service|circuit|connectivity|internet|connection)\b.*\b(restored|working|up|resolved|back|stable)\b/i', $s)) {
            $k[] = 'test_confirm';
        }

        return $k;
    }

    /** @return list<string> */
    private static function infoKinds(string $s): array
    {
        $k = [];
        if (preg_match('/\b(site|service|physical|street|full) address\b|\baddress of the site\b/i', $s)) {
            $k[] = 'address';
        }
        if (preg_match('/\b(site|local|on[- ]?site|alternate|primary) contact\b|\bcontact (name|number|info(?:rmation)?|details)\b|\bphone number\b/i', $s)) {
            $k[] = 'contact';
        }
        if (preg_match('/\baccount (number|#|no\.?)\b/i', $s)) {
            $k[] = 'account';
        }
        if (preg_match('/\bcircuit (id|number|#)\b/i', $s)) {
            $k[] = 'circuit';
        }
        if (preg_match('/\b(access|business|site|operating|store) hours\b|\bhours of (operation|access)\b|\bavailab(le|ility) (times?|window|hours)\b/i', $s)) {
            $k[] = 'hours';
        }
        if ($k === [] && preg_match('/\b(provide|send|share|reply with)\b/i', $s) && ! preg_match('/\b(we will|lumen will)\b/i', $s)) {
            $k[] = 'other_info';
        }

        return $k;
    }

    /** @return list<string> */
    private static function sentences(string $text): array
    {
        // A bulleted or numbered item is its own sentence: NORA's echo of our details
        // ("*  Site contact: ...") must not run into the line before it.
        $parts = [];
        foreach (preg_split('/\n(?=\s*(?:[*•\-]|\d{1,2}[.)])\s+)/u', $text) ?: [] as $block) {
            $block = preg_replace('/^\s*(?:[*•\-]|\d{1,2}[.)])\s+/u', '', $block);
            $flat = preg_replace('/\s*\n\s*/', ' ', (string) $block);
            array_push($parts, ...(preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"(])/', (string) $flat) ?: []));
        }

        return array_values(array_filter(array_map('trim', $parts), fn ($s) => $s !== ''));
    }

    /** @param list<array{kind: string, sentence: string}> $tasks */
    private static function uniqueTasks(array $tasks): array
    {
        $seen = [];

        return array_values(array_filter($tasks, function ($t) use (&$seen) {
            if (isset($seen[$t['kind']])) {
                return false;
            }

            return $seen[$t['kind']] = true;
        }));
    }
}
