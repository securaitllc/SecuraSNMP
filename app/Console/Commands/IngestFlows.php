<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPollLoop;
use App\Services\Flow\FlowClassifier;
use App\Services\Flow\FlowIngestor;
use Illuminate\Console\Command;

/**
 * Drains goflow2's decoded-flow file into classified FlowRecords.
 *
 * goflow2 (the sidecar) appends one JSON flow per line to a file on the shared volume.
 * Each pass reads everything appended since last time and truncates the file, so it
 * stays bounded. Lines the database would not take are put back (see pass()). Atomic line-appends mean a truncate only ever drops whole lines (a
 * negligible loss on sampled data), never a partial record.
 */
class IngestFlows extends Command
{
    /** Largest slice of the goflow2 spool read in one pass (well under memory_limit). */
    private const MAX_DRAIN_BYTES = 64 * 1024 * 1024;

    /** Failed store passes in a row before the drained lines are dropped. */
    private const MAX_FAILED_PASSES = 3;

    private int $failedPasses = 0;

    use RunsPollLoop;

    protected $signature = 'flows:ingest';

    protected $description = 'Ingest decoded NetFlow/sFlow records from the goflow2 sidecar into flow_records.';

    public function handle(): int
    {
        $file = (string) env('FLOW_GOFLOW_FILE', '/flows/flows.ndjson');
        $interval = max(2, (int) env('FLOW_INGEST_SECONDS', 5));
        $ingestor = new FlowIngestor(new FlowClassifier);

        $this->info("Flow ingest started, draining {$file} every {$interval}s.");

        // Heartbeat label MUST match the entrypoint's supervise label ('flows-ingest')
        // — else the supervisor looks for the wrong .beat file, never sees a beat, and
        // kills the loop every 300s.
        $this->pollForever('flows-ingest', $interval, fn () => $this->pass($file, $ingestor));
    }

    /**
     * One drain-and-store pass. The read empties the spool, so when the store fails
     * the lines are put back for the next pass. After a few failed passes in a row
     * they are dropped instead, so a batch that can never be stored does not hold
     * up ingestion for good.
     */
    public function pass(string $file, FlowIngestor $ingestor): void
    {
        $lines = $this->drain($file);
        if ($lines === []) {
            return;
        }

        try {
            $ingestor->ingest($lines);
            $this->failedPasses = 0;
        } catch (\Throwable $e) {
            if (++$this->failedPasses <= self::MAX_FAILED_PASSES) {
                file_put_contents($file, implode("\n", $lines)."\n", FILE_APPEND | LOCK_EX);
            } else {
                \Illuminate\Support\Facades\Log::error('flows: dropped '.count($lines).' line(s) after repeated store failures');
                $this->failedPasses = 0;
            }

            throw $e;
        }
    }

    /**
     * Read every line appended since last pass and truncate the file, under an
     * advisory lock. goflow2 appends (O_APPEND), so after truncate its next write
     * lands at the new EOF — the file never grows without bound.
     *
     * @return array<int, string>
     */
    private function drain(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }
        $fp = @fopen($file, 'c+');
        if (! $fp) {
            return [];
        }
        $content = '';
        try {
            if (! flock($fp, LOCK_EX)) {
                return [];
            }
            // Read at most MAX_DRAIN_BYTES. Reading a spool bigger than memory_limit
            // would kill the process before the truncate, and every restart would die
            // on the same, growing file. Anything past the cap is dropped (and logged):
            // losing one window of flows beats stopping ingestion for good.
            $size = (int) (fstat($fp)['size'] ?? 0);
            $content = (string) stream_get_contents($fp, self::MAX_DRAIN_BYTES);
            if ($size > self::MAX_DRAIN_BYTES) {
                $cut = strrpos($content, "\n");
                $content = $cut === false ? '' : substr($content, 0, $cut);
                \Illuminate\Support\Facades\Log::warning('flows: spool larger than the drain cap, dropped '.($size - strlen($content)).' bytes');
            }
            ftruncate($fp, 0);
            rewind($fp);
            fflush($fp);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }

        return array_values(array_filter(explode("\n", trim($content)), fn ($l) => $l !== ''));
    }
}
