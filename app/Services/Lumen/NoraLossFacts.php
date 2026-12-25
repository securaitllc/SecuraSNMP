<?php

namespace App\Services\Lumen;

use App\Models\Circuit;
use App\Models\Device;
use App\Services\CircuitLossEpisodes;
use Illuminate\Support\Carbon;

/**
 * Answers to what Lumen asks before it opens a repair ticket, from what Nodus measured
 * (2026-12-14: NORA held #004's ticket for "Has the local equipment been validated?",
 * "How long do the outages typically last?", "Any pattern to when it occurs?").
 *
 * Every answer is a measurement or null. Null means a person answers it — Nodus does
 * not invent an attestation.
 */
class NoraLossFacts
{
    private const DAYS = 7;

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $episodes = [];

    /** "Yes — the site's SD-WAN appliance X is up and reachable from our NOC", or null. */
    public function localEquipment(Circuit $circuit): ?string
    {
        if (! $circuit->site_id) {
            return null;
        }
        $edge = Device::where('site_id', $circuit->site_id)->where('role', 'edgeconnect')
            ->withReachability()->orderBy('id')->first();
        if (! $edge || $edge->is_down) {
            return null;
        }

        return "Yes. The site's SD-WAN appliance ({$edge->name}) is up and reachable from our NOC.";
    }

    /** "About 12 minutes (median of 9 loss episodes in the last 7 days; longest 45 minutes)", or null. */
    /**
     * May Lumen run tests that take the circuit out of service, and when.
     *
     * A circuit that is down has nothing left to interrupt: any time. One that still
     * carries traffic, clean or degraded, is only handed over outside the site's hours.
     * A paused or never-measured circuit is not known to be either, so it gets no
     * answer here and a person decides.
     */
    public function intrusiveTesting(Circuit $circuit): ?string
    {
        if (filled(config('nora.intrusive_testing'))) {
            return (string) config('nora.intrusive_testing');
        }
        if ($circuit->monitoring_enabled === false) {
            return null;
        }
        if ($circuit->status === 'down') {
            return 'Yes, at any time. The circuit is down.';
        }
        if ($circuit->status === 'up') {
            $hours = $circuit->site?->access_hours;

            return 'Yes, after hours only. The circuit is carrying traffic'
                .(filled($hours) ? ", so not during site hours ({$hours})." : '.');
        }

        return null;
    }

    public function duration(Circuit $circuit): ?string
    {
        $closed = collect($this->episodes($circuit))->where('ongoing', false)->pluck('minutes')->filter(fn ($m) => $m > 0)->sort()->values();
        if ($closed->isEmpty()) {
            return null;
        }
        $median = (int) $closed[intdiv($closed->count() - 1, 2)];
        $n = $closed->count();

        return 'About '.self::minutes($median).' (median of '.$n.' loss '.($n === 1 ? 'episode' : 'episodes').' in the last '.self::DAYS.' days; longest '.self::minutes((int) $closed->last()).').';
    }

    /** When the episodes start, by time of day (Eastern), or null with too few to say. */
    public function pattern(Circuit $circuit): ?string
    {
        $starts = collect($this->episodes($circuit))->pluck('started_at')->map(fn ($t) => Carbon::parse($t)->timezone('America/New_York'));
        $n = $starts->count();
        if ($n < 3) {
            return null;
        }
        // The busiest 4-hour block of the day.
        $best = null;
        foreach (range(0, 23) as $h) {
            $in = $starts->filter(fn ($t) => ($t->hour - $h + 24) % 24 < 4)->count();
            if ($best === null || $in > $best[1]) {
                $best = [$h, $in];
            }
        }
        $days = $starts->map(fn ($t) => $t->format('D'))->unique()->count();
        if ($best[1] / $n >= 0.6) {
            return sprintf('Mostly between %02d:00 and %02d:00 Eastern (%d of %d episodes in the last %d days, on %d different days).', $best[0], ($best[0] + 4) % 24, $best[1], $n, self::DAYS, $days);
        }

        return "No clear time-of-day pattern: {$n} episodes in the last ".self::DAYS." days, spread across the day on {$days} different days.";
    }

    private function episodes(Circuit $circuit): array
    {
        return $this->episodes[$circuit->id] ??= (new CircuitLossEpisodes)->forCircuit($circuit, self::DAYS);
    }

    private static function minutes(int $m): string
    {
        return $m < 90 ? "{$m} minutes" : round($m / 60, 1).' hours';
    }
}
