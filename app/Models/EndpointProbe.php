<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What an unjudged endpoint answered when it was probed. */
class EndpointProbe extends Model
{
    protected $fillable = ['site_id', 'mac', 'ip', 'alive', 'rtt_ms', 'hostname', 'open_ports', 'probed_at'];

    protected $casts = ['alive' => 'boolean', 'rtt_ms' => 'float', 'open_ports' => 'array', 'probed_at' => 'datetime'];
}
