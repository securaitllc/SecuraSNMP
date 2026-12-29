<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CircuitLossTest extends Model
{
    protected $fillable = [
        'circuit_id', 'device_id', 'device_name', 'requested_by', 'requested_by_name', 'status',
        'rounds_done', 'rounds_total', 'results', 'error', 'started_at', 'finished_at',
    ];

    protected $casts = ['results' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    /** A test that has shown no progress for this long was lost with its worker. */
    private const STALE_MINUTES = 15;

    public static function expireStale(): void
    {
        self::where('status', 'running')->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => 'failed', 'error' => 'The test did not finish.', 'finished_at' => now()]);
    }

    public function circuit(): BelongsTo
    {
        return $this->belongsTo(Circuit::class);
    }
}
