<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\CircuitPathChecker;
use Illuminate\Console\Command;

/** One appliance's circuits (concurrent-pool worker for circuits:paths). */
class CheckCircuitPathsDevice extends Command
{
    protected $signature = 'circuits:path-device {id}';

    protected $description = 'Ping out each SD-WAN circuit WAN of one Silver Peak (pool worker).';

    public function handle(): int
    {
        $edge = Device::find((int) $this->argument('id'));
        $circuits = $edge ? (CircuitPathChecker::circuitsByEdge()[$edge->id] ?? null) : null;
        if ($circuits) {
            CircuitPathChecker::forProduction()->checkEdge($edge, $circuits);
        }

        return self::SUCCESS;
    }
}
