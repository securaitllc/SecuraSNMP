<?php

namespace App\Services\Lumen;

use App\Models\Circuit;
use App\Models\CircuitIspTicket;
use App\Models\NoraRequest;

/**
 * Records the ticket number NORA answered with, against the request and the circuit.
 * One path for the NOC typing it in and for the inbox reader finding it, so the
 * ISP-ticket history stays one list.
 */
class NoraTicketRecorder
{
    public function record(NoraRequest $req, string $ticket, ?string $by): NoraRequest
    {
        $req->update(['ticket_number' => $ticket, 'replied_at' => $req->replied_at ?? now()]);
        if ($req->circuit) {
            $this->recordForCircuit($req->circuit, $ticket, $by, 'Opened via Lumen NORA ('.$req->kind.')', $req);
        }

        return $req->fresh();
    }

    /** The circuit side: its ISP ticket and the ticket history row. */
    public function recordForCircuit(Circuit $circuit, string $ticket, ?string $by, string $note, ?NoraRequest $req = null): void
    {
        if ($circuit->isp_ticket === $ticket) {
            return;
        }
        $circuit->update(['isp_ticket' => $ticket]);
        $row = CircuitIspTicket::create([
            'circuit_id' => $circuit->id,
            'ticket_number' => $ticket,
            'reason' => 'nora',
            'note' => $note,
            'opened_at' => now(),
            'opened_by' => $by,
        ]);
        $req?->update(['circuit_isp_ticket_id' => $row->id]);
    }
}
