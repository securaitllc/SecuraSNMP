<?php

namespace App\Support;

/**
 * SSRF guard for admin-supplied webhook/Slack URLs.
 *
 * Blocks loopback, link-local (incl. the 169.254.169.254 cloud-metadata
 * endpoint) and other reserved ranges, so a channel cannot be pointed at the
 * host's own services or a cloud metadata API. Private LAN ranges (RFC1918) are
 * intentionally allowed — internal webhook receivers are a legitimate on-prem
 * NOC use case.
 */
class WebhookUrl
{
    /**
     * Test seam only: replaces the DNS lookup (fn (string $host): array of IPs).
     * Never set in application code.
     */
    public static ?\Closure $resolver = null;

    public static function isSafe(?string $url): bool
    {
        return self::vet($url) !== null;
    }

    /**
     * Vet a URL and hand back the address it was judged by, so the caller can pin
     * the connection to it. Checking a name and then letting curl resolve it again
     * left a rebind window: a TTL-0 name could answer public for the check and
     * loopback for the connect.
     *
     * @return array{0: string, 1: ?string}|null [url, ip to pin]; the ip is null for
     *                                           a literal address (curl dials it as
     *                                           written) or a name that resolves to
     *                                           nothing. Null overall when unsafe.
     */
    public static function vet(?string $url): ?array
    {
        if (! $url) {
            return null;
        }

        $parts = parse_url($url);

        if (! $parts || empty($parts['scheme']) || empty($parts['host'])
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $host = trim($parts['host'], '[]');

        // An address does not have to be written as a dotted quad to be one. inet_aton
        // — which is what curl ends up using — also accepts hex (0x7f000001), octal
        // (0177.0.0.1) and short forms (127.1), and every one of them is 127.0.0.1.
        // FILTER_VALIDATE_IP rejects all of them as IPs, so they fell through to the
        // hostname path, failed to resolve, and were waved through as "not an SSRF
        // target" — while the HTTP client went straight to loopback. Canonicalise to
        // the address the client will actually dial, then judge that.
        $numeric = self::numericHostToIp($host);

        if ($numeric !== null) {
            return self::isReserved($numeric) ? null : [$url, null];
        }

        // Resolve BOTH A and AAAA so an IPv6-only rebind to ::1 / fe80:: can't slip
        // past an IPv4-only lookup. AlertNotifier re-runs this check at send time
        // (and refuses redirects), and pins the connection to the address vetted here.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isReserved($host) ? null : [$url, null];
        }

        $ips = self::resolve($host);

        // A name that resolves to nothing leaves nothing to pin, so curl would look
        // it up again on its own when it connects, outside this check. A DNS answer
        // that changes in between (empty now, 127.0.0.1 then) would pick the
        // destination. Refuse instead.
        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (self::isReserved($ip)) {
                return null;
            }
        }

        return [$url, $ips[0]];
    }

    /** Globally routable only: no private, CGNAT, loopback, link-local or reserved range. */
    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * The IPv4 address a host string denotes, if it denotes one at all.
     *
     * Follows inet_aton: one to four parts, each decimal, octal (leading 0) or hex
     * (leading 0x), with the final part absorbing the remaining low bytes. Returns
     * null for anything that is a real hostname ("1e100.net" is not a number), which
     * sends it down the DNS path instead.
     */
    private static function numericHostToIp(string $host): ?string
    {
        $parts = explode('.', $host);

        if (count($parts) > 4) {
            return null;
        }

        $values = [];

        foreach ($parts as $part) {
            if (preg_match('/^0[xX][0-9a-fA-F]{1,8}$/', $part)) {
                $values[] = hexdec(substr($part, 2));
            } elseif (preg_match('/^0[0-7]{1,11}$/', $part)) {
                $values[] = octdec($part);
            } elseif (preg_match('/^(0|[1-9][0-9]{0,9})$/', $part)) {
                $values[] = (int) $part;
            } else {
                return null;
            }
        }

        $last = array_pop($values);

        // The trailing part carries every byte the earlier parts did not name:
        // "127.1" is 127.0.0.1, so its last part may be up to 2^24-1.
        if ($last < 0 || $last >= 2 ** (8 * (4 - count($values)))) {
            return null;
        }

        $address = $last;

        foreach ($values as $index => $value) {
            if ($value > 255) {
                return null;
            }

            $address |= $value << (8 * (3 - $index));
        }

        return long2ip($address);
    }

    /** Resolve both A (IPv4) and AAAA (IPv6) records for a hostname. */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values(array_unique((self::$resolver)($host)));
        }

        $ips = gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (! empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    /** Reserved (loopback / link-local / unspecified / documentation). Private LAN is allowed. */
    private static function isReserved(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
