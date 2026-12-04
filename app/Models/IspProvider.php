<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IspProvider extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'support_phone',
        'ticket_url',
        'status_check_hours',
        'account_rep_name',
        'account_rep_mobile',
        'account_rep_phone',
        'account_rep_email',
        'notes',
    ];

    protected $casts = ['status_check_hours' => 'integer'];

    /** Hours between automatic ticket-status requests; null = off. */
    public const STATUS_CHECK_HOURS = [2, 4, 8, 12, 24];

    public function circuits(): HasMany
    {
        return $this->hasMany(Circuit::class);
    }
}
