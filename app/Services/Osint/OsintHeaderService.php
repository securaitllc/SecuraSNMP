<?php

namespace App\Services\Osint;

use App\Support\WebhookUrl;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Symfony\Component\Process\Process;

/**
 * Reads a pasted email header block and checks what it claims against live data.
 *
 * Two kinds of fact come out, and they are kept apart on purpose:
 *
 *   recorded — what the headers say: the sender, the servers the message passed
 *              through, and the SPF/DKIM/DMARC results the receiving server wrote.
 *   live     — what is true right now: who runs the IP the message came from, whether
 *              the signing key is still published, what the sender's domain is.
 *
 * Everything in a header is attacker-controlled except the lines added by the
 * receiving side, which are the ones at the TOP. So only the topmost
 * Authentication-Results is believed, and every domain or address pulled out of the
 * text is validated before it reaches a lookup. Nothing is sent to the sender.
 */
class OsintHeaderService
{
    /** A header block is a few kilobytes. Anything pasted after it is never read. */
    public const MAX_BYTES = 200_000;

    /** The header block alone, as pasted: what is kept as evidence. */
    private string $headerText = '';

    /** @var callable(array,int):string runs a command, returns stdout ('' on failure) */
    private $runner;

    public function __construct(
        private OsintDomainService $domains,
        private OsintIpService $ips,
        ?callable $runner = null,
        private ?OsintMailServerService $mailServers = null,
    ) {
        $this->mailServers ??= new OsintMailServerService;
        $this->runner = $runner ?? function (array $cmd, int $timeout): string {
            $p = new Process($cmd);
            $p->setTimeout($timeout);
            try {
                $p->run();
            } catch (\Throwable $e) {
                // keep whatever was captured
            }

            return $p->getOutput();
        };
    }

    /**
     * @param  bool  $deep  false skips subdomain enumeration on the sender's domain.
     *                      The Help Desk check uses it: the verdict does not need the
     *                      domain's size, and it roughly halves the wait.
     */
    public function analyze(string $raw, bool $deep = true): array
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new InvalidArgumentException('That is too large to be an email header block. Paste only the headers.');
        }
        $headers = $this->parse($raw);
        if (! isset($headers['received']) && ! isset($headers['from'])) {
            throw new InvalidArgumentException('No email headers found. Paste the full header block, starting from the first "Received:" line.');
        }

        $from = $this->address($headers['from'][0] ?? '');
        $replyTo = $this->address($headers['reply-to'][0] ?? '');
        $returnPath = $this->address($headers['return-path'][0] ?? '');
        $messageId = trim($headers['message-id'][0] ?? '', " <>\t");

        $hops = $this->hops($headers['received'] ?? []);
        $mailServers = $this->mailServers->analyze(array_reverse($headers['received'] ?? []));
        $auth = $this->authentication($headers);
        $dkim = $this->dkimSignatures($headers['dkim-signature'] ?? []);

        $originIp = $this->originIp($hops, $headers);
        $origin = null;
        if ($originIp) {
            $origin = $this->ips->enrich($originIp);
            // Reverse DNS only for the address our own server recorded as the one that
            // handed it the message. Any other address in the headers was written by the
            // sender, who could pick one whose reverse zone they watch.
            $origin['reverse_dns'] = $originIp === $this->deliveringIp($hops)
                ? ($this->lookup(['-x', $originIp])[0] ?? null)
                : null;
        }

        // The domain shown to the reader is the one worth investigating in depth.
        $senderDomain = null;
        if ($from['domain']) {
            try {
                // Quick and passive, by registrable name: no connection to the sender's
                // servers, and no lookup of a hostname they could make unique to us.
                $senderDomain = $this->domains->enrich($from['base'], deep: false);
            } catch (InvalidArgumentException $e) {
                $senderDomain = null;
            }
        }

        $relatedDomains = $this->relatedDomains($from, $replyTo, $returnPath, $dkim, $auth, $messageId);
        $pathIps = $this->pathIps($hops, $originIp);
        $recipientDomain = $this->address($headers['to'][0] ?? '')['base'];

        $summary = [
            'from' => $from,
            'reply_to' => $replyTo,
            'return_path' => $returnPath,
            'to' => $this->clip($headers['to'][0] ?? null),
            'subject' => $this->clip($this->decode($headers['subject'][0] ?? null)),
            'date' => $this->clip($headers['date'][0] ?? null),
            'message_id' => $this->clip($messageId ?: null),
            'mailer' => $this->clip($headers['x-mailer'][0] ?? $headers['user-agent'][0] ?? null),
        ];

        // What could not be read at all. A verdict needs the sender and the path; a
        // paste without them is unanswered, and unanswered is never "clean".
        $missing = array_values(array_filter([
            $from['address'] ? null : 'the From line (who the message claims to be from)',
            $hops !== [] ? null : 'the Received lines (the servers it passed through)',
        ]));

        $findings = array_merge(
            $this->findings($summary, $auth, $dkim, $hops, $origin, $senderDomain, $headers),
            $this->lookalikeFindings($recipientDomain, $from, $replyTo, $returnPath),
            $this->relatedFindings($relatedDomains, $pathIps),
            $this->capped($this->serverFindings($mailServers), 20),
        );
        $incomplete = $missing !== [];
        if ($incomplete) {
            array_unshift($findings, ['severity' => 'critical', 'points' => 35,
                'text' => 'These headers are incomplete: could not find '.implode(' or ', $missing).'. No verdict can be given. Paste the full headers, from the first "Received:" line down to the subject.']);
        }
        $score = min(100, array_sum(array_column($findings, 'points')));
        $verdict = $score >= 70 ? 'malicious' : ($score >= 35 ? 'suspicious' : 'clean');

        return [
            'summary' => $summary,
            'auth' => $auth,
            'dkim' => $dkim,
            'hops' => $hops,
            'mail_servers' => $mailServers,
            'origin' => $origin,
            'sender_domain' => $senderDomain,
            'related_domains' => $relatedDomains,
            'path_ips' => $pathIps,
            'findings' => array_map(fn (array $f) => ['severity' => $f['severity'], 'text' => $f['text']], $findings),
            'risk' => ['score' => $score, 'verdict' => $verdict],
            'incomplete' => $incomplete,
            'missing' => $missing,
            // Evidence: the header block only. If a whole email was pasted, its body
            // is neither read nor kept.
            'raw' => mb_substr($this->headerText, 0, 200_000),
        ];
    }

    /**
     * Header name (lower-case) → values in the order they appear, top first.
     *
     * Two opposite mistakes are possible here, and both have happened or nearly did:
     *
     *   reading too little — a paste with a blank line after every line was read as
     *   one Received line and reported clean;
     *
     *   reading too much — the message body is written by the sender. If anything
     *   after the real end of the headers is read as a header, the sender can plant
     *   lines there ("Authentication-Results: … pass") and write their own verdict.
     *
     * So the end of the headers is decided first, and strictly. Normally it is the
     * first blank line. The one exception is a paste whose opening lines are each
     * followed by a single blank line (a double-spaced paste): there a single blank
     * line is spacing, and the end of the headers is the first run of two or more. Nothing past that point
     * is read. A paste cut short by this rule comes out incomplete or unauthenticated,
     * never clean.
     *
     * Within the headers, a line that is neither a header nor indented continues the
     * one above it (wrapped lines often lose their indent).
     *
     * @return array<string, list<string>>
     */
    private function parse(string $raw): array
    {
        $raw = ltrim(str_replace(["\r\n", "\r"], "\n", $raw), "\n");
        // Headers are at most a few hundred kilobytes. Only the start is split into
        // lines, so a 15 MB paste cannot become fifteen million array entries; the body
        // is taken from the original by position.
        $lines = explode("\n", substr($raw, 0, 1_000_000));

        $isBlank = fn (string $l) => trim($l) === '';
        $count = count($lines);
        // Is the paste double-spaced? Only the first lines decide. They are the ones
        // the receiving server wrote, at the top; how the body is spaced is the
        // sender's choice and must not move the boundary. (Counting the whole paste
        // let a double-spaced body make single-spaced headers look double-spaced,
        // which skipped the real end of the headers.)
        $lead = 0;      // leading non-blank lines examined
        $spaced = 0;    // of those, followed by a blank line
        for ($i = 0; $i < $count && $lead < 6; $i++) {
            if ($isBlank($lines[$i])) {
                // Two blank lines in a row end the headers in either spacing; nothing
                // below that point is consulted.
                if ($i + 1 < $count && $isBlank($lines[$i + 1])) {
                    break;
                }

                continue;
            }
            $lead++;
            if ($i + 1 < $count && $isBlank($lines[$i + 1])) {
                $spaced++;
            }
        }
        $doubleSpaced = $lead >= 4 && $spaced === $lead;

        $isHeader = fn (string $l) => preg_match('/^[A-Za-z][A-Za-z0-9-]{0,79}:(\s|$)/', $l) === 1;
        $isIndented = fn (string $l) => $l !== '' && ($l[0] === ' ' || $l[0] === "\t");

        $this->headerText = implode("\n", $lines);
        $out = [];
        $current = null;   // [name, value] being assembled
        // Bounded on both axes. No header this tool reads is longer than a few hundred
        // bytes; megabyte values and thousands of repeats only exist to make the
        // pattern matching below do pathological amounts of work.
        $flush = function () use (&$out, &$current) {
            if ($current && count($out[$current[0]] ?? []) < 100) {
                $out[$current[0]][] = trim(substr($current[1], 0, 8192));
            }
            $current = null;
        };

        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if ($isBlank($line)) {
                $run = 1;
                while ($i + $run < $count && $isBlank($lines[$i + $run])) {
                    $run++;
                }
                // The end of the headers. Everything after it is the sender's text:
                // it is not read, not analysed and not stored.
                if (! $doubleSpaced || $run >= 2) {
                    $this->headerText = implode("\n", array_slice($lines, 0, $i));
                    break;
                }

                continue;
            }
            if ($i > 5000) {
                break;   // no real header block is this long
            }
            if (! $isIndented($line) && $isHeader($line)) {
                $flush();
                [$name, $value] = explode(':', $line, 2);
                $current = [strtolower($name), $value];
            } elseif ($current && strlen($current[1]) < 8192) {
                $current[1] .= ' '.trim($line);
            }
        }
        $flush();

        return $out;
    }

    /** @return array{display: ?string, address: ?string, domain: ?string, base: ?string} */
    private function address(string $value): array
    {
        $empty = ['display' => null, 'address' => null, 'domain' => null, 'base' => null];
        $value = trim((string) $this->decode($value));
        if ($value === '' || ! preg_match('/<?([A-Za-z0-9._%+=\-]+@[A-Za-z0-9.\-]+)>?\s*$/', $value, $m)) {
            return $empty;
        }
        try {
            $email = OsintValidator::email($m[1]);
            $base = OsintValidator::baseDomain($email['domain']);
        } catch (InvalidArgumentException $e) {
            return $empty;
        }
        $display = trim(preg_replace('/<[^>]*>\s*$/', '', $value) ?? '', " \"'\t");

        return [
            'display' => $display !== '' && $display !== $m[1] ? $this->clip($display) : null,
            'address' => $email['address'],
            'domain' => $email['domain'],
            'base' => $base,
        ];
    }

    /**
     * The servers the message passed through, in the order it travelled (first hop
     * first). Headers list them newest-first, so the list is reversed.
     *
     * @param  list<string>  $received
     * @return list<array{from: ?string, by: ?string, with: ?string, ip: ?string, time: ?string, delay: ?int}>
     */
    private function hops(array $received): array
    {
        $hops = [];
        foreach (array_reverse(array_slice($received, 0, 40)) as $line) {
            $ip = null;
            if (preg_match_all('/[\[(](?:IPv6:)?([0-9A-Fa-f:.]{3,45})[\])]/', $line, $m)) {
                foreach ($m[1] as $candidate) {
                    if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                        $ip = $candidate;
                        break;
                    }
                }
            }
            $time = null;
            if (($semi = strrpos($line, ';')) !== false) {
                try {
                    $time = Carbon::parse(trim(substr($line, $semi + 1)))->utc();
                } catch (\Throwable $e) {
                    $time = null;
                }
            }
            $hops[] = [
                'from' => preg_match('/\bfrom\s+([A-Za-z0-9.\-_\[\]:]{1,255})/i', $line, $f) ? $f[1] : null,
                'by' => preg_match('/\bby\s+([A-Za-z0-9.\-_]{1,255})/i', $line, $b) ? $b[1] : null,
                'with' => preg_match('/\bwith\s+([A-Za-z0-9.\-_]{1,40})/i', $line, $w) ? $w[1] : null,
                'ip' => $ip,
                'time' => $time,
            ];
        }

        $prev = null;
        foreach ($hops as &$hop) {
            $hop['delay'] = $prev && $hop['time'] ? (int) $prev->diffInSeconds($hop['time'], false) : null;
            $prev = $hop['time'] ?? $prev;
            $hop['time'] = $hop['time']?->toIso8601String();
        }

        return $hops;
    }

    /**
     * SPF, DKIM and DMARC as the receiving server recorded them. Only the topmost
     * Authentication-Results is read: lower ones were present when the message arrived
     * and could have been written by the sender.
     *
     * @return array{spf: ?string, dkim: ?string, dmarc: ?string, recorded_by: ?string}
     */
    private function authentication(array $headers): array
    {
        $top = $headers['authentication-results'][0] ?? $headers['arc-authentication-results'][0] ?? '';
        // Comments are free text, and part of them is copied from the message ("dkim=fail
        // (signature for dkim=pass.example did not verify)"). Results are read from
        // the header with its comments removed, so nothing inside one can pose as a result.
        // Quoted strings go the same way: a sender address may be written as
        // "x; dmarc=pass"@their.domain, and its ";" would start a clause of their own.
        $top = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', ' ', $top) ?? '';
        for ($i = 0; $i < 50 && str_contains($top, '('); $i++) {
            $top = preg_replace('/\([^()]*\)/', ' ', $top) ?? '';
        }
        // Anything left unbalanced cannot be read safely: no result, which is never clean.
        if (strpbrk($top, '()"') !== false) {
            $top = '';
        }
        // One clause per result ("dkim=pass header.d=example.com"), split on ";". A result
        // is read only from the START of a clause: the rest of a clause holds values
        // copied from the message, where a sender could write "dmarc=pass" themselves.
        $clauses = array_map('trim', explode(';', $top));
        $result = function (string $k) use ($clauses): ?string {
            foreach ($clauses as $clause) {
                if (preg_match('/^'.$k.'\s*=\s*([a-z]+)/i', $clause, $m)) {
                    return strtolower($m[1]);
                }
            }

            return null;
        };

        $spf = $result('spf');
        if (! $spf && preg_match('/^\s*([a-z]+)/i', $headers['received-spf'][0] ?? '', $m)) {
            $spf = strtolower($m[1]);
        }

        // The domains the receiving server actually checked. They are often not the
        // one in the From line, and the gap between them is where spoofing lives.
        $domainOf = function (string $pattern, string $text): ?string {
            if (! preg_match($pattern, $text, $m)) {
                return null;
            }
            $v = trim($m[1], " <>\"';");
            $v = str_contains($v, '@') ? substr($v, strrpos($v, '@') + 1) : $v;
            try {
                return OsintValidator::domain($v);
            } catch (InvalidArgumentException $e) {
                return null;
            }
        };
        $spfLine = $headers['received-spf'][0] ?? '';

        // A message can carry several signatures. One that passes is a pass: reading only
        // the first let a broken mailing-list signature hide the sender's own good one.
        $dkimResults = [];
        $dkimPassed = [];
        foreach ($clauses as $clause) {
            if (! preg_match('/^dkim\s*=\s*([a-z]+)(.*)$/is', $clause, $m)) {
                continue;
            }
            $dkimResults[] = strtolower($m[1]);
            if (strtolower($m[1]) === 'pass' && ($d = $domainOf('/header\.(?:d|i)=([^\s;]+)/i', $m[2]))) {
                $dkimPassed[] = $d;
            }
        }

        return [
            'spf' => $spf,
            'dkim' => $dkimResults === [] ? null : (in_array('pass', $dkimResults, true) ? 'pass' : $dkimResults[0]),
            'dkim_passed' => array_values(array_unique($dkimPassed)),
            'dmarc' => $result('dmarc'),
            // Microsoft 365's own overall verdict on the sender, when it wrote one.
            'compauth' => $result('compauth'),
            'mailfrom' => $domainOf('/smtp\.mailfrom=([^\s;]+)/i', $top) ?? $domainOf('/envelope-from=([^\s;]+)/i', $spfLine),
            'header_from' => $domainOf('/header\.from=([^\s;]+)/i', $top),
            'helo' => $domainOf('/helo=([^\s;]+)/i', $spfLine) ?? $domainOf('/smtp\.helo=([^\s;]+)/i', $top),
            'recorded_by' => $top !== '' ? $this->clip(trim(explode(';', $top)[0]), 120) : null,
        ];
    }

    /**
     * Each DKIM signature's signing domain and selector, and whether that key is
     * published in DNS right now. A missing key means the signature cannot be checked
     * today — the key was rotated, or it never existed.
     *
     * @param  list<string>  $signatures
     * @return list<array{domain: string, selector: string, key_published: bool}>
     */
    private function dkimSignatures(array $signatures): array
    {
        $out = [];
        foreach (array_slice($signatures, 0, 5) as $sig) {
            if (! preg_match('/\bd\s*=\s*([^;\s]+)/i', $sig, $d) || ! preg_match('/\bs\s*=\s*([^;\s]+)/i', $sig, $s)) {
                continue;
            }
            $selector = strtolower($s[1]);
            try {
                $domain = OsintValidator::domain($d[1]);
            } catch (InvalidArgumentException $e) {
                continue;
            }
            if (! preg_match('/^[a-z0-9]([a-z0-9._-]{0,61}[a-z0-9])?$/', $selector)) {
                continue;
            }
            // The signing key is not looked up: the selector is free text the sender
            // chooses, and a lookup for it would tell their name servers the email was
            // read. Whether the signature held is the receiving server's verdict above.
            $out[] = [
                'domain' => $domain,
                'selector' => $selector,
                'key_published' => null,
            ];
        }

        return $out;
    }

    /**
     * The address that handed the message to our own mail system: the "from" of the
     * last Received line, the one our server wrote. The only address in the headers
     * the sender cannot choose.
     */
    private function deliveringIp(array $hops): ?string
    {
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            $ip = $hops[$i]['ip'] ?? null;
            if ($ip && filter_var($ip, FILTER_VALIDATE_IP) !== false && WebhookUrl::isPublic($ip)) {
                return $ip;
            }
        }

        return null;
    }

    /**
     * The first public address on the path: where the message entered the internet.
     * X-Originating-IP is not used: any sender can write it.
     */
    private function originIp(array $hops, array $headers): ?string
    {
        foreach (array_column($hops, 'ip') as $ip) {
            if ($ip && filter_var($ip, FILTER_VALIDATE_IP) !== false && WebhookUrl::isPublic($ip)) {
                return $ip;
            }
        }

        return null;
    }

    /** @return list<array{severity: string, text: string, points: int}> */
    private function findings(array $s, array $auth, array $dkim, array $hops, ?array $origin, ?array $domain, array $headers): array
    {
        $f = [];
        $add = function (string $severity, int $points, string $text) use (&$f) {
            $f[] = compact('severity', 'points', 'text');
        };
        $from = $s['from'];

        // Authentication, as the receiving server judged it.
        if ($auth['dmarc'] === 'fail') {
            $add('critical', 45, 'DMARC failed: the receiving server could not tie this message to the domain in the From line. That is what a spoofed sender looks like.');
        }
        // DMARC passes when either SPF or DKIM ties the message to the From domain. Once
        // it has, the other one failing is what forwarding and mailing lists do to every
        // message, and is not a reason to distrust this one.
        $tied = in_array($auth['dmarc'], ['pass', 'bestguesspass'], true);
        if (in_array($auth['spf'], ['fail', 'softfail'], true)) {
            $tied
                ? $add('info', 0, "SPF {$auth['spf']}, but DMARC passed on the signature: normal for a forwarded message.")
                : $add('warning', 20, "SPF {$auth['spf']}: the sending server is not one the domain authorises.");
        }
        if ($auth['dkim'] === 'fail') {
            $tied
                ? $add('info', 0, 'DKIM failed, but DMARC passed on the sending server: normal when a mailing list changes the message.')
                : $add('warning', 20, 'DKIM failed: the signature did not match, so the message was altered or the signature is forged.');
        }
        if (($auth['compauth'] ?? null) === 'fail' && $auth['dmarc'] !== 'fail') {
            $add('critical', 40, 'Microsoft 365 could not confirm the sender (composite authentication failed). That is what a spoofed sender looks like.');
        }
        // SPF and DKIM passing proves only that SOME domain sent it. If neither of them
        // is the domain in the From line, and no DMARC result ties them to it, the name
        // the reader sees is unconfirmed: the sender's own domain passed, not the one shown.
        $recorded = $auth['spf'] || $auth['dkim'] || $auth['dmarc'];
        if ($recorded && $from['base'] && ! $tied && $auth['dmarc'] !== 'fail' && ! in_array($auth['compauth'] ?? null, ['pass', 'fail'], true)) {
            $same = function (?string $d) use ($from): bool {
                try {
                    return $d !== null && OsintValidator::baseDomain($d) === $from['base'];
                } catch (InvalidArgumentException $e) {
                    return false;
                }
            };
            $bySpf = $auth['spf'] === 'pass' && $same($auth['mailfrom'] ?? null);
            $byDkim = array_filter($auth['dkim_passed'] ?? [], $same) !== [];
            if (! $bySpf && ! $byDkim) {
                $add('warning', 35, "Nothing ties this message to {$from['base']}, the domain in the From line: the checks that passed were for a different domain, and {$from['base']} publishes no DMARC result to rely on. The sender shown is unconfirmed.");
            }
        }
        if (! $auth['spf'] && ! $auth['dkim'] && ! $auth['dmarc']) {
            // "Internal" is a header like any other: a sender outside can write it too.
            // It is believed only when the path agrees, with no public address on it.
            if ($origin === null && strcasecmp(trim($headers['x-ms-exchange-organization-authas'][0] ?? ''), 'Internal') === 0) {
                $add('info', 0, 'Internal message: it was sent from inside your own mail system, which does not run SPF, DKIM or DMARC on its own mail.');
            } else {
                // Nothing confirms the sender. That is not a clean result, it is a missing one.
                $add('warning', 35, 'No SPF, DKIM or DMARC result is in these headers, so nothing confirms who really sent this. Full headers copied from the receiving mailbox normally include one.');
            }
        }

        // The domain the receiving server ran DMARC on should be the one the reader sees.
        // When they differ, the message carries more than one From, or was altered after
        // the check: the reader is shown one sender, the server verified another.
        if ($from['base'] && ($auth['header_from'] ?? null)) {
            try {
                $checked = OsintValidator::baseDomain($auth['header_from']);
            } catch (InvalidArgumentException $e) {
                $checked = null;
            }
            if ($checked && $checked !== $from['base']) {
                $add('critical', 40, "The receiving server checked the sender as {$checked}, but the From line shows {$from['base']}. The message may carry more than one From line.");
            }
        }

        // Who it claims to be from, against who actually sent and who gets the reply.
        if ($from['base'] && $s['reply_to']['base'] && $from['base'] !== $s['reply_to']['base']) {
            $add('warning', 20, "Replies go to a different domain ({$s['reply_to']['address']}) than the sender shown ({$from['address']}).");
        }
        $signedBy = array_unique(array_map(fn (array $d) => OsintValidator::baseDomain($d['domain']), $dkim));
        if ($from['base'] && $s['return_path']['base'] && $from['base'] !== $s['return_path']['base']) {
            $aligned = in_array($from['base'], $signedBy, true);
            $add($aligned ? 'info' : 'warning', $aligned ? 0 : 10,
                "Bounce address is on {$s['return_path']['base']}, not the From domain {$from['base']}"
                .($aligned ? ' — normal for a mailing service, and the From domain did sign the message.' : ', and the From domain did not sign the message.'));
        }
        if ($from['display'] && preg_match('/[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/', $from['display'], $m)
            && ! str_ends_with(strtolower($m[1]), (string) $from['base'])) {
            $add('critical', 35, "The display name shows a different address ({$m[0]}) than the real sender ({$from['address']}).");
        }
        if ($from['base'] && $dkim !== [] && ! in_array($from['base'], $signedBy, true)) {
            $add('info', 5, 'Signed by '.implode(', ', $signedBy)." rather than the From domain {$from['base']}.");
        }
        foreach ($dkim as $d) {
            if ($d['key_published'] === false) {
                $add('info', 5, "The DKIM key {$d['selector']}._domainkey.{$d['domain']} is not published now, so the signature cannot be re-checked.");
            }
        }
        if ($from['base'] && $s['message_id'] && str_contains($s['message_id'], '@')) {
            $idDomain = strtolower(substr($s['message_id'], strrpos($s['message_id'], '@') + 1));
            if (! str_ends_with($idDomain, $from['base']) && ! in_array($idDomain, array_column($dkim, 'domain'), true)) {
                $add('info', 0, "Message-ID was generated on {$idDomain}, which shows the system that actually composed the message.");
            }
        }

        // Where it came from, checked now.
        if ($origin) {
            $where = trim(($origin['org'] ?? '').(($origin['country'] ?? null) ? ', '.$origin['country'] : ''), ', ');
            if ($origin['is_threat'] ?? false) {
                $add('critical', 40, "The originating IP {$origin['ip']} is on current threat lists.");
            }
            if (($origin['is_tor'] ?? false) || ($origin['is_proxy'] ?? false) || ($origin['is_vpn'] ?? false)) {
                $add('warning', 20, "The originating IP {$origin['ip']} is an anonymising proxy, VPN or Tor exit.");
            }
            if ($where !== '') {
                $add('info', 0, "Sent from {$origin['ip']} ({$where}).");
            }
        } elseif ($hops !== []) {
            $add('info', 0, 'No public originating IP is visible. Large mail providers hide the sender\'s own address.');
        }

        // Timing.
        $first = $hops[0]['time'] ?? null;
        if ($first && $s['date']) {
            try {
                $skew = abs(Carbon::parse($s['date'])->diffInSeconds(Carbon::parse($first), false));
                if ($skew > 3600) {
                    $add('info', 5, 'The Date header and the first server differ by '.round($skew / 3600, 1).' hours. The sender\'s clock is wrong, or the date was set by hand.');
                }
            } catch (\Throwable $e) {
                // an unparseable Date is not a finding on its own
            }
        }
        foreach ($hops as $i => $hop) {
            if (($hop['delay'] ?? 0) > 900) {
                $add('info', 0, 'The message waited '.round($hop['delay'] / 60).' minutes before hop '.($i + 1).' ('.($hop['by'] ?? 'unknown').').');
            }
        }

        // The sender's domain, from the live domain lookup.
        if ($domain) {
            $v = $domain['risk']['verdict'];
            if ($v !== 'clean') {
                $add($v === 'malicious' ? 'critical' : 'warning', $v === 'malicious' ? 40 : 20,
                    "The sender's domain {$domain['base']} rates {$v} ({$domain['risk']['score']}/100): ".implode('; ', $domain['risk']['reasons']).'.');
            }
        }

        return $f;
    }

    /**
     * The other domains the message uses, each checked live: where replies go, where
     * bounces go, and who signed it. The From domain alone misses the commonest trick,
     * which is a respectable From with the reply sent to a domain registered last week.
     *
     * @return list<array<string, mixed>>
     */
    private function relatedDomains(array $from, array $replyTo, array $returnPath, array $dkim, array $auth = [], string $messageId = ''): array
    {
        $base = function (?string $d): ?string {
            if (! $d) {
                return null;
            }
            try {
                return OsintValidator::baseDomain($d);
            } catch (InvalidArgumentException $e) {
                return null;
            }
        };

        // In order of how much they say about who is really behind the message.
        $candidates = [
            ['Replies go to', $replyTo['base']],
            ['Envelope sender (what SPF checked)', $base($auth['mailfrom'] ?? null)],
            ['Bounces go to', $returnPath['base']],
            ['Checked as the sender (DMARC header.from)', $base($auth['header_from'] ?? null)],
            ['Signed by', $base($dkim[0]['domain'] ?? null)],
            ['Message created on', $base(str_contains($messageId, '@') ? substr($messageId, strrpos($messageId, '@') + 1) : null)],
            ['Sending server name (HELO)', $base($auth['helo'] ?? null)],
        ];

        $out = [];
        $seen = [$from['base'] => true];
        foreach ($candidates as [$role, $domain]) {
            if (! $domain || isset($seen[$domain]) || count($out) >= 5) {
                continue;
            }
            $seen[$domain] = true;
            try {
                // Vendor reputation for the first two only: VirusTotal's free tier
                // allows four lookups a minute, and the sender's domain takes one.
                $r = $this->domains->enrich($domain, deep: false, reputation: count($out) < 2);
            } catch (\Throwable $e) {
                $out[] = ['role' => $role, 'domain' => $domain, 'checked' => false];

                continue;
            }
            $out[] = [
                'role' => $role,
                'domain' => $domain,
                'checked' => true,
                'risk' => $r['risk'],
                'profile' => $r['profile'],
                'registrar' => $r['whois']['registrar'],
                'created' => $r['whois']['created'],
                'created_days' => $r['whois']['created_days'],
                'registered' => $r['whois']['registered'] ?? ($r['whois']['created'] !== null || $r['whois']['nameservers'] !== [] || $r['dns']['ns'] !== []),
                'mail' => ['provider' => $r['mail']['provider'], 'kind' => $r['mail']['kind'], 'disposable' => $r['mail']['disposable'], 'free' => $r['mail']['free']],
                'web_present' => $r['web']['present'],
                'vendors' => $r['vendors'] ?? ['state' => 'skipped'],
            ];
        }

        return $out;
    }

    /**
     * Every other public address on the path, checked like the origin. A message
     * relayed through an anonymiser or a listed host says so here even when the
     * first hop looks ordinary.
     *
     * @return list<array<string, mixed>>
     */
    private function pathIps(array $hops, ?string $originIp): array
    {
        $out = [];
        $seen = [$originIp => true];
        foreach ($hops as $i => $hop) {
            $ip = $hop['ip'];
            if (! $ip || isset($seen[$ip]) || ! WebhookUrl::isPublic($ip) || count($out) >= 3) {
                continue;
            }
            $seen[$ip] = true;
            $out[] = ['hop' => $i + 1] + $this->ips->enrich($ip);
        }

        return $out;
    }

    /**
     * A sender-side domain that contains the recipient's own name but is not the
     * recipient's domain ("secure-yourcompany.com") is built to be mistaken for it.
     *
     * @return list<array{severity: string, text: string, points: int}>
     */
    private function lookalikeFindings(?string $recipientDomain, array $from, array $replyTo, array $returnPath): array
    {
        if (! $recipientDomain) {
            return [];
        }
        $own = explode('.', $recipientDomain)[0];
        if (strlen($own) < 5) {
            return [];
        }
        $f = [];
        $roles = ['sender' => $from['base'], 'reply address' => $replyTo['base'], 'bounce address' => $returnPath['base']];
        foreach (array_unique(array_filter($roles)) as $role => $domain) {
            $label = explode('.', $domain)[0];
            // One changed letter for a short name, two for a long one. Two letters on a
            // five-letter name matched unrelated companies ("dell" against "delta").
            // The look-alike letters first ("rnassey", "de1ta", "vvalmart" read as the real
            // name), then one changed letter for a short name, two for a long one.
            $plain = fn (string $v) => strtr($v, ['rn' => 'm', 'vv' => 'w', '0' => 'o', '1' => 'l', '3' => 'e', '5' => 's', '-' => '']);
            $close = str_contains($label, $own) || $plain($label) === $plain($own)
                || levenshtein($plain($label), $plain($own)) <= (strlen($own) >= 8 ? 2 : 1);
            if ($domain !== $recipientDomain && $close) {
                $f[] = ['severity' => 'critical', 'points' => 40,
                    'text' => "The {$role} uses {$domain}, which imitates your own domain {$recipientDomain} but is not it."];
            }
        }

        return $f;
    }

    /**
     * Keep every finding, but let the group add at most $max points. Old software on a
     * relay is worth saying once: three such relays on the path of a properly signed
     * message used to add up to "suspicious" with nothing wrong with the sender.
     *
     * @param  list<array{severity: string, text: string, points: int}>  $findings
     * @return list<array{severity: string, text: string, points: int}>
     */
    private function capped(array $findings, int $max): array
    {
        foreach ($findings as &$f) {
            $f['points'] = min($f['points'], $max);
            $max -= $f['points'];
        }

        return $findings;
    }

    /** @return list<array{severity: string, text: string, points: int}> */
    private function relatedFindings(array $domains, array $ips): array
    {
        $f = [];
        foreach ($domains as $d) {
            $what = strtolower($d['role'])." {$d['domain']}";
            if (! $d['checked']) {
                $f[] = ['severity' => 'info', 'points' => 0, 'text' => ucfirst($what).': this domain could not be checked.'];

                continue;
            }
            if ($d['registered'] === false) {
                $f[] = ['severity' => 'warning', 'points' => 15, 'text' => ucfirst($what).': this domain does not appear to be registered, so nothing sent there is delivered to anyone you can identify.'];

                continue;
            }
            if ($d['created_days'] !== null && $d['created_days'] <= 30) {
                $f[] = ['severity' => 'critical', 'points' => 35, 'text' => ucfirst($what).": this domain was registered only {$d['created_days']} days ago."];
            } elseif ($d['risk']['verdict'] !== 'clean') {
                $f[] = ['severity' => $d['risk']['verdict'] === 'malicious' ? 'critical' : 'warning', 'points' => $d['risk']['verdict'] === 'malicious' ? 30 : 15,
                    'text' => ucfirst($what)." rates {$d['risk']['verdict']} ({$d['risk']['score']}/100): ".implode('; ', $d['risk']['reasons']).'.'];
            }
            if (($d['vendors']['state'] ?? null) === 'ok' && $d['vendors']['malicious'] >= 2) {
                $f[] = ['severity' => 'critical', 'points' => 40, 'text' => ucfirst($what).": flagged malicious by {$d['vendors']['malicious']} security vendors (VirusTotal)."];
            }
            if ($d['mail']['disposable']) {
                $f[] = ['severity' => 'critical', 'points' => 30, 'text' => ucfirst($what).': this is a disposable mailbox service.'];
            }
        }
        foreach ($ips as $ip) {
            if ($ip['is_threat'] ?? false) {
                $f[] = ['severity' => 'critical', 'points' => 30, 'text' => "Hop {$ip['hop']} address {$ip['ip']} is on current threat lists."];
            } elseif (($ip['is_tor'] ?? false) || ($ip['is_proxy'] ?? false) || ($ip['is_vpn'] ?? false)) {
                $f[] = ['severity' => 'warning', 'points' => 15, 'text' => "Hop {$ip['hop']} address {$ip['ip']} is an anonymising proxy, VPN or Tor exit."];
            }
        }

        return $f;
    }

    /**
     * What the mail servers on the path add to the picture. A server with exploited
     * or critical flaws is one an attacker could be sending through.
     *
     * @return list<array{severity: string, text: string, points: int}>
     */
    private function serverFindings(array $servers): array
    {
        $f = [];
        foreach ($servers as $s) {
            $name = trim($s['software'].' '.($s['version'] ?? '')).($s['host'] ? " on {$s['host']}" : '');
            $cve = $s['cve'] ?? [];
            if (($cve['state'] ?? '') === 'vulnerable') {
                if ($cve['exploited'] > 0) {
                    $f[] = ['severity' => 'warning', 'points' => 15,
                        'text' => "{$name} has {$cve['total']} published CVEs for that version, {$cve['exploited']} of them known to be exploited in real attacks. A server like this may be compromised and used to send mail."];
                } elseif ($cve['critical'] > 0) {
                    $f[] = ['severity' => 'warning', 'points' => 10,
                        'text' => "{$name} has {$cve['total']} published CVEs for that version, {$cve['critical']} rated critical."];
                } else {
                    $f[] = ['severity' => 'info', 'points' => 0, 'text' => "{$name} has {$cve['total']} published CVEs for that version."];
                }
            }
            if (! empty($s['end_of_support']) && $s['end_of_support'] < now()->toDateString()) {
                $f[] = ['severity' => 'warning', 'points' => 10,
                    'text' => "{$name} went out of vendor support on {$s['end_of_support']} and no longer receives security fixes."];
            }
        }

        return $f;
    }

    /** dig +short with the given arguments, error lines removed. @return list<string> */
    private function lookup(array $args): array
    {
        $lines = array_map('trim', explode("\n", ($this->runner)(array_merge(['dig', '@1.1.1.1', '+short'], $args), 8)));

        return array_values(array_filter($lines, fn (string $l) => $l !== '' && ! str_starts_with($l, ';')));
    }

    /** RFC 2047 encoded words ("=?UTF-8?B?…?=") to plain text. */
    private function decode(?string $value): ?string
    {
        if ($value === null || ! str_contains($value, '=?')) {
            return $value;
        }
        // Not iconv: the character set name is the sender's, and this runs in the app
        // itself. The decoder below only converts a short list of common sets.
        return HeaderText::decodeWords($value);
    }

    private function clip(?string $value, int $max = 300): ?string
    {
        return $value === null ? null : mb_substr(trim($value), 0, $max);
    }
}
