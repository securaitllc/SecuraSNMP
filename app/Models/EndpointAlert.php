<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An endpoint that is on the network and should not be, or is new since the baseline. */
class EndpointAlert extends Model
{
    protected $fillable = [
        'site_id', 'mac', 'kind', 'vendor', 'ip', 'device_id', 'device_name', 'interface_name', 'vlan',
        'opened_at', 'resolved_at', 'notified_at',
    ];

    protected $casts = ['opened_at' => 'datetime', 'resolved_at' => 'datetime', 'notified_at' => 'datetime'];
}
