<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One switch port + VLAN + packet kind where headerless IP packets were seen. */
class HeaderlessPacketSighting extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'device_id', 'device_interface_id', 'if_index', 'vlan', 'signature',
        'addresses', 'polls', 'first_seen_at', 'last_seen_at',
    ];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];
}
