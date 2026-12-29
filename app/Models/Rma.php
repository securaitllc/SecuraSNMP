<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A hardware return, from the vendor case to the failed unit going back. */
class Rma extends Model
{
    /** In the order an RMA normally moves through them. */
    public const STATUSES = [
        'case_opened', 'rma_approved', 'replacement_shipped', 'replacement_received',
        'installed', 'return_shipped', 'closed', 'cancelled',
    ];

    public const DONE = ['closed', 'cancelled'];

    /** Statuses in which the failed unit is still here and the vendor wants it back. */
    public const RETURN_OWED = ['replacement_received', 'installed'];

    public const CARRIERS = ['ups', 'fedex', 'dhl', 'usps', 'other'];

    protected $fillable = [
        'device_id', 'site_id', 'item', 'vendor', 'model', 'case_number', 'rma_number', 'failed_serial',
        'replacement_serial', 'reason', 'status', 'outbound_carrier', 'outbound_tracking', 'return_carrier',
        'return_tracking', 'return_due_on', 'opened_at', 'status_changed_at', 'received_at', 'installed_at',
        'return_shipped_at', 'closed_at', 'stalled_notified_at', 'return_notified_at', 'created_by',
    ];

    protected $casts = [
        'return_due_on' => 'date', 'opened_at' => 'datetime', 'status_changed_at' => 'datetime',
        'received_at' => 'datetime', 'installed_at' => 'datetime', 'return_shipped_at' => 'datetime',
        'closed_at' => 'datetime', 'stalled_notified_at' => 'datetime', 'return_notified_at' => 'datetime',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(RmaEvent::class)->orderByDesc('id');
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNotIn('status', self::DONE);
    }
}
