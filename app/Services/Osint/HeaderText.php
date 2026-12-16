<?php

namespace App\Services\Osint;

/**
 * Turns encoded header text ("=?UTF-8?B?…?=") into plain text, safely. Everything in
 * a header is written by the sender, including the name of the character set.
 */
class HeaderText
{
    /**
     * Character sets that are converted. The name comes from the sender, and the
     * converters behind it are native code with a history of memory-safety bugs in
     * their rarer tables, so only the common, simple ones are ever handed over.
     * Anything else is kept as the bytes it arrived as.
     */
    private const CHARSETS = [
        'UTF-8', 'US-ASCII', 'ASCII', 'ISO-8859-1', 'ISO-8859-2', 'ISO-8859-15', 'WINDOWS-1250', 'WINDOWS-1251',
        'WINDOWS-1252', 'WINDOWS-1254', 'WINDOWS-1256', 'KOI8-R', 'SHIFT_JIS', 'EUC-JP', 'ISO-2022-JP', 'GB2312', 'GBK',
        'BIG5', 'EUC-KR',
    ];

    /** Bytes in a named character set as UTF-8; unknown names are scrubbed, not converted. */
    public static function toUtf8(string $bytes, ?string $charset): string
    {
        $charset = strtoupper(trim((string) $charset)) ?: 'UTF-8';
        $charset = ['CP1252' => 'WINDOWS-1252', 'LATIN1' => 'ISO-8859-1', 'UTF8' => 'UTF-8', 'CP1251' => 'WINDOWS-1251', 'CP1250' => 'WINDOWS-1250'][$charset] ?? $charset;
        if ($charset === 'UTF-8' || ! in_array($charset, self::CHARSETS, true)) {
            return mb_scrub($bytes, 'UTF-8');
        }
        try {
            $out = mb_convert_encoding($bytes, 'UTF-8', $charset);
        } catch (\Throwable $e) {
            $out = null;
        }

        return is_string($out) ? $out : mb_scrub($bytes, 'UTF-8');
    }

    /** RFC 2047 encoded words ("=?UTF-8?B?…?=") to plain text, without iconv. */
    public static function decodeWords(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return $value;
        }
        // Whitespace between two encoded words is not part of the text.
        $value = preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value) ?? $value;

        return preg_replace_callback('/=\?([A-Za-z0-9_\-]{1,40})\?([BbQq])\?([^?\s]{0,2000})\?=/', function (array $m) {
            $bytes = strtoupper($m[2]) === 'B'
                ? (string) base64_decode($m[3], false)
                : quoted_printable_decode(str_replace('_', ' ', $m[3]));

            return self::toUtf8($bytes, $m[1]);
        }, $value) ?? $value;
    }
}
