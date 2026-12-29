<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPollLoop;
use App\Models\CircuitMetricHistory;
use App\Models\DeviceHealthHistory;
use App\Models\DeviceMetricHistory;
use App\Models\InterfaceMetricHistory;
use App\Models\NotificationLog;
use App\Models\SyslogMessage;
use App\Models\TunnelMetricHistory;
use Illuminate\Console\Command;

class PruneMetricHistory extends Command
{
    use RunsPollLoop;

    /** Rows per DELETE. Small enough to hold its locks for well under a second. */
    private const BATCH = 5000;

    protected $signature = 'metrics:prune {--loop : Run forever, pruning once a day}';

    protected $description = 'Deletes metric/health history, syslog and notification logs older than 30 days.';

    public function handle(): int
    {
        if (! $this->option('loop')) {
            $this->pruneOnce();

            return self::SUCCESS;
        }

        $this->info('Metric history pruner started, running once a day.');

        $this->pollForever('prune', 86400, fn () => $this->pruneOnce());
    }

    private function pruneOnce(): void
    {
        $cutoff = now()->subDays(30);

        $this->deleteInBatches(InterfaceMetricHistory::class, 'recorded_at', $cutoff);
        $this->deleteInBatches(TunnelMetricHistory::class, 'recorded_at', $cutoff);
        $this->deleteInBatches(CircuitMetricHistory::class, 'recorded_at', $cutoff);
        $this->deleteInBatches(\App\Models\CircuitPathMetric::class, 'recorded_at', $cutoff);
        $this->deleteInBatches(DeviceMetricHistory::class, 'recorded_at', $cutoff);
        $this->deleteInBatches(DeviceHealthHistory::class, 'recorded_at', $cutoff);
        // High-volume operational tables — bound them so they can't fill the disk.
        $this->deleteInBatches(SyslogMessage::class, 'received_at', $cutoff);
        $this->deleteInBatches(NotificationLog::class, 'created_at', $cutoff);
    }

    /**
     * Delete expired rows a slice at a time.
     *
     * One DELETE per table removed a whole day of fleet history (millions of interface
     * samples) in a single transaction: long row locks that stalled the pollers'
     * inserts, and an undo log to match. Small slices commit as they go, so writers
     * get in between them and an interrupted prune keeps what it already removed.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    private function deleteInBatches(string $model, string $column, \DateTimeInterface $cutoff): void
    {
        do {
            $deleted = $model::where($column, '<', $cutoff)->limit(self::BATCH)->delete();
        } while ($deleted === self::BATCH);
    }
}
