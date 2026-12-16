<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\CircuitAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FalseDownBurstArchiveTest extends TestCase
{
    use RefreshDatabase;

    private function migration()
    {
        return require database_path('migrations/2026_12_15_000002_archive_the_2026_09_15_false_down_burst.php');
    }

    public function test_the_burst_is_moved_out_and_everything_else_stays(): void
    {
        Schema::drop('circuit_alerts_false_positive');
        $ids = [];
        for ($i = 0; $i < 60; $i++) {
            $ids[] = CircuitAlert::create(['circuit_id' => Circuit::factory()->create()->id,
                'started_at' => '2026-09-15 18:54:'.sprintf('%02d', $i % 60), 'ended_at' => '2026-09-15 23:45:00', 'cause' => 'hard_down'])->id;
        }
        $circuit = Circuit::factory()->create();
        $real = CircuitAlert::create(['circuit_id' => $circuit->id, 'started_at' => '2026-09-15 15:20:00', 'ended_at' => '2026-09-15 15:31:00'])->id;
        // Same minutes, but someone opened a ticket on it: that one is kept.
        $ticketed = CircuitAlert::create(['circuit_id' => $circuit->id, 'started_at' => '2026-09-15 18:55:00', 'ended_at' => '2026-09-15 23:45:00', 'ticket_number' => 'T-1'])->id;

        $this->migration()->up();

        $this->assertSame(0, CircuitAlert::whereIn('id', $ids)->count());
        $this->assertSame(60, DB::table('circuit_alerts_false_positive')->count());
        $this->assertSame(2, CircuitAlert::whereIn('id', [$real, $ticketed])->count());

        $this->migration()->down();
        $this->assertSame(60, CircuitAlert::whereIn('id', $ids)->count(), 'the move can be undone');
    }

    public function test_a_handful_of_matching_spans_is_not_the_burst(): void
    {
        Schema::drop('circuit_alerts_false_positive');
        $id = CircuitAlert::create(['circuit_id' => Circuit::factory()->create()->id, 'started_at' => '2026-09-15 18:54:00', 'ended_at' => '2026-09-15 23:45:00'])->id;

        $this->migration()->up();

        $this->assertNotNull(CircuitAlert::find($id));
    }
}
