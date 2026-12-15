<?php

namespace App\Jobs;

use App\Models\CircuitLossTest;
use App\Services\CircuitLossTester;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

/** Runs one requested loss test on a worker: it takes a few minutes of SSH. */
class RunCircuitLossTest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public int $testId) {}

    public function handle(): void
    {
        $test = CircuitLossTest::with('circuit')->find($this->testId);
        if (! $test || $test->status !== 'running' || ! $test->circuit) {
            return;
        }
        // Bound in tests with a scripted appliance; production opens SSH.
        $tester = app()->bound(CircuitLossTester::class) ? app(CircuitLossTester::class) : CircuitLossTester::forProduction();
        $tester->run($test);
    }

    public function failed(?Throwable $e): void
    {
        CircuitLossTest::whereKey($this->testId)->where('status', 'running')
            ->update(['status' => 'failed', 'error' => Str::limit('The test stopped: '.($e?->getMessage() ?? 'unknown reason'), 300), 'finished_at' => now()]);
    }
}
