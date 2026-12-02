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
            } elseif (is_array($v)) {
                $values[$k] = self::scrub($v);
            }
        }

        return $values;
    }
}
