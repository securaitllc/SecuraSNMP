<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RunCircuitLossTest;
use App\Models\Circuit;
use App\Models\CircuitLossTest;
use App\Services\CircuitLossTester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Loss tests run on request from the site's SD-WAN appliance (see CircuitLossTester). */
class CircuitLossTestController extends Controller
{
    /** A test that has shown no progress for this long was lost with its worker. */
    private const STALE_MINUTES = 15;

    /** Appliances under test at once, fleet-wide: this is production gear. */
    private const MAX_RUNNING = 3;

    public function index(Circuit $circuit): JsonResponse
    {
        $this->expire();
        $tests = CircuitLossTest::where('circuit_id', $circuit->id)->latest('id')->limit(5)->get()
            ->each(fn (CircuitLossTest $t) => $t->setAttribute('summary', CircuitLossTester::summary($t)));

        return response()->json(['data' => $tests]);
    }

    public function store(Request $request, Circuit $circuit): JsonResponse
    {
        $this->expire();
        try {
            CircuitLossTester::plan($circuit);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // One starter at a time, so two clicks cannot both pass the checks below.
        $test = Cache::lock('circuit-loss-test:start', 10)->block(5, function () use ($circuit, $request) {
            if (CircuitLossTest::where('circuit_id', $circuit->id)->where('status', 'running')->exists()) {
                abort(409, 'A loss test is already running on this circuit.');
            }
            if (CircuitLossTest::where('status', 'running')->count() >= self::MAX_RUNNING) {
                abort(409, 'Other loss tests are running. Try again in a few minutes.');
            }

            return CircuitLossTest::create([
                'circuit_id' => $circuit->id, 'status' => 'running', 'rounds_total' => CircuitLossTester::ROUNDS,
                'requested_by' => $request->user()->id, 'requested_by_name' => $request->user()->name, 'started_at' => now(),
            ]);
        });
        RunCircuitLossTest::dispatch($test->id);

        return response()->json($test->fresh(), 201);
    }

    private function expire(): void
    {
        CircuitLossTest::where('status', 'running')->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => 'failed', 'error' => 'The test did not finish.', 'finished_at' => now()]);
    }
}
