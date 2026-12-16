<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The master ticket of one circuit outage. See IncidentTicketService.
 */
class IncidentTicket extends Model
{
    protected $fillable = [
        'circuit_id',
        'open_circuit_id',
        'master_ticket_number',
        'opened_at',
        'closed_at',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function circuit(): BelongsTo
    {
        return $this->belongsTo(Circuit::class);
    }
}
