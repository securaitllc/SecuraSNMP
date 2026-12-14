<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something Lumen asked us to do on a ticket. See the isp_tasks migration. */
class IspTask extends Model
{
    public const STATUSES = ['open', 'claimed', 'done', 'dismissed'];

    protected $fillable = [
        'circuit_id', 'nora_reply_id', 'ticket_number', 'kind', 'title', 'detail', 'status',
        'draft_subject', 'draft_body', 'claimed_by', 'claimed_at', 'done_by', 'done_by_name',
        'done_at', 'done_note', 'sent_request_id',
    ];

    protected $casts = ['claimed_at' => 'datetime', 'done_at' => 'datetime'];

    public function circuit(): BelongsTo
    {
        return $this->belongsTo(Circuit::class);
    }

    public function reply(): BelongsTo
    {
        return $this->belongsTo(NoraReply::class, 'nora_reply_id');
    }

    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereIn('status', ['open', 'claimed']);
    }
}
