<?php

namespace App\Services\Lumen;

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

        $circuit = $req->circuit;
        if ($circuit && $circuit->isp_ticket !== $ticket) {
            $circuit->update(['isp_ticket' => $ticket]);
            $row = CircuitIspTicket::create([
                'circuit_id' => $circuit->id,
                'ticket_number' => $ticket,
                'reason' => 'nora',
                'note' => 'Opened via Lumen NORA ('.$req->kind.')',
                'opened_at' => now(),
                'opened_by' => $by,
            ]);
            $req->update(['circuit_isp_ticket_id' => $row->id]);
        }

        return $req->fresh();
    }
}
