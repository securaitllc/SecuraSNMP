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
        'review' => 'Lumen asked for something — read and act',
    ];

    private const CUE = '/\b(please|kindly|can you|could you|would you|will you|we (?:will |would )?need (?:you|the customer|someone|a contact|an? (?:on[- ]?site|local))|need (?:you|the customer|someone) to|we require|requires? (?:a |an )?(?:customer|site|local|on[- ]?site)|let us know|provide us|reply with|confirm (?:if|whether|that|the)|at your (?:end|site)|on your (?:end|side))\b/i';

    private const BOILERPLATE = '/^(if you have any questions|thank you|thanks|regards|sincerely|best regards|you can reach)/i';

    /**
     * An offer to be contacted, wherever it sits in the sentence: "In the meantime, if
     * you have any questions or supporting information ... please feel free to contact
     * me" (Lumen portal notices, 2026-12-14) is a sign-off, not an ask.
     */
    private const OFFER = '/\b(if you have any (?:questions|concerns|supporting information|additional information)|(?:please )?feel free to (?:contact|reach|call|email|reply)|do(?:n\'t| not) hesitate to|you can reach (?:us|me|the)|reply to this (?:e-?mail|notification)|contact (?:me|us) (?:via|by|at))\b/i';


    /**
     * @return array{info: list<string>, tasks: list<array{kind: string, sentence: string}>}
     *               info = requested facts (ANSWERABLE values, or 'hours' / 'other_info')
     */
    public static function analyze(string $body): array
    {
        $text = NoraText::clean($body);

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

        return ['info' => array_values(array_unique($info)), 'tasks' => self::uniqueTasks($tasks)];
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
        $flat = preg_replace('/\s*\n\s*/', ' ', $text);
        $parts = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"(])/', (string) $flat) ?: [];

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
