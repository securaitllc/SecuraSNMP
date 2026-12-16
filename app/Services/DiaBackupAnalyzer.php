<?php

namespace App\Services;

use App\Models\Circuit;
use App\Models\CircuitAlert;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Could this site run on its backup circuit alone if the DIA were disconnected?
 *
 * The figure that answers it is the time the backup was down while the DIA was up:
 * the outages the DIA actually prevented. Time both were down is not counted,
 * because dropping the DIA would not have changed it.
 *
 * Two corrections keep the figure honest:
 *  - Fleet artifacts are dropped. When 8+ circuits across fiber AND cable AND more
 *    than one carrier all go down in the same 10 minutes, the cause is on our side
 *    (the 2026-09-15 ICMP false-down), not a last mile.
 *  - Circuits on the same WAN port are one path. A replaced cable modem leaves a
 *    paused old row and a new row on the same port; they cover the port together.
 *
 * History is used from when the circuits were first monitored, up to a year back.
 * A 90-day window is too short to judge a once-a-quarter outage; a year is the cap
 * so the load stays bounded as outage history grows.
 */
class DiaBackupAnalyzer
{
    /** Below this, no call is made: a quarter's history can miss a bad season. */
    public const MIN_DAYS = 60;

    /** Low risk: at most this many offline hours a year, and no single outage longer. */
    public const LOW_HOURS_YEAR = 8;

    public const LOW_LONGEST_MIN = 120;

    /** Medium risk: at most this. Beyond either limit is high. */
    public const MEDIUM_HOURS_YEAR = 24;

    public const MEDIUM_LONGEST_MIN = 480;

    /** How far back to read. Bounds the full-fleet history load. */
    public const LOOKBACK_DAYS = 365;

    private const BUCKET = 600;

    /** @return list<array<string, mixed>> one entry per DIA circuit */
    public function analyze(?int $siteId, CarbonInterface $now): array
    {
        $now = $now->getTimestamp();
        $circuits = Circuit::with(['site:id,name', 'sharedSites:id'])->get();
        $dias = $circuits->filter(fn (Circuit $c) => $c->circuit_type === 'fiber' && $c->monitoring_enabled
            && $c->site_id && (! $siteId || $c->site_id === $siteId));
        if ($dias->isEmpty()) {
            return [];
        }

        $floor = $now - self::LOOKBACK_DAYS * 86400;
        $alerts = CircuitAlert::whereIn('cause', ['hard_down', 'packet_loss'])
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', date('Y-m-d H:i:s', $floor)))
            ->get(['circuit_id', 'cause', 'started_at', 'ended_at']);
        $artifacts = $this->fleetArtifactBuckets($alerts, $circuits->keyBy('id'));
        $spans = [];
        foreach ($alerts as $a) {
            $s = $a->started_at->getTimestamp();
            if (isset($artifacts[intdiv($s, self::BUCKET)])) {
                continue;
            }
            $spans[$a->circuit_id][$a->cause][] = [$s, $a->ended_at?->getTimestamp() ?? $now];
        }

        $out = [];
        foreach ($dias->sortBy(fn (Circuit $c) => $c->site?->name) as $dia) {
            $out[] = $this->site($dia, $circuits, $spans, $now, $floor);
        }

        return $out;
    }

    private function site(Circuit $dia, Collection $circuits, array $spans, int $now, int $floor): array
    {
        $backups = $circuits->filter(fn (Circuit $c) => $c->id !== $dia->id
            && ($c->site_id === $dia->site_id || $c->sharedSites->contains('id', $dia->site_id))
            && ($c->monitoring_enabled || $c->wan_interface));

        $base = ['dia' => $dia, 'backups' => $backups->values()];
        if ($backups->isEmpty()) {
            return $base + ['status' => 'no_backup'];
        }

        $ports = $backups->groupBy(fn (Circuit $c) => $c->wan_interface ?: "?{$c->id}");
        $from = max($floor, $dia->created_at->getTimestamp());
        foreach ($ports as $rows) {
            $from = max($from, $rows->min(fn (Circuit $c) => $c->created_at->getTimestamp()));
        }
        $window = [[$from, $now]];
        $days = max(0, $now - $from) / 86400;

        $allDown = null;
        $degraded = 0;
        $unmonitored = 0;
        foreach ($ports as $rows) {
            $observed = self::merge($rows->map(fn (Circuit $c) => [$c->created_at->getTimestamp(),
                $c->monitoring_enabled ? $now : $c->updated_at->getTimestamp()])->all());
            $unmonitored += self::seconds(self::minus($window, $observed));
            $down = self::clip(self::merge($rows->flatMap(fn (Circuit $c) => $spans[$c->id]['hard_down'] ?? [])->all()), $from, $now);
            $degraded += self::seconds(self::clip(self::merge($rows->flatMap(fn (Circuit $c) => $spans[$c->id]['packet_loss'] ?? [])->all()), $from, $now));
            $allDown = $allDown === null ? $down : self::intersect($allDown, $down);
        }
        $diaDown = self::clip(self::merge($spans[$dia->id]['hard_down'] ?? []), $from, $now);
        $prevented = self::minus($allDown, $diaDown);
        $lengths = array_map(fn ($s) => ($s[1] - $s[0]) / 60, $prevented);
        $hours = self::seconds($prevented) / 3600;
        $perYear = $days > 0 ? $hours * 365 / $days : 0;
        $longest = $lengths ? max($lengths) : 0;

        return $base + [
            'status' => match (true) {
                $days < self::MIN_DAYS => 'not_enough_data',
                $perYear <= self::LOW_HOURS_YEAR && $longest <= self::LOW_LONGEST_MIN => 'low',
                $perYear <= self::MEDIUM_HOURS_YEAR && $longest <= self::MEDIUM_LONGEST_MIN => 'medium',
                default => 'high',
            },
            'since' => $from,
            'days' => $days,
            'prevented_hours' => $hours,
            'per_year_hours' => $perYear,
            'outages' => count($prevented),
            'longest_min' => $longest,
            'both_down_hours' => self::seconds(self::intersect($allDown, $diaDown)) / 3600,
            'degraded_hours' => $degraded / 3600,
            'unmonitored_hours' => $unmonitored / 3600,
        ];
    }

    /**
     * 10-minute buckets in which outages started on 8+ circuits spanning fiber and
     * cable and more than one carrier, plus the bucket either side. Keyed by bucket.
     *
     * @return array<int, true>
     */
    private function fleetArtifactBuckets(Collection $alerts, Collection $byId): array
    {
        $buckets = [];
        foreach ($alerts as $a) {
            $buckets[intdiv($a->started_at->getTimestamp(), self::BUCKET)][$a->circuit_id] = true;
        }
        $bad = [];
        foreach ($buckets as $b => $ids) {
            $cs = collect(array_keys($ids))->map(fn ($id) => $byId->get($id))->filter();
            if ($cs->count() >= 8 && $cs->pluck('circuit_type')->unique()->count() > 1
                && $cs->pluck('isp_name')->unique()->count() > 1) {
                $bad[$b - 1] = $bad[$b] = $bad[$b + 1] = true;
            }
        }

        return $bad;
    }

    /** @param list<array{0:int,1:int}> $s */
    private static function merge(array $s): array
    {
        usort($s, fn ($a, $b) => $a[0] <=> $b[0]);
        $m = [];
        foreach ($s as [$a, $b]) {
            if ($m && $a <= $m[count($m) - 1][1]) {
                $m[count($m) - 1][1] = max($m[count($m) - 1][1], $b);
            } else {
                $m[] = [$a, $b];
            }
        }

        return $m;
    }

    private static function intersect(array $x, array $y): array
    {
        $i = $j = 0;
        $o = [];
        while ($i < count($x) && $j < count($y)) {
            $s = max($x[$i][0], $y[$j][0]);
            $e = min($x[$i][1], $y[$j][1]);
            if ($s < $e) {
                $o[] = [$s, $e];
            }
            $x[$i][1] < $y[$j][1] ? $i++ : $j++;
        }

        return $o;
    }

    /** $x minus $y; $y must be merged. */
    private static function minus(array $x, array $y): array
    {
        $o = [];
        foreach ($x as [$s, $e]) {
            $cur = $s;
            foreach ($y as [$ys, $ye]) {
                if ($ye <= $cur || $ys >= $e) {
                    continue;
                }
                if ($ys > $cur) {
                    $o[] = [$cur, $ys];
                }
                $cur = max($cur, $ye);
            }
            if ($cur < $e) {
                $o[] = [$cur, $e];
            }
        }

        return $o;
    }

    private static function clip(array $x, int $from, int $to): array
    {
        $o = [];
        foreach ($x as [$s, $e]) {
            if (min($e, $to) > max($s, $from)) {
                $o[] = [max($s, $from), min($e, $to)];
            }
        }

        return $o;
    }

    private static function seconds(array $x): int
    {
        return array_sum(array_map(fn ($s) => $s[1] - $s[0], $x));
    }
}
