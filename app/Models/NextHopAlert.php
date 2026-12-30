<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Observers\NextHopAlertObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy([NextHopAlertObserver::class])]
class NextHopAlert extends Model
{
    use HasFactory;

    /**
     * How recently the next-hop must have been read for an open alert to still count.
     * The SSH sweep runs every 5 minutes and takes a few; 30 is generous enough that a
     * slow sweep never drops a live incident, tight enough that a broken one cannot
     * hold a false alarm open for days.
     */
    public const EVIDENCE_MINUTES = 30;

    protected $fillable = [
        'device_id',
        'device_next_hop_id',
        'gateway_ip',
        'gateway_interface',
        'started_at',
        'ended_at',
        'acknowledged_at',
        'acknowledged_by',
        'ack_note',
        'cleared_by',
        'clear_note',
        'cleared_manually',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'cleared_manually' => 'boolean',
    ];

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

    public function nextHop(): BelongsTo
    {
        return $this->belongsTo(DeviceNextHop::class, 'device_next_hop_id');
    }

    /**
     * The gateway this alert is about. Kept on the alert itself: the next-hop row is
     * deleted once the appliance stops listing it, and a recovered alert then had no
     * address left to show ("Gateway ? unreachable"). Null when it was never known.
     */
    public function gatewayIp(): ?string
    {
        return $this->gateway_ip ?: $this->nextHop?->ip_address ?: $this->device?->next_hop_ip ?: null;
    }

    public function gatewayInterface(): ?string
    {
        return $this->gateway_interface ?: $this->nextHop?->interface ?: null;
    }

    /**
     * Open alerts that current evidence still supports.
     *
     * An open row is NOT proof a gateway is down — it only records that one was, once.
     * The poller closes it on recovery, but it can only do that for an appliance it
     * reached: `show system nexthops` returning nothing (SSH refused, credentials
     * rotated, a replacement appliance whose output does not parse) makes NextHopPoller
     * return before the close, and the alert stays open for as long as SSH stays broken.
     * During an SD-WAN migration that is every appliance being swapped.
     *
     * So the alert is cross-checked against the next-hop it names, every time it is read:
     *  - the hop still reads DOWN, and was checked recently  → a real incident
     *  - the hop reads UP                                    → the close was missed
     *  - the hop row is gone                                 → orphaned by a prune
     *  - the hop has not been checked in a long time         → we do not know, and a
     *    guess is not an incident; a genuinely dark site raises its own device-down
     *    and SNMP WAN alarms, which do not depend on SSH
     */
    public function scopeStillFailing($query)
    {
        return $query->whereNull('ended_at')->whereHas('nextHop', fn ($q) => $q
            ->where('status', 'down')
            ->where('last_checked_at', '>=', now()->subMinutes(self::EVIDENCE_MINUTES)));
    }
}
