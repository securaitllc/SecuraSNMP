<?php

namespace App\Services;

use App\Models\Anomaly;
use App\Models\Circuit;
use App\Models\CircuitIspTicket;
use App\Models\TroubleshootingNote;
use App\Services\Lumen\NoraTicketStatus;
use Illuminate\Support\Carbon;

/**
 * Closes an ISP ticket on our side once the service is back, so nobody has to go
 * and read the carrier's email to clear it (2026-12-14).
 *
 * A ticket closes when the circuit is measurably healthy NOW (up, no open alarm, not
 * degraded, no open loss/latency finding, checked in the last 30 minutes) AND either
 *   - Lumen's own verified status says resolved, and it has been healthy for an hour; or
 *   - it has been healthy for the whole stable window (24 h by default).
 *
 * The window is there for intermittent faults: a circuit that drops every few hours
 * never gets through it, so its ticket stays. A circuit we cannot measure (paused, or
 * not checked lately) is never closed: no reading is not a healthy reading.
 *
 * Closing ends the trail row and clears circuits.isp_ticket (that field was only ever
 * cleared by hand, so tickets outlived their outage by months). Nothing is sent to
 * the carrier. If the fault returns, the next ticket is a new row.
 */
class IspTicketCloser
{
    public const AUTHOR = 'Nodus (automatic)';

    private const FRESH_MINUTES = 30;

    private const AFTER_LUMEN_RESOLVED_HOURS = 1;

    private const LUMEN_ACTIVE_HOURS = 48;

    /** @return int tickets closed */
    public function run(): int
    {
        $stable = (int) config('monitoring.isp_ticket_stable_hours', 24);
        if ($stable <= 0) {
            return 0;
        }

        $circuits = Circuit::where('monitoring_enabled', true)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('isp_ticket')->where('isp_ticket', '!=', ''))
                ->orWhereHas('ispTickets', fn ($q) => $q->whereNull('closed_at')))
            ->where('status', 'up')->whereNull('degraded_since')
            ->where('last_checked_at', '>=', now()->subMinutes(self::FRESH_MINUTES))
            ->whereDoesntHave('alerts', fn ($q) => $q->whereNull('ended_at'))
            ->with(['ispTickets' => fn ($q) => $q->whereNull('closed_at')])
            ->get();
        if ($circuits->isEmpty()) {
            return 0;
        }

        $unhealthy = Anomaly::open()->where('entity_type', 'circuit')->whereIn('entity_id', $circuits->pluck('id'))->pluck('entity_id')->flip();
        $lumen = NoraTicketStatus::forTickets($circuits->pluck('isp_ticket')->merge($circuits->flatMap(fn ($c) => $c->ispTickets->pluck('ticket_number'))));

        $closed = 0;
        foreach ($circuits as $c) {
            if ($unhealthy->has($c->id)) {
                continue;
            }
            $numbers = $c->ispTickets->pluck('ticket_number')->push($c->isp_ticket)->filter()->unique(fn ($n) => NoraTicketStatus::key($n) ?? $n)->values();
            $since = $this->healthySince($c);
            $resolved = $numbers->contains(fn ($n) => (NoraTicketStatus::lookup($lumen, $n)['stage'] ?? null) === 'resolved');
            // Lumen told us in the last two days it is still working the ticket: theirs
            // to finish. A fault we cannot measure would otherwise close under them.
            $working = $numbers->contains(function ($n) use ($lumen) {
                $st = NoraTicketStatus::lookup($lumen, $n);

                return $st && ($st['stage'] ?? null) !== 'resolved' && ! empty($st['reported_at'])
                    && Carbon::parse($st['reported_at'])->gt(now()->subHours(self::LUMEN_ACTIVE_HOURS));
            });
            if ($working && ! $resolved) {
                continue;
            }
            $need = $resolved ? self::AFTER_LUMEN_RESOLVED_HOURS : $stable;
            if ($since->gt(now()->subHours($need))) {
                continue;
            }

            $c->ispTickets->each->update(['closed_at' => now(), 'closed_by' => self::AUTHOR]);
            $c->update(['isp_ticket' => null]);
            TroubleshootingNote::create([
                'site_id' => $c->site_id, 'circuit_id' => $c->id, 'user_id' => null, 'author_name' => self::AUTHOR,
                'body' => 'Closed ISP ticket '.$numbers->implode(', ').' on our side: '
                    .($resolved ? 'Lumen reports it resolved and the circuit has been healthy since ' : "the circuit has been healthy for {$stable} hours, since ")
                    .$since->toDayDateTimeString().' UTC. Nothing was sent to the carrier. If the fault returns, record the ticket again.',
            ]);
            $closed++;
        }

        return $closed;
    }

    /** The latest moment anything was wrong, or the ticket was raised. */
    private function healthySince(Circuit $c): Carbon
    {
        return collect([
            $c->ispTickets->max('opened_at'),
            $c->alerts()->max('ended_at'),
            Anomaly::where('entity_type', 'circuit')->where('entity_id', $c->id)->max('resolved_at'),
        ])->filter()->map(fn ($t) => Carbon::parse($t))->max()
            // A number on the circuit with no trail row and no outage on record: an old
            // leftover. There is nothing to wait for.
            ?? now()->subYears(1);
    }
}
