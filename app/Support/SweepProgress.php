<?php

namespace App\Support;

use App\Models\Device;
use Throwable;

/**
 * Where a long poller sweep is, written beside its heartbeat for /api/health/pollers.
 *
 * A heartbeat proves a sweep is alive, not that it will ever finish. LLDP ran 95
 * minutes on PROD without completing one pass, and nothing said whether the time
 * went to SNMP or SSH, or to which devices. This records, per phase, how many
 * devices are done, the elapsed time, and the slowest devices so far; and when a
 * pass completes, how long the whole pass took.
 */
class SweepProgress
{
    private float $passStart;

    private float $last;

    private string $phase = '';

    /** @var array<string, int> phase => devices done */
    private array $done = [];

    /** @var array<string, float> "device (phase)" => seconds */
    private array $slowest = [];

    public function __construct(private string $label)
    {
        $this->passStart = $this->last = microtime(true);
    }

    public function phase(string $phase): void
    {
        $this->phase = $phase;
        $this->done[$phase] = 0;
        $this->last = microtime(true);
        $this->write(false);
    }

    /**
     * One device finished (successfully or not). A pooled sweep passes the device's
     * own run time; a sequential one leaves it out and the gap since the last
     * device is that device's time.
     */
    public function device(?Device $device = null, ?float $seconds = null): void
    {
        $now = microtime(true);
        $this->done[$this->phase] = ($this->done[$this->phase] ?? 0) + 1;
        $name = ($device?->name ?? 'device').' ('.$this->phase.')';
        $this->slowest[$name] = round($seconds ?? ($now - $this->last), 1);
        $this->last = $now;
        arsort($this->slowest);
        $this->slowest = array_slice($this->slowest, 0, 8, true);
        $this->write(false);
    }

    public function finish(): void
    {
        $this->write(true);
    }

    private function write(bool $complete): void
    {
        try {
            $dir = storage_path('app/pollers');
            @file_put_contents("{$dir}/{$this->label}.progress", json_encode([
                'pass_started_at' => (int) $this->passStart,
                'elapsed_seconds' => (int) round(microtime(true) - $this->passStart),
                'complete' => $complete,
                'phase' => $this->phase,
                'done' => $this->done,
                'slowest' => $this->slowest,
            ]));
        } catch (Throwable) {
            // Progress is a diagnostic; it must never take the poller down.
        }
    }
}
