<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One troubleshooting log entry on a circuit or a device. Append-only. */
class TroubleshootingNote extends Model
{
    protected $fillable = ['site_id', 'circuit_id', 'device_id', 'user_id', 'author_name', 'body', 'carrier_content'];

    protected $casts = ['carrier_content' => 'boolean'];

    public function circuit(): BelongsTo
    {
        return $this->belongsTo(Circuit::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
