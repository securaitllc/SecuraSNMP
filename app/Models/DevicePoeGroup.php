<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DevicePoeGroup extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'device_id', 'group_index', 'power_w', 'consumption_w', 'oper_status', 'delivering_ports',
        'last_delivering_ports', 'last_delivering_at', 'idle_polls', 'polled_at',
    ];

    protected $casts = ['last_delivering_at' => 'datetime', 'polled_at' => 'datetime'];
}
