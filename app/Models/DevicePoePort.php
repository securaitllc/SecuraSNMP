<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DevicePoePort extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'device_id', 'group_index', 'port_index', 'interface_name', 'admin_enabled', 'detection', 'power_class', 'polled_at',
    ];

    protected $casts = ['admin_enabled' => 'boolean', 'polled_at' => 'datetime'];
}
