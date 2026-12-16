<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One SD-WAN path measurement: a ping out the circuit's WAN port from its Silver Peak. */
class CircuitPathMetric extends Model
{
    public $timestamps = false;

    protected $fillable = ['circuit_id', 'recorded_at', 'loss_pct', 'rtt_ms'];

    protected $casts = [
        'recorded_at' => 'datetime',
        'loss_pct' => 'float',
        'rtt_ms' => 'float',
    ];
}
