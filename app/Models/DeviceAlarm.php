<?php

namespace App\Models;

use App\Support\TicketNumber;
use App\Observers\DeviceAlarmObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy([DeviceAlarmObserver::class])]
class DeviceAlarm extends Model
{
    use HasFactory;

    protected $fillable = [
        'device_id',
        'alarm_id',
        'ticket_number',
        'description',
        'severity',
        'acknowledged_at',
        'acknowledged_by',
        'ack_note',
        'first_seen_at',
        'cleared_at',
        'cleared_by',
        'clear_note',
        'cleared_manually',
        'active_on_device',
    ];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'cleared_at' => 'datetime',
        'cleared_manually' => 'boolean',
        'active_on_device' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Assign an 8-digit tracking ticket the first time an alarm is created.
        static::creating(function (DeviceAlarm $alarm) {
            if (! $alarm->ticket_number) {
                $alarm->ticket_number = self::generateTicketNumber();
            }
        });

        // A reopened alarm gets a fresh ticket, and with it a fresh outage. The old
        // master belonged to the previous one (see IncidentTicketService).
        static::updating(function (DeviceAlarm $alarm) {
            if ($alarm->isDirty('ticket_number') && ! $alarm->isDirty('master_ticket_number')) {
                $alarm->master_ticket_number = null;
            }
        });

        // Every occurrence is kept for the reports (see DeviceAlarmOccurrence).
        // Query-builder writes skip this hook; they call track() themselves.
        static::saved(fn (DeviceAlarm $alarm) => DeviceAlarmOccurrence::track($alarm));
    }

    /** A unique 8-digit ticket number (10000000–99999999). */
    /** Sequential, e.g. MSTK00000733. See TicketNumber for why not random. */
    public static function generateTicketNumber(): string
    {
        return TicketNumber::next();
    }

    /** The ICMP reachability alarm DeviceMonitor raises. */
    public const UNREACHABLE = 'device-unreachable';

    /**
     * Does this row say the device is down right now?
     *
     * A NOC clear is workflow, not a measurement. An analyst may clear a device-down
     * alarm while the box still fails every ping; DeviceMonitor then keeps the row
     * cleared (no resurrect) but leaves active_on_device raised until a real reply.
     * That device is still DOWN: a dead box confirms nothing, so it must never read
     * reachable to the dashboard, topology or the circuit witness guards.
     */
    public function marksDeviceDown(): bool
    {
        return $this->alarm_id === self::UNREACHABLE
            && ($this->cleared_at === null || ($this->cleared_manually && $this->active_on_device));
    }

    /** Device-down rows, open or cleared by hand while the device is still unreachable. */
    public function scopeDeviceDown(Builder $query): Builder
    {
        $col = fn (string $c) => $query->qualifyColumn($c);

        return $query->where($col('alarm_id'), self::UNREACHABLE)
            ->where(fn ($w) => $w->whereNull($col('cleared_at'))
                ->orWhere(fn ($m) => $m->where($col('cleared_manually'), true)->where($col('active_on_device'), true)));
    }

    /**
     * Alarms the DEVICE still reports: open, or cleared by hand while the device keeps
     * reporting it (active_on_device). Measured state for the circuit witness guards —
     * an analyst's clear must not erase a WAN-down or device-down the box still shows.
     */
    public function scopeLive(Builder $query): Builder
    {
        $col = fn (string $c) => $query->qualifyColumn($c);

        return $query->where(fn ($w) => $w->whereNull($col('cleared_at'))
            ->orWhere(fn ($m) => $m->where($col('cleared_manually'), true)->where($col('active_on_device'), true)));
    }

    /** Open alarms, plus any hand-cleared device-down row whose device is still unreachable. */
    public function scopeOpenOrDeviceDown(Builder $query): Builder
    {
        $col = fn (string $c) => $query->qualifyColumn($c);

        return $query->where(fn ($w) => $w->whereNull($col('cleared_at'))
            ->orWhere(fn ($m) => $m->where($col('alarm_id'), self::UNREACHABLE)
                ->where($col('cleared_manually'), true)->where($col('active_on_device'), true)));
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function clearedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cleared_by');
    }
}
