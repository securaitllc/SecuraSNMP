<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OsintLookup extends Model
{
    protected $fillable = ['actor_id', 'case_id', 'kind', 'target', 'verdict', 'summary', 'result'];

    protected $casts = ['result' => 'array'];

    public function case(): BelongsTo
    {
        return $this->belongsTo(OsintCase::class, 'case_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
