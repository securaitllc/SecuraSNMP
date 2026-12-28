<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One reply read from the NOC mailbox. See the migration for why these are kept. */
class NoraReply extends Model
{
    protected $fillable = [
        'nora_request_id', 'internet_message_id', 'conversation_id', 'from_address', 'authenticated',
        'subject', 'received_at', 'ticket_number', 'body', 'followed_up_at', 'circuit_id',
    ];

    protected $casts = [
        'received_at' => 'datetime',
        'followed_up_at' => 'datetime',
        'authenticated' => 'boolean',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(NoraRequest::class, 'nora_request_id');
    }

    /** The circuit a verified Lumen mail is about, when Nodus could tell. */
    public function circuit(): BelongsTo
    {
        return $this->belongsTo(Circuit::class);
    }
}
