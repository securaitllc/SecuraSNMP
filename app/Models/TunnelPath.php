<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TunnelPath extends Model
{
    protected $fillable = ['device_id', 'name', 'peer', 'local_ip', 'status', 'last_checked_at'];

    protected $casts = ['last_checked_at' => 'datetime'];
}
