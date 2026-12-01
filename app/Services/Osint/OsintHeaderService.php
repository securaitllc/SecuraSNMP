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
    public const MAX_BYTES = 200_000;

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

    public function analyze(string $raw): array
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new InvalidArgumentException('That is too large to be an email header block.');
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
            $origin['reverse_dns'] = $this->lookup(['-x', $originIp])[0] ?? null;
        }

        // The domain shown to the reader is the one worth investigating in depth.
        $senderDomain = null;
        if ($from['domain']) {
            try {
                $senderDomain = $this->domains->enrich($from['domain']);
            } catch (InvalidArgumentException $e) {
                $senderDomain = null;
            }
        }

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

        $findings = array_merge(
            $this->findings($summary, $auth, $dkim, $hops, $origin, $senderDomain, $headers),
            $this->serverFindings($mailServers),
        );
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
            'findings' => array_map(fn (array $f) => ['severity' => $f['severity'], 'text' => $f['text']], $findings),
            'risk' => ['score' => $score, 'verdict' => $verdict],
        ];
    }

    /**
     * Header name (lower-case) → values in the order they appear, top first.
     * Folded lines (continuations starting with whitespace) are joined; anything after
     * the first blank line is the message body and is ignored.
     *
     * @return array<string, list<string>>
     */
    private function parse(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", ltrim($raw));
        $block = explode("\n\n", $raw, 2)[0];
        $unfolded = preg_replace('/\n[ \t]+/', ' ', $block) ?? $block;

        $out = [];
        foreach (explode("\n", $unfolded) as $line) {
            if (preg_match('/^([A-Za-z0-9-]{1,80}):\s*(.*)$/', $line, $m)) {
                $out[strtolower($m[1])][] = trim($m[2]);
            }
        }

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
        $result = fn (string $k) => preg_match('/\b'.$k.'\s*=\s*([a-z]+)/i', $top, $m) ? strtolower($m[1]) : null;

        $spf = $result('spf');
        if (! $spf && preg_match('/^\s*([a-z]+)/i', $headers['received-spf'][0] ?? '', $m)) {
            $spf = strtolower($m[1]);
        }

        return [
            'spf' => $spf,
            'dkim' => $result('dkim'),
            'dmarc' => $result('dmarc'),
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
            $txt = implode('', $this->lookup([$selector.'._domainkey.'.$domain, 'TXT']));
            $out[] = [
                'domain' => $domain,
                'selector' => $selector,
                'key_published' => stripos($txt, 'p=') !== false && ! preg_match('/p=\s*("|;|$)/i', $txt),
            ];
        }

        return $out;
    }

    /** The first public address on the path: where the message entered the internet. */
    private function originIp(array $hops, array $headers): ?string
    {
        $claimed = trim($headers['x-originating-ip'][0] ?? '', " []\t");
        $candidates = array_merge([$claimed], array_column($hops, 'ip'));
        foreach ($candidates as $ip) {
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
        if (in_array($auth['spf'], ['fail', 'softfail'], true)) {
            $add('warning', 20, "SPF {$auth['spf']}: the sending server is not one the domain authorises.");
        }
        if ($auth['dkim'] === 'fail') {
            $add('warning', 20, 'DKIM failed: the signature did not match, so the message was altered or the signature is forged.');
        }
        if (! $auth['spf'] && ! $auth['dkim'] && ! $auth['dmarc']) {
            $add('info', 5, 'No SPF, DKIM or DMARC result is recorded in these headers, so the receiving server\'s judgement is unknown.');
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
            if (! $d['key_published']) {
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
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return $decoded === false ? $value : $decoded;
    }

    private function clip(?string $value, int $max = 300): ?string
    {
        return $value === null ? null : mb_substr(trim($value), 0, $max);
    }
}
