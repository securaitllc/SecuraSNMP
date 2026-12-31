<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PollsConcurrently;
use App\Console\Commands\Concerns\RunsPollLoop;
use App\Services\CircuitPathChecker;
use Illuminate\Console\Command;

/**
 * Asks every SD-WAN appliance whether each of its circuits passes traffic (a ping out
 * the circuit's own WAN port), in parallel, so the one-minute circuit sweep can read
 * the answers instead of holding an SSH session per circuit. See CircuitPathChecker.
 */
class CheckCircuitPaths extends Command
{
    use PollsConcurrently;
    use RunsPollLoop;

    protected $signature = 'circuits:paths';

    protected $description = 'Pings out each SD-WAN circuit\'s WAN from its Silver Peak, appliances in parallel.';

    public function handle(): int
    {
        $interval = max(30, (int) config('monitoring.circuit_path_interval', 60));
        $limit = (int) config('monitoring.circuit_path_concurrency', 8);
        $this->info("Circuit path checker started, every {$interval}s (concurrency {$limit}).");

        $this->pollForever('circuit-paths', $interval, function () use ($limit): void {
            $since = now()->getTimestamp();
            $byEdge = CircuitPathChecker::circuitsByEdge();
            $this->pollConcurrentlyVia(array_keys($byEdge), 'circuits:path-device', $limit, 60);
            CircuitPathChecker::guardStorm(collect($byEdge)->flatten(1)->pluck('id')->all(), $since);
        });

        return self::SUCCESS;
    }
}
