<?php

namespace App\Support;

/**
 * Symfony Process errors quote the full command line, and the SNMP tools carry the
 * community and v3 auth/priv keys as arguments ('-c', '-A', '-X'). Those secrets are
 * encrypted at rest; this keeps them out of logs and failure markers.
 */
final class ProcessError
{
    public static function safe(string $message): string
    {
        // "The process "<argv>" exceeded the timeout…" / "The command "<argv>" failed."
        // Greedy up to the last marker, so a quote inside an argument cannot end it early.
        return preg_replace(
            '/(The (?:process|command) ")(.*)(" (?:exceeded the (?:idle )?timeout|failed\.))/s',
            '$1[command redacted]$3',
            $message,
        ) ?? $message;
    }
}
