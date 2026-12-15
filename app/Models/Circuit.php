<?php

namespace App\Models;

use App\Support\OpsTime;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Circuit extends Model
{
    use HasFactory;

    protected $fillable = [
        'site_id',
        'isp_provider_id',
        'isp_name',
        'circuit_type',
        'ip_assignment',
        'monitor_via',
        'wan_interface',
        'ping_target',
        'circuit_id',
        'account_number',
        'support_phone',
        'monitored_ip',
        'subnet',
        'gateway_ip',
        'lec_name',
        'lec_circuit_id',
        'lec_support_phone',
        'notes',
        'isp_ticket',
        'dispatch_at',
        'dispatch_end_at',
        'dispatch_note',
        'install_date',
        'contract_end_date',
        'contract_term_months',
        'status',
        'monitoring_enabled',
        'sla_target_pct',
        'contract_down_mbps',
        'contract_up_mbps',
        'last_loss_pct',
        'sustained_loss_pct',
        'loss_polls_pct',
        // Loss the appliance measured on the traffic that actually crossed the
        // circuit. The ICMP figures beside it are a ping at the carrier's gateway,
        // which polices ICMP addressed to itself — see CircuitTransportLoss.
        'transport_loss_pct',
        'transport_rx_pkts',
        'transport_lost_pkts',
        'transport_sample_pkts',
        'transport_measured_at',
        'loss_peak_pct',
        'degraded_since',
        'watched_at',
        'watch_note',
        'watched_by_name',
        'last_checked_at',
        'last_measured_ok',
    ];

    protected $casts = [
        'last_checked_at' => 'datetime',
        'transport_measured_at' => 'datetime',
        'transport_loss_pct' => 'float',
        'last_measured_ok' => 'boolean',
        'dispatch_at' => 'datetime',
        'degraded_since' => 'datetime',
        'watched_at' => 'datetime',
        'dispatch_end_at' => 'datetime',
        'install_date' => 'date',
        'contract_end_date' => 'date',
        'monitoring_enabled' => 'boolean',
        'sla_target_pct' => 'float',
        'contract_down_mbps' => 'integer',
        'contract_up_mbps' => 'integer',
    ];

    /** Days until the contract expires (negative = already expired), or null if no end date. */
    public function daysToExpiry(): ?int
    {
        // Counted from TODAY on the operator's clock. In UTC the day rolls at 8pm
        // Eastern, so every evening this quietly reported one day fewer than the
        // wall calendar — the kind of off-by-one nobody reads as a bug.
        return OpsTime::daysUntil($this->contract_end_date);
    }

    /**
     * Contract lifecycle bucket for reports/alerts. Not a network severity — an
     * ops reminder: expired (critical), ≤30d (warning), ≤60d (notice), else ok.
     */
    public function contractStatus(): string
    {
        $d = $this->daysToExpiry();
        if ($d === null) {
            return 'none';
        }
        if ($d < 0) {
            return 'expired';
        }
        if ($d <= 30) {
            return 'warning';
        }
        if ($d <= 60) {
            return 'notice';
        }

        return 'ok';
    }

    /** Circuits whose contract expires within $days (or is already expired). */
    public function scopeExpiringWithin($query, int $days)
    {
        return $query->whereNotNull('contract_end_date')
            ->whereDate('contract_end_date', '<=', OpsTime::now()->addDays($days)->toDateString());
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(CircuitRenewal::class)->latest('created_at');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Additional sites this circuit serves (beyond its owner site). */
    public function sharedSites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'circuit_site', 'circuit_id', 'site_id');
    }

    public function ispProvider(): BelongsTo
    {
        return $this->belongsTo(IspProvider::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(CircuitAlert::class);
    }

    /** Every ISP ticket ever raised on this circuit — the trail behind isp_ticket. */
    public function ispTickets(): HasMany
    {
        return $this->hasMany(CircuitIspTicket::class);
    }

    /** Hop-by-hop probes of this circuit's path, newest first. */
    public function noraRequests(): HasMany
    {
        return $this->hasMany(NoraRequest::class)->latest('sent_at');
    }

    public function pathProbes(): HasMany
    {
        return $this->hasMany(CircuitPathProbe::class)->latest('ran_at');
    }

    public function latestAlert(): HasOne
    {
        return $this->hasOne(CircuitAlert::class)->latestOfMany('started_at');
    }

    public function metricHistory(): HasMany
    {
        return $this->hasMany(CircuitMetricHistory::class);
    }
}
