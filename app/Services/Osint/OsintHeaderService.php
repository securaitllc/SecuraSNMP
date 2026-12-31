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

    /**
     * Seconds one analysis may spend on live lookups. They run one after another
     * inside a web worker, and the pasted text chooses how many there are; without
     * a ceiling a handful of slow pastes could hold every worker.
     */
    public const LOOKUP_BUDGET_SECONDS = 45;

    /** No lookup starts after this moment. */
    private ?\DateTimeInterface $deadline = null;

    /** @var list<string> what was not looked up because the time ran out */
    private array $notChecked = [];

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
        $auth['recorded_at_edge'] = $this->recordedAtEdge($raw);
        $dkim = $this->dkimSignatures($headers['dkim-signature'] ?? []);

        $this->deadline = now()->addSeconds(self::LOOKUP_BUDGET_SECONDS);
        $this->notChecked = [];

        $originIp = $this->originIp($hops, $headers);
        $origin = null;
        if ($originIp) {
            $origin = $this->ips->enrich($originIp, reputation: true);
            // Reverse DNS only for the address our own server recorded as the one that
            // handed it the message. Any other address in the headers was written by the
            // sender, who could pick one whose reverse zone they watch.
            $origin['reverse_dns'] = $originIp === $this->deliveringIp($hops) && ! $this->outOfTime()
                ? ($this->lookup(['-x', $originIp])[0] ?? null)
                : null;
        }

        // The domain shown to the reader is the one worth investigating in depth.
        $senderDomain = null;
        if ($from['domain']) {
            try {
                // Quick and passive, by registrable name: no connection to the sender's
                // servers, and no lookup of a hostname they could make unique to us.
                $senderDomain = $this->outOfTime() ? null : $this->domains->enrich($from['base'], deep: false, deadline: $this->deadline);
            } catch (InvalidArgumentException $e) {
                $senderDomain = null;
            }
            // A lookup that ran out of time has gaps that would read as "nothing
            // wrong". It is dropped and reported as not checked.
            $cutShortAge = null;
            if ($this->outOfTime() && ! ($senderDomain['complete'] ?? false)) {
                // The registration date, when it was already read, is a fact and not a
                // gap: a slow name server must not be a way to hide a days-old domain.
                $cutShortAge = $senderDomain['whois']['created_days'] ?? null;
                $senderDomain = null;
                $this->notChecked[] = "the sender's domain {$from['base']}";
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
            $this->relatedFindings($relatedDomains, $pathIps, $origin === null && $pathIps === []),
            $this->capped($this->serverFindings($mailServers), 20),
        );
        if (($cutShortAge ?? null) !== null && $cutShortAge <= 30) {
            $findings[] = ['severity' => 'critical', 'points' => 35, 'text' => "The sender's domain {$from['base']} was registered only {$cutShortAge} days ago. The rest of its check ran out of time."];
        }
        if ($this->notChecked !== []) {
            // Enough to keep the verdict off "clean": what was not looked up cannot
            // be vouched for.
            array_unshift($findings, ['severity' => 'warning', 'points' => 35,
                'text' => 'The check ran out of time, so these were not checked: '.implode(', ', $this->notChecked).'. Run the check again; until then do not treat this email as safe.']);
        }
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
            'not_checked' => $this->notChecked,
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
        // The older form, still written by some mail programs: "addr@host (Full Name)".
        if (preg_match('/^([A-Za-z0-9._%+=\-]+@[A-Za-z0-9.\-]+)\s*\(([^()]*)\)\s*$/', $value, $old)) {
            $value = trim($old[2]) !== '' ? '"'.trim($old[2]).'" <'.$old[1].'>' : $old[1];
        }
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
            // 2603:10b6::/32 is Exchange Online's own backbone, between its mailbox
            // servers: the message has not reached the internet yet.
            if ($ip && ! str_starts_with(strtolower($ip), '2603:10b6:') && filter_var($ip, FILTER_VALIDATE_IP) !== false && WebhookUrl::isPublic($ip)) {
                return $ip;
            }
        }

        return null;
    }

    /** Names nobody can register (RFC 2606 / 6761): used in documentation and test samples. */
    private static function reservedName(string $base): bool
    {
        return (bool) preg_match('/(?:^|\.)(?:example|test|invalid|localhost)$|^example\.(?:com|net|org)$/i', $base);
    }

    /**
     * A second sender-check result, from a different server, that says "pass" where the
     * receiving server's own says "fail". The receiver's is the top one; anything under
     * it came with the message, so the sender wrote it to look verified.
     *
     * @return ?string the name the planted result gives itself
     */
    private function plantedResult(array $headers, array $auth): ?string
    {
        $all = $headers['authentication-results'] ?? [];
        if (count($all) < 2 || ! in_array('fail', [$auth['spf'], $auth['dkim'], $auth['dmarc']], true)) {
            return null;
        }
        $name = fn (string $h) => strtolower(trim(explode(' ', trim(explode(';', $h)[0]))[0] ?? ''));
        foreach (array_slice($all, 1) as $other) {
            $flat = preg_replace('/\([^)]*\)|"[^"]*"/', '', $other);
            if ($name($other) !== $name($all[0]) && preg_match('/;\s*(?:spf|dkim|dmarc)=pass\b/i', (string) $flat)) {
                return $name($other) ?: 'an unnamed server';
            }
        }

        return null;
    }

    private const FREE_MAIL = '/^(?:gmail|googlemail|outlook|hotmail|live|msn|yahoo|ymail|aol|icloud|me|proton|protonmail|gmx|mail|yandex|zoho|tutanota|inbox)\.(?:com|net|me|ru|co\.[a-z]{2}|[a-z]{2})$/i';

    /**
     * Brands that real phishing puts in the sender name (Nazario corpus 2024-2025 and
     * university phish bowls), with the domains their own mail comes from.
     * [name => [pattern on the readable name, squashed form or null, own domains]].
     * The squashed form is matched after look-alike letters are folded and everything
     * but letters is removed, so "Geek<>Squad", "Weiis Fargo" and "NET FLIX" still match;
     * only names long and odd enough not to sit inside ordinary words have one.
     */
    private const BRANDS = [
        'Microsoft' => ['/\b(?:microsoft|office ?365|sharepoint|onedrive|one-drive)\b/i', 'microsoft', ['microsoft.com', 'office.com', 'office365.com', 'microsoftonline.com', 'sharepointonline.com', 'outlook.com', 'live.com', 'linkedin.com']],
        'Apple' => ['/\bapple (?:id|support|store|pay|account|care)\b|\bicloud\b|^apple$/i', null, ['apple.com', 'icloud.com']],
        'PayPal' => ['/\bpaypal\b/i', 'paypal', ['paypal.com']],
        'DocuSign' => ['/\bdocusign\b/i', 'docusign', ['docusign.com', 'docusign.net']],
        'Amazon' => ['/\bamazon\b|\bprime (?:membership|notification|video)\b/i', null, ['amazon.com', 'amazonses.com', 'amazonaws.com', 'primevideo.com', 'audible.com']],
        'Google' => ['/\bgoogle\b|\bgmail (?:team|support)\b/i', null, ['google.com', 'gmail.com', 'googlemail.com', 'youtube.com']],
        'Duo' => ['/\bduo (?:security|mobile)\b/i', null, ['duosecurity.com', 'duo.com', 'cisco.com']],
        'Workday' => ['/\bworkday\b/i', null, ['workday.com', 'myworkday.com']],
        'Dropbox' => ['/\bdropbox\b/i', 'dropbox', ['dropbox.com', 'dropboxmail.com']],
        'Adobe' => ['/\badobe\b/i', null, ['adobe.com', 'adobesign.com', 'echosign.com']],
        'WeTransfer' => ['/\bwe ?transfer\b/i', 'wetransfer', ['wetransfer.com']],
        'Netflix' => ['/\bnetflix\b/i', 'netflix', ['netflix.com']],
        'Geek Squad' => ['/\bgeek ?squad\b/i', 'geeksquad', ['bestbuy.com', 'geeksquad.com']],
        'Norton' => ['/\bnorton(?: ?life ?lock| 360| security| antivirus)?\b|\blifelock\b/i', 'nortonlifelock', ['norton.com', 'nortonlifelock.com', 'lifelock.com', 'gendigital.com']],
        'McAfee' => ['/\bmcafee\b/i', 'mcafee', ['mcafee.com']],
        'Wells Fargo' => ['/\bwells ?fargo\b/i', 'wellsfargo', ['wellsfargo.com', 'wf.com']],
        'Chase' => ['/\bchase (?:bank|online|alert\w*|secure|fraud|card)\b|\bjpmorgan\b/i', null, ['chase.com', 'jpmorgan.com', 'jpmorganchase.com', 'jpmchase.com']],
        'Bank of America' => ['/\bbank of america\b|\bboa\b/i', 'bankofamerica', ['bankofamerica.com', 'bofa.com']],
        'Fifth Third Bank' => ['/\bfifth third\b/i', 'fifththird', ['53.com']],
        'DHL' => ['/\bdhl\b/i', null, ['dhl.com', 'dhl.de']],
        'FedEx' => ['/\bfedex\b/i', 'fedex', ['fedex.com']],
        'UPS' => ['/\bups (?:delivery|tracking|notification|express|support|my choice)\b|^ups$/i', null, ['ups.com']],
        'USPS' => ['/\busps\b/i', null, ['usps.com', 'usps.gov']],
        'AliExpress' => ['/\baliexpress\b/i', 'aliexpress', ['aliexpress.com', 'alibaba.com']],
        'MetaMask' => ['/\bmetamask\b/i', 'metamask', ['metamask.io', 'consensys.io']],
        'Coinbase' => ['/\bcoinbase\b/i', 'coinbase', ['coinbase.com']],
        'Walmart' => ['/\bwalmart\b/i', 'walmart', ['walmart.com']],
        'Costco' => ['/\bcostco\b/i', 'costco', ['costco.com']],
        'Capital One' => ['/\bcapital ?one\b/i', 'capitalone', ['capitalone.com']],
        'American Express' => ['/\bamerican express\b|\bamex\b/i', 'americanexpress', ['americanexpress.com', 'aexp.com']],
        'Citibank' => ['/\bciti ?bank\b/i', 'citibank', ['citi.com', 'citibank.com']],
        'QuickBooks' => ['/\bquickbooks\b|\bintuit\b/i', 'quickbooks', ['intuit.com', 'quickbooks.com']],
        'Venmo' => ['/\bvenmo\b/i', 'venmo', ['venmo.com']],
        'Zelle' => ['/\bzelle\b/i', null, ['zellepay.com', 'zelle.com']],
        'Binance' => ['/\bbinance\b/i', 'binance', ['binance.com']],
        'Trust Wallet' => ['/\btrust ?wallet\b/i', 'trustwallet', ['trustwallet.com']],
        'Facebook' => ['/\bfacebook\b|\bmeta (?:business|support|ads)\b/i', 'facebook', ['facebook.com', 'facebookmail.com', 'meta.com', 'fb.com']],
        'Instagram' => ['/\binstagram\b/i', 'instagram', ['instagram.com', 'facebookmail.com']],
        'Spotify' => ['/\bspotify\b/i', 'spotify', ['spotify.com']],
        'eBay' => ['/\bebay\b/i', null, ['ebay.com']],
        'IRS' => ['/\birs\b|\binternal revenue service\b/i', null, ['irs.gov']],
        'E-ZPass' => ['/\be-?z ?pass\b/i', 'ezpass', ['ezpassnj.com', 'e-zpassny.com', 'ezpass.com']],
        'Xfinity' => ['/\bxfinity\b|\bcomcast\b/i', 'xfinity', ['xfinity.com', 'comcast.com', 'comcast.net']],
        'AT&T' => ['/\bat&t\b/i', null, ['att.com', 'att.net']],
        'Verizon' => ['/\bverizon\b/i', 'verizon', ['verizon.com', 'verizonwireless.com', 'verizon.net']],
        'GoDaddy' => ['/\bgodaddy\b/i', 'godaddy', ['godaddy.com']],
        'Roundcube' => ['/\bround ?cube\b/i', 'roundcube', ['roundcube.net']],
        'cPanel' => ['/\bcpanel\b/i', 'cpanel', ['cpanel.net', 'cpanel.com']],
        'M&T Bank' => ['/\bm ?& ?t (?:bank|alerts?)\b|\bm&t\b/i', null, ['mtb.com', 'mandtbank.com']],
        'SiriusXM' => ['/\bsirius ?xm\b/i', 'siriusxm', ['siriusxm.com']],
        'Peacock' => ['/\bpeacock (?:tv|membership|premium)\b/i', null, ['peacocktv.com', 'nbcuni.com']],
        'Disney+' => ['/\bdisney ?(?:\+|plus)/i', null, ['disneyplus.com', 'disney.com']],
        'Charles Schwab' => ['/\bschwab\b/i', 'charlesschwab', ['schwab.com']],
        'Naukri' => ['/\bnaukri/i', null, ['naukri.com', 'naukrigulf.com']],
        'Emirates Post' => ['/\bemirates post\b/i', null, ['emiratespost.ae']],
    ];

    /** Letters of other alphabets that look like Latin ones ("WеllsFаrgо" is partly Cyrillic). */
    private const LOOKALIKE = ['а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'х' => 'x', 'у' => 'y', 'і' => 'i', 'ѕ' => 's', 'ј' => 'j', 'һ' => 'h', 'ԁ' => 'd', 'ӏ' => 'l', 'в' => 'b', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'т' => 't',
        'ο' => 'o', 'α' => 'a', 'ε' => 'e', 'ι' => 'i', 'ρ' => 'p', 'τ' => 't', 'ν' => 'v', 'κ' => 'k'];

    /** Readable form of a display name or subject: encoded words opened, look-alike letters folded. */
    private static function readable(?string $text): string
    {
        $t = (string) $text;
        // Senders write encoded words wrongly on purpose (a space inside), so mail
        // filters skip them while mail programs still show the name.
        $t = preg_replace_callback('/=\?[\w-]+\?([QB])\?(.*?)\?=/i', fn ($m) => strtoupper($m[1]) === 'B'
            ? (string) base64_decode($m[2]) : quoted_printable_decode(str_replace('_', ' ', $m[2])), $t);

        return trim(strtr((string) $t, self::LOOKALIKE));
    }

    /** Real words one letter from a brand, in squashed form (see squash()). */
    private const NEAR_BRAND_WORDS = ['flnance', 'horlzon', 'verlzon'];

    /** Characters that print nothing: zero-width spaces and joiners, BOMs, tag and variation selectors. */
    private const INVISIBLE = '/[\x{00AD}\x{034F}\x{180E}\x{200B}-\x{200F}\x{2060}-\x{2064}\x{FEFF}\x{E0000}-\x{E007F}\x{E0100}-\x{E01EF}]/u';

    /** Text as a filter should compare it: invisible characters gone, accents off the letters. */
    private static function fold(string $text): string
    {
        $t = (string) preg_replace(self::INVISIBLE, '', $text);
        if (class_exists(\Normalizer::class) && ($n = \Normalizer::normalize($t, \Normalizer::FORM_D)) !== false) {
            $t = (string) preg_replace('/\p{Mn}+/u', '', $n);
        }

        return $t;
    }

    /**
     * Invisible characters between two letters. Phishing breaks up words it expects
     * filters to look for ("Am<tag>az<tag>on", "C<zwsp>h<zwsp>arles"); a person typing a
     * name never puts them there. Latin letters only: Persian and Indic scripts use
     * joiners between letters as part of ordinary spelling, and emoji between emoji.
     */
    private static function hidesCharacters(string $text): bool
    {
        return (bool) preg_match('/[A-Za-z]'.substr(self::INVISIBLE, 1, -2).'+[A-Za-z]/u', strtr($text, self::LOOKALIKE));
    }

    /** Letters only, with the digit and letter swaps phishing uses undone (0/o, 1/l/i, 3/e, 5/s). */
    private static function squash(string $text): string
    {
        return strtr(preg_replace('/[^a-z0-9]/', '', strtolower($text)), ['0' => 'o', '1' => 'l', '3' => 'e', '5' => 's', 'i' => 'l']);
    }

    /** The brand a piece of text claims, unless the address is on one of that brand's own domains. */
    private static function claimedBrand(string $text, string $base): ?string
    {
        $text = self::fold($text);
        $squashed = self::squash($text);
        // One letter off a brand name, as a word of its own ("Nettlix"): a typo nobody
        // makes in their own company's name.
        $words = array_filter(array_map([self::class, 'squash'], preg_split('/[^\p{L}\p{N}]+/u', $text) ?: []), fn ($w) => strlen($w) >= 6);
        $label = explode('.', $base)[0];
        foreach (self::BRANDS as $brand => [$pattern, $squash, $domains]) {
            // Same length, one letter swapped ("Nettlix"); not a plural, and not a real
            // word that happens to sit one letter from a brand ("finance", "binance").
            $near = $squash !== null && strlen(self::squash($squash)) >= 6
                && array_filter($words, fn ($w) => $w !== self::squash($squash) && strlen($w) === strlen(self::squash($squash))
                    && levenshtein($w, self::squash($squash)) === 1 && ! in_array($w, self::NEAR_BRAND_WORDS, true)) !== [];
            if (! preg_match($pattern, $text) && ! ($squash !== null && str_contains($squashed, self::squash($squash))) && ! $near) {
                continue;
            }
            // paypal.de, amazon.co.uk: the brand's own name as the registered label.
            if (in_array($base, $domains, true) || in_array($label, array_map(fn ($d) => explode('.', $d)[0], $domains), true)) {
                return null;
            }

            return $brand;
        }

        return null;
    }

    /**
     * A sender name that claims to be someone the address does not back up. Every rule
     * here is a pattern counted in real phishing: the Nazario corpus (2024-2025, 884
     * messages, most of them passing SPF, DKIM and DMARC) and university phish bowls.
     * Passing sender checks says only that the address's domain sent the message.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private function identityClaims(array $from, array $to, ?string $subject): array
    {
        $raw = (string) ($from['display'] ?? '');
        $name = self::readable($raw);
        $base = (string) ($from['base'] ?? '');
        $recipientDomain = $to['base'] ?? null;
        if ($base === '' || ($recipientDomain && $base === $recipientDomain)) {
            return [];
        }
        $out = [];
        $free = (bool) preg_match(self::FREE_MAIL, $base);
        $local = strtolower((string) strstr((string) $from['address'], '@', true));
        $toLocal = strtolower((string) strstr((string) ($to['address'] ?? ''), '@', true));
        $own = $recipientDomain ? explode('.', $recipientDomain)[0] : '';
        $namesUs = strlen($own) >= 6 && stripos($name, $own) !== false;
        // "ITMaintenance", "ServerReport": split run-together words before matching.
        $plain = (string) preg_replace(['/_+/', '/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '/\s+/'], [' ', ' ', ' '], self::fold($name));
        $exec = (bool) preg_match('/\b(?:c[efoit]o|ciso|chief \w+ officer|president|vice president|vp|chairman|chancellor|provost|dean|managing director|general counsel|owner|founder)\b/i', $plain)
            || (bool) preg_match('/^(?:ceo|cfo|coo|president|chairman|director|executive)\b/', $local);
        $dept = (bool) preg_match('/\b(?:it (?:department|support|team|service desk|help ?desk)|help ?desk|service desk|support team|human resources|hr|payroll|acc(?:oun)?ts? payable|accounts? department|finance (?:&|and) accounts|(?:network |it )?security team|administrator|admin(?: team)?|career (?:services|opportunities))\b/i', $plain);
        // The mailbox's own machinery: only the recipient's mail system writes as these.
        // A real bounce: "Mail Delivery System" from the remote server's own mailer-daemon.
        $bounce = in_array($local, ['mailer-daemon', 'postmaster'], true) && preg_match('/^mail delivery (?:system|subsystem)$/i', trim($name));
        $system = ! $bounce && (bool) preg_match('/\b(?:web ?mail|round ?cube|cpanel|e?-?mail(?:box)? (?:support|admin\w*|server|delivery|team|service|system|security|notification)|server (?:admin\w*|notification|support|alert)|system (?:admin\w*|notification|alert)|postmaster|mailer[- ]daemon|quarantine|support (?:center|centre|mail)|e?-?mail notice|it maintenance|server report|trusted server|live service|administradores? de(?:l)? correo|administrateur (?:de )?messagerie)\b/i', $plain);
        $where = $free ? "a free {$base} mailbox" : "outside your organisation ({$base})";
        $brand = $name !== '' ? self::claimedBrand($name, $base) : null;

        if ($name !== '' && $raw !== $name && preg_match('/[^\x00-\x7F]/', $raw) && preg_match('/[A-Za-z]/', $raw) && strtr($raw, self::LOOKALIKE) !== $raw && ! preg_match('/=\?/', $raw)) {
            $out[] = ['critical', 70, "The name shown, \"{$raw}\", mixes ordinary letters with look-alike letters from another alphabet. That is done to slip a known name past filters; a real sender has no reason to."];
        }
        foreach (['name shown' => $raw, 'subject' => (string) $subject] as $where_ => $text) {
            if (self::hidesCharacters(self::readable($text))) {
                $out[] = ['critical', 70, "The {$where_} hides invisible characters between its letters. That is done to break up words so filters do not recognise them; nobody typing a real name or subject does it."];
                break;
            }
        }
        if ($exec && $namesUs) {
            $out[] = ['critical', 70, "The name shown, \"{$name}\", claims to be an executive of your own organisation, but the message comes from {$where}. This is what executive impersonation looks like. Verify by phone or in person before acting."];
        } elseif ($dept && $namesUs) {
            $out[] = ['critical', 70, "The name shown, \"{$name}\", claims to be an internal department of your own organisation, but the message comes from {$where}."];
        } elseif ($brand) {
            $out[] = $free
                ? ['critical', 70, "The name shown, \"{$name}\", claims to be {$brand}, but the message comes from a free {$base} mailbox. {$brand} does not write from one."]
                : ['warning', 35, "The name shown, \"{$name}\", claims to be {$brand}, but the address is on {$base}, which is not a {$brand} domain."];
        } elseif ($free && ($exec || $dept || $system)) {
            $out[] = ['critical', 70, "The name shown, \"{$name}\", claims an official role, but the message comes from a free {$base} mailbox. Organisations do not run their IT, HR, payroll or leadership mail from one."];
        } elseif ($system) {
            $out[] = ['warning', 35, "The name shown, \"{$name}\", poses as your mail system, but the message comes from {$where}. Notices about your mailbox come from your own organisation's addresses."];
        } elseif ($namesUs) {
            $out[] = ['warning', 35, "The name shown, \"{$name}\", uses your organisation's name, but the message comes from {$where}."];
        } elseif ($exec || $dept) {
            $out[] = ['warning', 35, "The name shown, \"{$name}\", claims a senior or official role, and the message comes from {$where}. Passing sender checks only confirm that domain. Verify the person through a known channel."];
        }
        // A free mailbox named after your organisation: "barbaraburellucedu@gmail.com" for uc.edu.
        if ($free && $recipientDomain && strlen($squashed = str_replace('.', '', $recipientDomain)) >= 5 && str_contains($local, $squashed)) {
            $out[] = ['critical', 70, "The address {$from['address']} is a free mailbox named to look like {$recipientDomain}. It is not one of your organisation's addresses."];
        }
        // Bulk phishing fills the sender name from the address it is mailing.
        if ($name !== '' && $toLocal !== '' && strlen($toLocal) >= 3 && (strcasecmp($name, $toLocal) === 0 || strcasecmp($name, (string) $to['address']) === 0 || ($own !== '' && strcasecmp($name, $own) === 0) || strcasecmp($name, (string) $recipientDomain) === 0)) {
            $out[] = ['warning', 35, "The name shown, \"{$name}\", is your own mailbox or domain name, on a message from {$where}. Mass phishing fills the sender name in from the address it is sending to."];
        }
        if (preg_match('/(?:\+?\d[\s().-]*){10,}/', $name)) {
            $out[] = ['warning', 35, "The name shown, \"{$name}\", carries a phone number. That is how callback scams work: the message exists to make you call it."];
        }
        $subj = self::readable($subject);
        if (! $brand && $subj !== '' && ($sb = self::claimedBrand($subj, $base))) {
            // A brand in the subject is news as often as fraud ("How Microsoft plans...").
            // With a bill, a block or a verification in the same subject it is a claim.
            $out[] = $this->lureSubject($subject) !== null
                ? ['warning', 35, "The subject is about your {$sb} account or payment, but the message does not come from a {$sb} domain ({$base})."]
                : ['info', 20, "The subject names {$sb}, but the message does not come from a {$sb} domain ({$base})."];
        }
        // "Parcel Delivery Services", "Express delivery": a courier with no courier's domain.
        if (! $brand && preg_match('/\b(?:parcel|package|pacakage|express|courier|shipping) ?(?:delivery|notification|services?|tracking)\b|\bdelivery (?:services?|notification|team)\b|\btrack(?: ?&| and)? ?trace\b/i', $plain)) {
            $out[] = ['warning', 35, "The name shown, \"{$name}\", poses as a delivery service, but the message comes from {$where}, not a courier's domain."];
        }
        // "jose, your mailbox on monkey.org": the subject is built from the recipient's address.
        // (Not the bare mailbox name: mailing lists put theirs in every subject.)
        if ($subj !== '' && (($recipientDomain && stripos($subj, $recipientDomain) !== false) || (! empty($to['address']) && stripos($subj, (string) $to['address']) !== false))) {
            $out[] = ['info', 20, 'The subject is built from your own address or domain, as automated phishing does to look personal.'];
        }
        if (preg_match('/\.(?:best|club|top|xyz|icu|click|cfd|sbs|buzz|rest|monster|quest|cyou|bond|biz\.id|it\.com)$/i', $base)) {
            $out[] = ['info', 10, "The sender's domain {$base} is on a low-cost ending that throwaway phishing domains favour. Many honest sites use them too."];
        }

        return $out;
    }

    /**
     * Subject wording that real reported phishing keeps reusing. Weak on its own (real
     * mail says "urgent" too), so it only adds weight to mail from outside.
     */
    private function lureSubject(?string $subject): ?string
    {
        $s = self::readable($subject);
        foreach ([
            'account verification or termination' => '/\b(?:verify|re-?verify|verification|validate|terminat\w+|deactivat\w+|desactivad\w+|suspend\w*|restor\w+|will be (?:closed|deleted))\b.*\b(?:account|mailbox|e-?mail|office ?365|microsoft|membership|membres\w+)\b|\b(?:account|mailbox|e-?mail|office ?365|membership|membres\w+)\b.*\b(?:verify|re-?verify|verification|terminat\w+|deactivat\w+|desactivad\w+|suspend\w*|restor\w+)\b|\b(?:security check|unrecognized sign-?in|unusual (?:sign-?in|activity)|account access|account alerts?)\b/i',
            'password or mailbox expiry' => '/\bpassword\b.*\b(?:expir\w+|notification)|\baccess[ _]expir\w+|\bhas been deactivated\b|\b(?:mailbox|storage)\b.*\b(?:full|quota|max\w*|exceed\w*)\b|\bheld messages\b|\bquarantin\w+|\bcuarentena\b|\bmis en quarantaine\b|\blicen[sc]es? ha(?:s|ve) expired\b|\bmail (?:server|delivery) (?:notification|failed)\b|\bwebmail update\b/i',
            'pressure to act now' => '/\b(?:immediate(?:ly)? (?:action|attention)|attention is needed|act now|take action now|prompt response|action required|urgent|restoration needed)\b/i',
            'unsolicited job offer' => '/\b(?:part[- ]?time|remote|work[- ]?study|work and (?:study|earn)|personal assistant|administrative assistant)\b.*\b(?:job|position|opportunit\w+|role)\b|\b(?:job (?:offer|alert|opportunity)|vacancy notice|urgent hiring|new hiring)\b/i',
            'payroll, invoice or payment document' => '/\b(?:unpaid|(?:final|payment) reminder|bill(?:ing)? (?:problem|issue|failed)|payroll|direct deposit|compensation|refund payment|wire transfer|remittance(?: advice)?|payment received|overdue invoices?|pro-?form\w+ invoice|review invoice|soa\b|membership is renewing|renewal (?:notice|confirmation)|order confirmation|receipt for (?:your )?order|payment (?:completed|swift|has been received)|you sent a .{0,12}payment|request for quot\w+|rfq|tax statement|billing service|subscription is expiring)\b/i',
            'shared file' => '/\b(?:shared (?:a |an )?(?:file|document|item)|(?:item|document|file) shared with you|files? (?:were|was) sent to you|sent you (?:a |\d+ )?(?:file|document)s?)\b/i',
            'missed delivery' => '/\b(?:missed you|schedule your (?:next )?delivery|package is (?:ready|waiting|on hold)|delivery (?:attempt|failed|notification))\b/i',
            'quick favour request' => '/\b(?:quick request|are you (?:free|available)|new request)\b/i',
        ] as $what => $pattern) {
            if (preg_match($pattern, $s)) {
                return $what;
            }
        }

        return null;
    }

    /**
     * Was the sender-check result written by the server that took the message in?
     *
     * A receiving server writes its result ABOVE its own Received line, naming the
     * address it took the message from ("spf=pass (sender IP is 205.220.178.108)", and
     * under it "Received: from ... (205.220.178.108) by ...protection.outlook.com").
     * Anything the sender wrote sits below that line. So a result that names an address
     * is the receiver's own only when a Received line for that address follows it.
     * Microsoft 365's wording only ("sender IP is"): Gmail writes its result below its
     * own Received line, so position proves nothing there.
     *
     * @return ?bool null when the result names no address, so there is nothing to check
     */
    private function recordedAtEdge(string $raw): ?bool
    {
        $raw = str_replace("\r\n", "\n", $raw);
        if (! preg_match('/^authentication-results:.*(?:\n[ \t].*)*/mi', $raw, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $result = preg_replace('/\s+/', ' ', $m[0][0]);
        if (! preg_match('/\bsender IP is ([0-9a-f:.]{3,45}?)[) ]/i', $result, $ip) || filter_var($ip[1], FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $after = substr($raw, $m[0][1] + strlen($m[0][0]));
        preg_match_all('/^received:.*(?:\n[ \t].*)*/mi', $after, $lines);
        foreach ($lines[0] as $line) {
            if (preg_match('/(?<![0-9a-f:.])'.preg_quote($ip[1], '/').'(?![0-9a-f:.])/i', $line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the message never left Exchange Online. "AuthAs: Internal" is a header
     * like any other, so the path has to agree: every server that took the message is
     * an Exchange mailbox server (never the *.protection.outlook.com edge that takes
     * mail from outside), and every address is Exchange's own or not public.
     */
    private function insideExchange(array $hops, array $headers): bool
    {
        if ($hops === [] || strcasecmp(trim($headers['x-ms-exchange-organization-authas'][0] ?? ''), 'Internal') !== 0) {
            return false;
        }
        foreach ($hops as $h) {
            $ip = strtolower((string) ($h['ip'] ?? ''));
            $own = str_starts_with($ip, '2603:10b6:') || $ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false || ! WebhookUrl::isPublic($ip);
            foreach ([$h['from'] ?? '', $h['by'] ?? ''] as $name) {
                $own = $own && ($name === '' || str_ends_with(strtolower((string) $name), '.prod.outlook.com'));
            }
            if (! $own || ($h['by'] ?? '') === '') {
                return false;
            }
        }

        return true;
    }

    /** @return list<array{severity: string, text: string, points: int}> */
    private function findings(array $s, array $auth, array $dkim, array $hops, ?array $origin, ?array $domain, array $headers): array
    {
        $f = [];
        $add = function (string $severity, int $points, string $text) use (&$f) {
            $f[] = compact('severity', 'points', 'text');
        };
        $from = $s['from'];

        if ($planted = $this->plantedResult($headers, $auth)) {
            $add('critical', 40, "A second sender-check result, from {$planted}, says the message passed, while the receiving server's own result says it failed. The receiving server is the one to believe: the other was added by the sender to look verified.");
        }
        $to = $this->address($headers['to'][0] ?? '');
        $toBase = $to['base'];
        foreach ($this->identityClaims($from, $to, $s['subject']) as $claim) {
            $add(...$claim);
        }
        if ($from['base'] && $from['base'] !== $toBase && ($lure = $this->lureSubject($s['subject']))) {
            // Nobody's bank, courier or mail system writes from a free mailbox.
            preg_match(self::FREE_MAIL, (string) $from['base'])
                ? $add('warning', 35, "The subject reads like an official notice ({$lure}), but the message comes from a free {$from['base']} mailbox.")
                : $add('info', 15, "The subject uses wording common in phishing ({$lure}). On its own this proves nothing; weigh it with the other findings.");
        }
        // A result the receiving server did not write is the sender's own claim.
        if (($auth['recorded_at_edge'] ?? null) === false) {
            $add('warning', 35, 'The sender-check result in these headers was not written by the server that received the message: it names a sending address that no receiving server on the path took the message from. Treat the SPF, DKIM and DMARC results shown as unconfirmed.');
        }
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
        // Mail between two mailboxes of one Microsoft 365 organisation never leaves
        // Exchange: it is not signed and no SPF runs, and Microsoft records exactly
        // "dkim=none; dmarc=none". That is not an unconfirmed sender.
        $inside = $this->insideExchange($hops, $headers) && ! $auth['spf']
            && in_array($auth['dkim'], [null, 'none'], true) && in_array($auth['dmarc'], [null, 'none'], true);
        if ($inside && $recorded) {
            $add('info', 0, 'Internal message: it went from one mailbox to another inside your own Microsoft 365 organisation and never crossed the internet, so SPF, DKIM and DMARC do not apply to it.');
        }
        if ($recorded && ! $inside && $from['base'] && ! $tied && $auth['dmarc'] !== 'fail' && ! in_array($auth['compauth'] ?? null, ['pass', 'fail'], true)) {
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
            // One bad answer about the sending address decides the verdict on its own.
            $lists = $origin['blocklists'] ?? [];
            $ts = $origin['threat_score'] ?? null;
            if ($origin['is_threat'] ?? false) {
                $what = array_filter([($origin['is_attacker'] ?? false) ? 'known attacker' : null, ($origin['is_abuser'] ?? false) ? 'known abuser' : null,
                    $lists !== [] ? 'listed on '.implode(', ', array_slice($lists, 0, 4)) : null]);
                $add('critical', 70, "The originating IP {$origin['ip']} is on current threat lists".($what ? ' ('.implode('; ', $what).')' : '').'.');
            } elseif ($ts !== null && $ts >= 70) {
                $add('critical', 70, "The originating IP {$origin['ip']} has a threat score of {$ts}/100 (ipdata).");
            } elseif ($lists !== []) {
                $add('warning', 35, "The originating IP {$origin['ip']} is listed on ".implode(', ', array_slice($lists, 0, 4)).'.');
            } elseif ($ts !== null && $ts >= 35) {
                $add('warning', 35, "The originating IP {$origin['ip']} has a threat score of {$ts}/100 (ipdata).");
            }
            $vt = $origin['vendors'] ?? [];
            if (($vt['state'] ?? null) === 'ok' && $vt['malicious'] >= 2) {
                $add('critical', 70, "The originating IP {$origin['ip']} is flagged malicious by {$vt['malicious']} security vendors (VirusTotal).");
            } elseif (($vt['state'] ?? null) === 'ok' && $vt['malicious'] + $vt['suspicious'] >= 1) {
                $add('warning', 35, 'The originating IP '.$origin['ip'].' is flagged by '.($vt['malicious'] + $vt['suspicious']).' security vendor(s) (VirusTotal).');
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
        // Only when nothing on the path is a real internet address either. A reserved
        // name on mail that came from a real address is not a sample: anyone can type
        // one in a From line, and it must not switch the checks below off.
        if ($domain && $origin === null && self::reservedName($domain['base'])) {
            $add('info', 0, "{$domain['base']} is a name reserved for documentation and tests, so this is a sample, not real mail. Registration and reputation checks do not apply to it.");
        } elseif ($domain) {
            // A recorded "pass" the domain could not have earned. No receiving server
            // passes DMARC for a domain that publishes no DMARC record, or passes
            // anything for a domain nobody has registered: the result was written by
            // someone else, or copied from another message.
            $passes = array_keys(array_filter(['SPF' => $auth['spf'] === 'pass', 'DKIM' => $auth['dkim'] === 'pass', 'DMARC' => $auth['dmarc'] === 'pass']));
            if ($passes !== [] && ($domain['whois']['registered'] ?? null) === false) {
                $add('critical', 70, 'The headers record '.implode(', ', $passes)." passing for {$domain['base']}, but that domain is not registered. No mail server could have checked it: the result is forged.");
            } elseif ($auth['dmarc'] === 'pass' && ($domain['dns']['ns'] ?? []) !== [] && ! ($domain['dns']['dmarc'] ?? null)) {
                $add('warning', 35, "The headers record DMARC passing, but {$domain['base']} publishes no DMARC record. A receiving server has nothing to pass: do not rely on the results shown.");
            }
            $v = $domain['risk']['verdict'];
            if ($v !== 'clean') {
                // The email is never rated milder than the domain that sent it.
                $add($v === 'malicious' ? 'critical' : 'warning', $v === 'malicious' ? 70 : 35,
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
            if ($this->outOfTime()) {
                $this->notChecked[] = strtolower($role)." {$domain}";
                $out[] = ['role' => $role, 'domain' => $domain, 'checked' => false];

                continue;
            }
            try {
                // Vendor reputation for the first two only: VirusTotal's free tier
                // allows four lookups a minute, and the sender's domain takes one.
                $r = $this->domains->enrich($domain, deep: false, reputation: count($out) < 2, deadline: $this->deadline);
            } catch (\Throwable $e) {
                $out[] = ['role' => $role, 'domain' => $domain, 'checked' => false];

                continue;
            }
            if (! $r['complete']) {
                $this->notChecked[] = strtolower($role)." {$domain}";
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
        $skipped = 0;
        $seen = [$originIp => true];
        foreach ($hops as $i => $hop) {
            $ip = $hop['ip'];
            if (! $ip || isset($seen[$ip]) || ! WebhookUrl::isPublic($ip) || count($out) + $skipped >= 3) {
                continue;
            }
            $seen[$ip] = true;
            if ($this->outOfTime()) {
                $skipped++;
                $this->notChecked[] = 'hop '.($i + 1)." address {$ip}";

                continue;
            }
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
            $twin = $plain($label) === $plain($own) || levenshtein($plain($label), $plain($own)) <= (strlen($own) >= 8 ? 2 : 1);
            if ($domain === $recipientDomain) {
                continue;
            }
            // Your name as a part of its own ("secure-massey"), or a long distinctive name
            // inside another ("masseyservices-pay"), is built to pass for you.
            $built = str_contains($label, $own) && (strlen($own) >= 8 || preg_match('/(?:^|-)'.preg_quote($own, '/').'(?:-|$)/', $label));
            if ($twin || $built) {
                $f[] = ['severity' => 'critical', 'points' => 70,
                    'text' => "The {$role} uses {$domain}, which imitates your own domain {$recipientDomain} but is not it."];
            } elseif (strlen($own) >= 6 && str_contains($label, $own)) {
                // "secure-massey.com" is built on your name; "linuxmafia.com" mailing
                // linux.ie is just another word that starts the same. A warning, not a verdict.
                $f[] = ['severity' => 'warning', 'points' => 35,
                    'text' => "The {$role} uses {$domain}, which contains your own domain's name ({$own}) but is not your domain. Check it is a company you deal with."];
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
    private function relatedFindings(array $domains, array $ips, bool $sample = false): array
    {
        $f = [];
        foreach ($domains as $d) {
            $what = strtolower($d['role'])." {$d['domain']}";
            if (! $d['checked']) {
                $f[] = ['severity' => 'info', 'points' => 0, 'text' => ucfirst($what).': this domain could not be checked.'];

                continue;
            }
            if ($d['registered'] === false && ! ($sample && self::reservedName((string) ($d['base'] ?? '')))) {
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

    /** True once this analysis has used up its time for live lookups. */
    private function outOfTime(): bool
    {
        return $this->deadline !== null && now()->gte($this->deadline);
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
