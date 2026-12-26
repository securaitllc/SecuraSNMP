<?php

namespace App\Logging;

use App\Support\ProcessError;
use Illuminate\Log\Logger;
use Monolog\LogRecord;

/**
 * Log tap: strips process command lines (which can carry SNMP secrets) from every
 * record, whichever code path logged the exception message.
 */
class ScrubProcessCommands
{
    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(function (LogRecord $record): LogRecord {
            return $record->with(
                message: ProcessError::safe($record->message),
                context: self::scrub($record->context),
            );
        });
    }

    private static function scrub(array $values): array
    {
        foreach ($values as $k => $v) {
            if (is_string($v)) {
                $values[$k] = ProcessError::safe($v);
            } elseif ($v instanceof \Throwable) {
                // The formatter would print getMessage() (the command line) itself.
                $values[$k] = self::describe($v);
            } elseif (is_array($v)) {
                $values[$k] = self::scrub($v);
            }
        }

        return $values;
    }

    /** A Throwable as plain data, with every message in the chain scrubbed. */
    private static function describe(\Throwable $e): array
    {
        $out = [
            'class' => $e::class,
            'message' => ProcessError::safe($e->getMessage()),
            'file' => $e->getFile().':'.$e->getLine(),
            // File and line only: call arguments (argv arrays, keys) never reach the log.
            'trace' => array_map(
                fn (array $f) => ($f['file'] ?? '?').':'.($f['line'] ?? '?').' '.($f['class'] ?? '').($f['type'] ?? '').($f['function'] ?? ''),
                array_slice($e->getTrace(), 0, 30),
            ),
        ];
        if ($e->getPrevious() !== null) {
            $out['previous'] = self::describe($e->getPrevious());
        }

        return $out;
    }
}
