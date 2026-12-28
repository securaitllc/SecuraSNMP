<?php

namespace App\Services;

use App\Models\CircuitAlert;
use App\Models\DeviceAlarm;
use App\Models\IncidentTicket;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * One master ticket per circuit outage.
 *
 * A WAN failure raises several device alarms at once (next-hop, IP-SLA, tunnels),
 * and each gets its own MSTK ticket. On #207 St Cloud that was MSTK00071790, 791 and
 * 793 for one Lumen outage, and the operator had to hunt through the Alarms page to
 * find the number to quote. The earliest alarm's ticket is promoted to MASTER; every
 * other alarm of the same outage is stamped as its child.
 *
 * The master is persisted, not recomputed, so it stays the same number for the whole
 * outage. If the master's own alarm clears while the others are still open, the
 * number the ISP was given still identifies the incident.
 *
 * The incident closes when nothing still points at it: no open alarm stamped with
 * the master, and no open outage on the circuit. That check reads the database, not
 * whichever view happened to call, so the grouped view and the dashboard (which map
 * signals slightly differently) cannot close each other's incident.
 */
class IncidentTicketService
{
    /**
     * Master + children for one circuit's outage, creating the master if needed.
     *
     * @param  iterable<array{id: int, ticket_number: ?string, first_seen_at: mixed}>  $alarms
     *         the device alarms currently mapped to this circuit
     * @return array{master: string, children: array<int, string>}|null
     */
    public function forCircuit(int $circuitId, iterable $alarms): ?array
    {
        $alarms = collect($alarms)->filter(fn ($a) => ! empty($a['id']) && ! empty($a['ticket_number']))->values();

        $open = IncidentTicket::where('open_circuit_id', $circuitId)->first();
        if (! $open) {
            if ($alarms->isEmpty()) {
                return null;
            }
            $open = $this->open($circuitId, $this->earliest($alarms));
        }
        $master = $open->master_ticket_number;

        // Stamp the members. An alarm already pointing at ANOTHER open incident keeps
        // that master; one pointing at a closed incident (it reopened with a fresh
        // ticket) is re-stamped.
        $ids = $alarms->pluck('id')->all();
        if ($ids !== []) {
            $openMasters = IncidentTicket::whereNotNull('open_circuit_id')->pluck('master_ticket_number')->all();
            DeviceAlarm::whereIn('id', $ids)
                ->where(fn ($q) => $q->whereNull('master_ticket_number')
                    ->orWhereNotIn('master_ticket_number', $openMasters))
                ->update(['master_ticket_number' => $master]);
        }

        $children = DeviceAlarm::whereNull('cleared_at')
            ->where('master_ticket_number', $master)
            ->where('ticket_number', '!=', $master)
            ->orderBy('first_seen_at')->orderBy('ticket_number')
            ->pluck('ticket_number')->all();

        return ['master' => $master, 'children' => $children];
    }

    /**
     * Close every open incident that nothing points at any more.
     *
     * @return int how many closed
     */
    public function sweep(): int
    {
        $closed = 0;
        foreach (IncidentTicket::whereNotNull('open_circuit_id')->get() as $incident) {
            $alive = DeviceAlarm::whereNull('cleared_at')->where('master_ticket_number', $incident->master_ticket_number)->exists()
                || CircuitAlert::where('circuit_id', $incident->circuit_id)->whereNull('ended_at')->exists();
            if (! $alive) {
                $incident->update(['open_circuit_id' => null, 'closed_at' => now()]);
                $closed++;
            }
        }

        return $closed;
    }

    /** Earliest onset wins; a tie goes to the lower ticket (issued first). */
    private function earliest(Collection $alarms): string
    {
        return $alarms->sort(fn ($a, $b) => [(string) $this->ts($a['first_seen_at']), $a['ticket_number']]
            <=> [(string) $this->ts($b['first_seen_at']), $b['ticket_number']])
            ->first()['ticket_number'];
    }

    private function ts(mixed $v): string
    {
        return $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : (string) $v;
    }

    private function open(int $circuitId, string $master): IncidentTicket
    {
        try {
            return IncidentTicket::create([
                'circuit_id' => $circuitId,
                'open_circuit_id' => $circuitId,
                'master_ticket_number' => $master,
                'opened_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent build opened it first; use theirs.
            return IncidentTicket::where('open_circuit_id', $circuitId)->firstOrFail();
        }
    }
}
