<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OsintCase extends Model
{
    protected $fillable = ['case_number', 'title', 'severity', 'status', 'summary', 'mitre', 'owner_id', 'closed_at',
        'source', 'reported_by', 'reported_verdict', 'acknowledged_at', 'acknowledged_by', 'mojo_ticket'];

    protected $casts = [
        'mitre' => 'array',
        'closed_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];

    public function iocs(): HasMany
    {
        return $this->hasMany(OsintIoc::class, 'case_id');
    }

    /** The lookups that make up the investigation, newest first. */
    public function lookups(): HasMany
    {
        return $this->hasMany(OsintLookup::class, 'case_id')->latest('id');
    }

    /** A Mojo ticket number as typed: "#12345", " 12345 " and "12345" are the same ticket. */
    public static function cleanTicket(?string $value): ?string
    {
        $v = trim(ltrim(trim((string) $value), '#'));

        return $v === '' ? null : $v;
    }

    /** Validation for a Mojo ticket number: letters, digits and dashes only. */
    public const TICKET_RULE = ['nullable', 'string', 'max:40', 'regex:/^\s*#?\s*[A-Za-z0-9][A-Za-z0-9\-]{0,38}\s*$/'];

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /** Reports from the Help Desk that no security user has acknowledged yet. */
    public function scopeUnreadReports($query)
    {
        return $query->where('source', 'email_check')->whereNull('acknowledged_at');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** Next case number for the year, e.g. CASE-2026-0043 — gap-tolerant (max+1). */
    public static function nextCaseNumber(): string
    {
        $year = now()->format('Y');
        $last = static::where('case_number', 'like', "CASE-{$year}-%")->max('case_number');
        $seq = $last ? ((int) substr($last, -4)) + 1 : 1;

        return sprintf('CASE-%s-%04d', $year, $seq);
    }
}
