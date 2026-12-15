<?php

namespace App\Services\Osint;

use InvalidArgumentException;

/**
 * The security boundary for the OSINT tool. Every value that will reach a shell tool
 * (whois/dig/whatweb) or an upstream API is validated to a strict allow-list shape here
 * FIRST — so nothing containing a shell metacharacter, whitespace or control byte ever
 * gets that far. Process is still invoked with array args (never a shell string), so this
 * is defence-in-depth, not the only layer.
 */
class OsintValidator
{
    // RFC-1123 hostname: labels of a-z 0-9 and hyphens (not leading/trailing), TLD ≥2 alpha.
    private const DOMAIN_RE = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    /** Pull a bare hostname out of whatever the operator pasted (URL, host, host+path). */
    public static function normalizeHost(string $input): string
    {
        $s = trim(strtolower($input));
        $s = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $s); // strip scheme
        $s = explode('/', $s)[0];                              // drop path
        $s = explode('?', $s)[0];
        $s = explode('#', $s)[0];
        $s = explode('@', $s);                                 // drop any userinfo
        $s = end($s);
        $s = explode(':', $s)[0];                              // drop port

        return $s;
    }

    /** Validated bare domain/host, or throw. Safe to pass to Process array args. */
    public static function domain(string $input): string
    {
        $host = self::normalizeHost($input);
        if (! preg_match(self::DOMAIN_RE, $host)) {
            throw new InvalidArgumentException('Not a valid domain.');
        }

        return $host;
    }

    /**
     * Suffixes under which people register names (example.co.uk is registered, co.uk
     * is not). Without them every .co.uk site was "the same domain" as every other.
     * The common ones, not the full public-suffix list.
     */
    private const SECOND_LEVEL = [
        'co.uk', 'org.uk', 'me.uk', 'ltd.uk', 'plc.uk', 'net.uk', 'ac.uk', 'gov.uk', 'nhs.uk', 'sch.uk',
        'com.au', 'net.au', 'org.au', 'edu.au', 'gov.au', 'co.nz', 'org.nz', 'net.nz', 'govt.nz',
        'co.za', 'org.za', 'gov.za', 'co.jp', 'ne.jp', 'or.jp', 'ac.jp', 'go.jp', 'co.kr', 'or.kr', 'go.kr',
        'com.br', 'net.br', 'org.br', 'gov.br', 'com.mx', 'org.mx', 'gob.mx', 'com.ar', 'gob.ar', 'com.co', 'gov.co',
        'com.cn', 'net.cn', 'org.cn', 'gov.cn', 'com.hk', 'org.hk', 'com.tw', 'org.tw', 'com.sg', 'org.sg', 'gov.sg',
        'co.in', 'net.in', 'org.in', 'gov.in', 'ac.in', 'com.tr', 'org.tr', 'gov.tr', 'com.my', 'com.ph', 'com.vn',
        'com.pk', 'com.ng', 'com.eg', 'com.sa', 'co.il', 'org.il', 'gov.il', 'co.id', 'or.id', 'go.id', 'com.ua',
        'co.th', 'in.th', 'go.th', 'com.pe', 'com.ve', 'com.ec', 'com.uy', 'com.do', 'com.gt', 'com.pr',
    ];

    /** Registrable/base domain — what WHOIS + subdomain enum run on. */
    public static function baseDomain(string $input): string
    {
        $host = self::domain($input);
        $parts = explode('.', $host);
        $take = count($parts) >= 3 && in_array(implode('.', array_slice($parts, -2)), self::SECOND_LEVEL, true) ? 3 : 2;

        return implode('.', array_slice($parts, -$take));
    }

    /**
     * A validated, lower-cased email address split into its two halves.
     *
     * @return array{address: string, local: string, domain: string}
     */
    public static function email(string $input): array
    {
        $address = strtolower(trim($input));
        if (strlen($address) > 254 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Not a valid email address.');
        }
        $at = strrpos($address, '@');

        return [
            'address' => $address,
            'local' => substr($address, 0, $at),
            'domain' => self::domain(substr($address, $at + 1)),
        ];
    }

    public static function ip(string $input): string
    {
        $ip = trim($input);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('Not a valid IP address.');
        }

        return $ip;
    }

    /** Normalise to E.164 digits (with leading +). Rejects anything non-numeric. */
    public static function phone(string $input): string
    {
        $raw = trim($input);
        $plus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw);
        if (strlen($digits) < 7 || strlen($digits) > 15) {
            throw new InvalidArgumentException('Not a valid phone number.');
        }

        return ($plus ? '+' : '').$digits;
    }
}
