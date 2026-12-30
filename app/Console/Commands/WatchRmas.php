<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPollLoop;
use App\Services\RmaWatch;
use Illuminate\Console\Command;

/**
 * Chases open RMAs: marks one installed when the device reports the new serial,
 * and says once when a return is overdue or an RMA has stalled. Database only.
 */
class WatchRmas extends Command
{
    use RunsPollLoop;

    protected $signature = 'rma:watch {--loop : Run forever, checking every 15 minutes}';

    protected $description = 'Reconciles open RMAs against device serials and sends return/stall reminders.';

    public function handle(RmaWatch $watch): int
    {
        if (! $this->option('loop')) {
            $r = $watch->reconcile();
            $this->line("{$r['installed']} marked installed, {$r['notified']} reminders sent.");

            return self::SUCCESS;
        }

        $this->pollForever('rma', 900, fn () => $watch->reconcile());

        return self::SUCCESS;
    }
}
