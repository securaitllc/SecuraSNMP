<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceHardwareAddress extends Model
{
    public $timestamps = false;

    protected $fillable = ['device_id', 'mac', 'if_index', 'first_seen_at', 'last_seen_at'];

    protected $casts = ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
}
