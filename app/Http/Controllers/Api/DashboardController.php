<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Anomaly;
use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceAlarmOccurrence;
use App\Models\DeviceInterface;
use App\Models\DeviceMetricHistory;
use App\Models\DeviceNextHop;
use App\Models\InterfaceAlert;
use App\Models\InterfaceMetricHistory;
use App\Models\LldpNeighbor;
use App\Models\MacAddress;
use App\Models\NextHopAlert;
use App\Models\NotificationChannel;
use App\Models\Site;
use App\Models\Tunnel;
use App\Models\TunnelAlert;
use App\Services\AlarmCircuitResolver;
use App\Services\CircuitBandwidth;
use App\Services\IncidentTicketService;
use App\Services\TunnelCorrelation;
use App\Support\GatewayAlarm;
use App\Support\Maintenance;
use App\Support\OpsTime;
use App\Support\TunnelAlarm;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    /**
     * How recently a device or circuit must have been measured for its verdict to
     * count. Devices are pinged every 30s and circuits every 60s, so this is many
     * cycles of slack — it catches a stopped poller, not a slow one.
     */
    private const MEASURED_WINDOW_MINUTES = 15;

    public function index(): JsonResponse
    {
        // The dashboard is polled by every open NOC screen AND the wallboard TV every
        // 15–30s, and the payload is fleet-wide (no per-user content), so one build
        // serves everyone. Fresh for 8s; for the next 37s a caller is answered at once
        // from the last build while ONE rebuild runs after the response. An 8s
        // remember() expired before the next 30s poll, so nearly every poll paid for a
        // full build. After 45s with no caller the next request builds inline, and an
        // operator's own write still flushes it (FlushDashboardCacheOnWrite).
        $payload = Cache::flexible('dashboard.payload', [8, 45], fn () => $this->buildDashboard());

        return response()->json($payload);
    }

    /**
     * Productivity signals for the dashboard's health hero + right rail — the 24h
     * alarm trend, MTTR, and the recurring problem sites. Heavier history queries than
     * the live payload, so cached longer (60s) and served from its own endpoint rather
     * than slowing the 15–30s dashboard poll.
     */
    public function insights(): JsonResponse
    {
        $payload = Cache::remember('dashboard.insights', 60, function () {
            $now = now();
            $dayAgo = $now->copy()->subDay();
            $weekAgo = $now->copy()->subDays(7);

            // 24h trend — alarms raised per hour (device alarms + circuit outages),
            // bucketed in PHP so it stays DB-portable (SQLite dev / MySQL prod).
            $raised = DeviceAlarm::where('first_seen_at', '>=', $dayAgo)->pluck('first_seen_at')
                ->concat(CircuitAlert::where('started_at', '>=', $dayAgo)->pluck('started_at'));
            $buckets = array_fill(0, 24, 0);
            foreach ($raised as $ts) {
                if (! $ts) {
                    continue;
                }
                // Carbon 3 (Laravel 12) returns a SIGNED diff — abs() so a past
                // timestamp buckets correctly instead of landing out of range.
                $h = 23 - (int) floor(abs($now->diffInSeconds($ts)) / 3600);
                if ($h >= 0 && $h < 24) {
                    $buckets[$h]++;
                }
            }

            // MTTR — median minutes to clear, over the last 7 days.
            $durations = DeviceAlarm::whereNotNull('cleared_at')->where('cleared_at', '>=', $weekAgo)
                ->get(['first_seen_at', 'cleared_at'])
                ->map(fn ($a) => $a->cleared_at && $a->first_seen_at ? abs($a->cleared_at->diffInSeconds($a->first_seen_at)) : null)
                ->filter();

            // Recurring problem sites — most alarms opened in 7 days.
            $offenders = DeviceAlarm::where('first_seen_at', '>=', $weekAgo)
                ->join('devices', 'device_alarms.device_id', '=', 'devices.id')
                ->join('sites', 'devices.site_id', '=', 'sites.id')
                ->selectRaw('sites.id as site_id, sites.name as site_name, COUNT(*) as c')
                ->groupBy('sites.id', 'sites.name')
                ->orderByDesc('c')->limit(6)->get()
                ->map(fn ($r) => ['site_id' => (int) $r->site_id, 'site_name' => $r->site_name, 'count' => (int) $r->c])
                ->values();

            return [
                'trend_24h' => array_values($buckets),
                'raised_24h' => array_sum($buckets),
                'resolved_24h' => DeviceAlarm::whereNotNull('cleared_at')->where('cleared_at', '>=', $dayAgo)->count(),
                'mttr_minutes' => $durations->count() ? (int) round($durations->median() / 60) : null,
                'top_offenders' => $offenders,
                'anomalies_open' => Anomaly::open()->count(),
            ];
        });

        // Deliberately OUTSIDE the cache and on the dashboard rather than only on
        // /api/health/pollers: nothing in the SPA reads that endpoint, so a warning
        // placed there is itself a blind spot. Nodus polled this fleet for weeks with
        // no notification channel enabled — every alarm raised, queued, delivered to
        // nobody — and no screen said so. The dashboard is the screen people watch.
        $payload['alerting'] = self::alertingSnapshot();

        return response()->json($payload);
    }

    /** @return array<string, mixed> */
    private function buildDashboard(): array
    {
        $alerts = $this->activeAlerts();

        // Resolved once and shared by the counts below: a device being worked on is
        // expected to be down, so its alarms are counted apart from the ones that
        // need somebody's attention.
        $maintenanceDeviceIds = Maintenance::deviceIds();

        // Stamped once, for EVERY alert type — the device alarm, but equally the port
        // down, the tunnel, the next-hop. A switch under a thirty-day window raises all
        // of them, and marking only one kind is how the dashboard ended up disagreeing
        // with itself about the same box.
        foreach ($alerts as $i => $a) {
            $alerts[$i]['in_maintenance'] = isset($maintenanceDeviceIds[$a['device_id'] ?? -1]);
        }

        // A hub holds a tunnel to every spoke, so when a SPOKE's transport fails the hub
        // alarms too ("to_<spoke>" tunnel down). Those belong to the spoke, not the hub —
        // the same correlation the Alarms/incidents view uses. Drop the suppressed hub
        // symptoms here so the hub stops SHOWING a branch's outage (e.g. #893/#000 no
        // longer display #063's wan0 tunnels) AND the bell stops COUNTING them.
        $suppressed = (new TunnelCorrelation)->analyze()['suppressed_alarm_ids'];
        if ($suppressed !== []) {
            $suppressedSet = array_flip($suppressed);
            $alerts = array_values(array_filter(
                $alerts,
                fn (array $a) => ! isset($suppressedSet[$a['alarm_ref'] ?? -1]),
            ));
        }

        // Raw signals drive the KPI counts (consistent with per-type cards); the
        // list shown to the NOC is correlated into incidents.
        $correlated = $this->withMasterTickets($this->correlate($alerts));

        // Everything below this line answers "what needs somebody's attention". A
        // planned window is not that, so the actionable set drops those alerts — while
        // the LIST built above keeps them, flagged. Suppressing and marking are not the
        // same thing: the alarm is still visible, it just stops shouting.
        $actionable = array_values(array_filter($alerts, fn (array $a) => ! ($a['in_maintenance'] ?? false)));

        // Devices that actually produced a reading inside the window. Bounded by
        // recorded_at so it reads the index rather than scanning the whole metric
        // history, and counted ONCE here rather than inline in the counts block.
        $measuredDevices = DeviceMetricHistory::where(
            'recorded_at', '>=', now()->subMinutes(self::MEASURED_WINDOW_MINUTES)
        )->distinct('device_id')->count('device_id');

        // Roll active-alert counts up to each alert's owning site. Maintenance is kept
        // apart so a site being worked on does not paint the map red — the Sites page
        // and the map show it as under maintenance instead.
        $alertsBySite = [];
        $maintenanceBySite = [];
        foreach ($alerts as $alert) {
            if ($alert['site_id'] === null) {
                continue;
            }
            if ($alert['in_maintenance'] ?? false) {
                $maintenanceBySite[$alert['site_id']] = ($maintenanceBySite[$alert['site_id']] ?? 0) + 1;
            } else {
                $alertsBySite[$alert['site_id']] = ($alertsBySite[$alert['site_id']] ?? 0) + 1;
            }
        }

        $siteNames = Site::pluck('name', 'id');

        $sites = Site::query()
            ->withCount(['devices', 'circuits'])
            ->orderBy('name')
            ->get()
            ->map(function (Site $site) use ($alertsBySite, $maintenanceBySite) {
                $activeAlertCount = $alertsBySite[$site->id] ?? 0;
                $maintenanceCount = $maintenanceBySite[$site->id] ?? 0;

                return [
                    'id' => $site->id,
                    'name' => $site->name,
                    'latitude' => $site->latitude,
                    'longitude' => $site->longitude,
                    'device_count' => $site->devices_count,
                    'circuit_count' => $site->circuits_count,
                    'active_alert_count' => $activeAlertCount,
                    // Counted, not hidden: "quiet" and "being worked on" are different
                    // sentences and the map must not say the first when it means the second.
                    'maintenance_alert_count' => $maintenanceCount,
                    'health' => $activeAlertCount > 0
                        ? 'critical'
                        : ($maintenanceCount > 0 ? 'maintenance' : 'good'),
                ];
            })
            ->values();

        return [
            'sites' => $sites,
            'availability' => $this->availability(),
            'traffic' => $this->traffic(),
            // Contract accountability: circuits whose service contract expires within
            // 60 days (or already has). An ops reminder, deliberately NOT in the NOC
            // alarm stream — surfaced as its own dashboard widget.
            'contracts_expiring' => Circuit::expiringWithin(60)->with('site:id,name')
                ->orderBy('contract_end_date')->get()
                ->map(fn (Circuit $c) => [
                    'id' => $c->id,
                    'circuit_id' => $c->circuit_id,
                    'isp_name' => $c->isp_name,
                    'site_name' => $c->site?->name,
                    'contract_end_date' => $c->contract_end_date?->toDateString(),
                    'days_to_expiry' => $c->daysToExpiry(),
                    'status' => $c->contractStatus(),
                ])->values(),
            // site_id is kept so the map can show a location's alarms on click;
            // site_name so the list can say WHERE without a lookup — a circuit id
            // alone ("Lumen — DSLTL18-23703944") does not tell an operator the site.
            'alerts' => collect($correlated)->map(
                fn (array $a) => collect($this->withSiteName($a, $siteNames))
                    ->put('previous_ticket_number', $a['previous_ticket_number'] ?? null)
                    ->put('support_phone', $a['support_phone'] ?? null)
            )->values(),
            'counts' => [
                'sites' => Site::count(),
                'devices' => Device::count(),
                // Derived from the alert list so a hand-cleared outage drops out of
                // both the KPI and the list together.
                'circuits_down' => collect($alerts)->where('type', 'circuit')->count(),
                // Admin-down (disabled/unused) ports are excluded — an intentional
                // shutdown is not an outage.
                'interfaces_down' => DeviceInterface::where('status', 'down')->where('admin_status', 'up')
                    ->where('alarm_suppressed', false)
                    ->whereHas('alerts', fn ($q) => $q->whereNull('ended_at'))->count(),
                // Derived from the alert list (like circuits_down) so the KPI count
                // ALWAYS equals what the drill-down lists. Includes SSH-down tunnels
                // AND the appliance's SNMP 'ec:…:Tunnel' rollup (SNMP is authoritative:
                // a real tunnels-down alarm must count even when the slow SSH table is
                // stale-all-up) — each is a clickable type='tunnel' entry below.
                'tunnels_down' => collect($alerts)->where('type', 'tunnel')->count(),
                // Quality breaches are degraded-not-down; counted separately so the
                // outage KPI stays honest.
                'tunnels_degraded' => collect($alerts)->where('type', 'tunnel-quality')->count(),
                // Tunnel-down SNMP alarms are counted in the Tunnels KPI, not here.
                // Alarms on a device under an active maintenance window are expected
                // and are counted separately, the way circuits_maintenance already
                // works. Not deleted and not hidden — a maintenance device is NOT
                // healthy — but it does not belong in the number an operator scans
                // to decide whether anything needs attention.
                'active_alarms' => DeviceAlarm::whereNull('cleared_at')->get()
                    ->reject(fn ($a) => $this->isTunnelAlarm((string) $a->alarm_id))
                    ->reject(fn ($a) => isset($maintenanceDeviceIds[$a->device_id]))->count(),
                'alarms_maintenance' => DeviceAlarm::whereNull('cleared_at')->get()
                    ->reject(fn ($a) => $this->isTunnelAlarm((string) $a->alarm_id))
                    ->filter(fn ($a) => isset($maintenanceDeviceIds[$a->device_id]))->count(),
                'devices_maintenance' => count($maintenanceDeviceIds),
                // Raw pre-grouping signal count — stays consistent with the per-type KPI
                // cards (circuits_down / tunnels_down / …), each a raw signal count.
                'active_alerts' => count($actionable),
                // The same signals, on devices under an active window. Shown beside the
                // figure above so a small number reads as "3 are planned", never as
                // "nothing is wrong".
                'alerts_maintenance' => count($alerts) - count($actionable),
                // The BELL badge counts the CORRELATED incidents actually shown in the
                // list, not the raw signals. Otherwise the bell reads a big number (e.g.
                // 18 = 3 alarms + 15 hub tunnels) that never matches the dashboard's
                // grouped list and barely moves when one alarm is cleared.
                'active_incidents' => count($this->correlate($actionable)),

                // Denominators. A headline count without one is unreadable: "4
                // impacted" means something different across 12 sites than across 131,
                // and the operator should not have to know the fleet size by heart.
                'sites_impacted' => collect($sites)->where('health', 'critical')->count(),

                // "Reachable" and "up" are claims, and a claim needs a measurement
                // behind it. Both of these used to be total-minus-known-broken, so a
                // device nobody had pinged and a circuit nobody had probed counted as
                // healthy — the reassuring denominator stayed at 304 of 304 whether
                // the pollers were running or not. On 15 September the circuit poller
                // was being killed every sweep and the fleet still read all-green
                // until the alarms caught up.
                //
                // Anything not measured inside its window is now counted separately
                // and excluded from the healthy figure, so an unmeasured fleet can
                // never render as an agreeing one.
                // Clamped: a device can be unreachable AND unmeasured at once (its
                // alarm outlives the poll that raised it), and subtracting one set
                // from the other must never produce a negative headline figure.
                'devices_reachable' => max(0, $measuredDevices - DeviceAlarm::deviceDown()
                    ->distinct('device_id')->count('device_id')),
                'devices_unmeasured' => max(0, Device::count() - $measuredDevices),
                'circuits_total' => Circuit::count(),
                'circuits_up' => Circuit::where('status', 'up')
                    ->where('last_checked_at', '>=', now()->subMinutes(self::MEASURED_WINDOW_MINUTES))
                    ->where(fn ($q) => $q->whereNull('last_measured_ok')->orWhere('last_measured_ok', true))
                    ->count(),
                'circuits_unmeasured' => Circuit::where('monitoring_enabled', true)
                    ->where(fn ($q) => $q->whereNull('last_checked_at')
                        ->orWhere('last_checked_at', '<', now()->subMinutes(self::MEASURED_WINDOW_MINUTES))
                        ->orWhere('last_measured_ok', false))
                    ->count(),
                'circuits_maintenance' => Circuit::where('monitoring_enabled', false)->count(),
                'tunnels_total' => Tunnel::count(),
                'interfaces_total' => DeviceInterface::count(),
                // Ports deliberately muted at onboarding (unused, admin-down). Shown
                // beside the interfaces-down figure so a quiet number reads as
                // "8 are muted", never as "nothing is wrong".
                'interfaces_suppressed' => DeviceInterface::where('alarm_suppressed', true)->count(),
            ],
            'trends' => $this->trends(),
            // What closed since the operator's day began. Real information for a
            // two-person team handing over — and it is what fills the panel when
            // the active list is short, instead of empty space.
            'resolved_today' => $this->resolvedToday(),
        ];
    }

    /**
     * A unified, newest-first list of everything currently in an alert state.
     *
     * @return array<int, array<string, mixed>>
     */
    private function activeAlerts(): array
    {
        $alerts = [];

        $downCircuits = Circuit::where('status', 'down')
            ->where('monitoring_enabled', true) // circuits in maintenance don't alarm
            ->with([
                'ispProvider',
                'alerts' => fn ($q) => $q->whereNull('ended_at')->with(['acknowledgedBy:id,name', 'dispatchBy:id,name'])->latest('started_at'),
                'latestAlert.clearedBy:id,name',
            ])
            ->get();
        foreach ($downCircuits as $circuit) {
            $open = $circuit->alerts->first();
            // A NOC hand-cleared this outage (false positive / maintenance) while
            // the circuit is still physically down: suppress it until a real flap
            // reopens a fresh alert. Same "no-resurrect" rule device alarms use.
            if (! $open && optional($circuit->latestAlert)->cleared_manually) {
                continue;
            }
            // Prefer the ISP provider's shared support line; fall back to any
            // legacy per-circuit number.
            $supportPhone = optional($circuit->ispProvider)->support_phone ?? $circuit->support_phone;

            // The most recent ISP ticket previously logged for this circuit
            // (from an earlier outage), so a recurring issue can reference or
            // reopen it rather than losing the history when the alert cleared.
            $previousTicket = $circuit->alerts()
                ->whereNotNull('ticket_number')
                ->when($open, fn ($q) => $q->where('id', '!=', $open->id))
                ->latest('started_at')
                ->value('ticket_number');

            $alerts[] = [
                'key' => "circuit-{$circuit->id}",
                'type' => 'circuit',
                'title' => "{$circuit->isp_name} — {$circuit->circuit_id}",
                'subtitle' => 'Circuit down',
                'detail' => "Monitored IP {$circuit->monitored_ip}",
                'severity' => 'critical',
                'started_at' => optional($open)->started_at ?? $circuit->last_checked_at,
                // Live signal for the alarm readout gauge.
                'loss_pct' => $circuit->sustained_loss_pct ?? $circuit->last_loss_pct,
                'transport_reason' => $circuit->transport_reason,
                'ticket_number' => optional($open)->ticket_number,
                'previous_ticket_number' => $previousTicket,
                'support_phone' => $supportPhone,
                'acknowledged_at' => optional($open)->acknowledged_at,
                'acknowledged_by' => optional(optional($open)->acknowledgedBy)->name,
                'device_id' => null,
                'circuit_id' => $circuit->id,
                'site_id' => $circuit->site_id,
                // Current ISP ticket + field-dispatch ETA (editable inline; circuit-level, so
                // independent of the outage row and shared with the circuits page/wallboard).
                'isp_ticket' => $circuit->isp_ticket,
                'isp_ticket_url' => "/api/circuits/{$circuit->id}/isp-ticket",
                'dispatch_at' => optional($circuit->dispatch_at)->toIso8601String(),
                'dispatch_end_at' => optional($circuit->dispatch_end_at)->toIso8601String(),
                'dispatch_note' => $circuit->dispatch_note,
                'dispatch_url' => "/api/circuits/{$circuit->id}/isp-dispatch",
                // In-place NOC actions, same as the By-ISP view: ack/clear via the circuit,
                // "mute" = pause monitoring (admin).
                'actions' => [
                    'ack' => ['url' => "/api/circuits/{$circuit->id}/acknowledge"],
                    'clear' => ['url' => "/api/circuits/{$circuit->id}/clear"],
                    'mute' => ['url' => "/api/circuits/{$circuit->id}/monitoring", 'body' => ['enabled' => false], 'label' => 'Pause circuit', 'admin' => true],
                ],
            ];
        }

        // Only interfaces with an ACTIVE (uncleared) alert are alarming. Requiring
        // an open alert means: a manually-cleared alert drops off the dashboard even
        // though the port is still physically down (the NOC handled it), and logical
        // sub-units (ge-0/0/28.0) — which never raise their own alert — are excluded
        // so they don't double-count the physical parent.
        $downInterfaces = DeviceInterface::where('status', 'down')->where('admin_status', 'up')
            ->where('alarm_suppressed', false) // false-alarm/unused ports muted at onboarding
            ->whereHas('alerts', fn ($q) => $q->whereNull('ended_at'))
            ->with(['device', 'alerts' => fn ($q) => $q->whereNull('ended_at')->latest('started_at')])
            ->get();

        // What was LAST CONNECTED to each down port — the LLDP neighbour it dropped and
        // the last MAC it learned — so the operator sees what was there before it went dark.
        $ifDeviceIds = $downInterfaces->pluck('device_id')->filter()->unique();
        $neighborByKey = $ifDeviceIds->isEmpty() ? [] : LldpNeighbor::whereIn('device_id', $ifDeviceIds)
            ->orderByDesc('last_seen_at')->get()
            ->reduce(function (array $m, LldpNeighbor $n) {
                $m[$n->device_id.':'.strtolower((string) $n->local_port)] ??= $n;

                return $m;
            }, []);
        $macByIf = $downInterfaces->pluck('id')->isEmpty() ? collect() : MacAddress::whereIn('device_interface_id', $downInterfaces->pluck('id'))
            ->orderByDesc('last_seen_at')->get()->groupBy('device_interface_id');

        foreach ($downInterfaces as $interface) {
            $open = $interface->alerts->first();
            $nb = $neighborByKey[$interface->device_id.':'.strtolower((string) $interface->if_name)] ?? null;
            $lastNeighbor = $nb
                ? trim(($nb->remote_sysname ?: $nb->remote_chassis_id ?: 'unknown').($nb->remote_port ? " · {$nb->remote_port}" : ''))
                : null;
            $lastMac = optional($macByIf->get($interface->id))->first();
            $alerts[] = [
                'key' => "interface-{$interface->id}",
                'type' => 'interface',
                'title' => optional($interface->device)->name.' · '.$interface->if_name,
                'subtitle' => 'Interface down',
                'detail' => optional($interface->device)->vendor.' '.optional($interface->device)->model,
                // X.733: a down interface is only service-affecting (critical) when it's
                // an UPLINK/trunk. A plain access port (a laptop unplugged for a meeting)
                // is a WARNING. The poller already computed this per-alert — honour it
                // instead of blanket-reddening every port-down on the NOC wall.
                'severity' => optional($open)->severity ?? 'warning',
                'started_at' => optional($open)->started_at ?? $interface->last_polled_at,
                'ticket_number' => null,
                'device_id' => $interface->device_id,
                'device_name' => optional($interface->device)->name,
                // Carried so the dashboard can jump straight to THIS port on the device page.
                'if_name' => $interface->if_name,
                'interface_id' => $interface->id,
                // What was on the port before it went down — LLDP neighbour + last MAC.
                'last_neighbor' => $lastNeighbor,
                'last_mac' => $lastMac ? trim(($lastMac->mac ?? '').($lastMac->oui_vendor ? " · {$lastMac->oui_vendor}" : '')) : null,
                'acknowledged_at' => optional($open)->acknowledged_at,
                'circuit_id' => null,
                'site_id' => optional($interface->device)->site_id,
                // Ack/clear via the interface alert; "mute" = suppress the port (admin).
                'actions' => [
                    'ack' => $open ? ['url' => "/api/interface-alerts/{$open->id}/acknowledge"] : null,
                    'clear' => $open ? ['url' => "/api/interface-alerts/{$open->id}/clear"] : null,
                    'mute' => ['url' => "/api/interfaces/{$interface->id}/suppress", 'label' => 'Mute port', 'admin' => true],
                ],
            ];
        }

        $downTunnels = Tunnel::where('status', 'down')
            ->with(['device.tunnels', 'device.nextHops', 'latestAlert', 'alerts' => fn ($q) => $q->whereNull('ended_at')->latest('started_at')])
            ->get();
        foreach ($downTunnels as $tunnel) {
            $open = $tunnel->alerts->first();
            // Stuck-bell fix: a NOC hand-cleared this tunnel while it is still
            // oper-down (peer decommissioned, or a false down handled manually) —
            // suppress it until a real flap reopens a fresh alert, exactly like
            // circuits (above). Without this, a manually-cleared tunnel stayed in
            // the bell/tunnels_down count forever with no clearable alert.
            if (! $open && optional($tunnel->latestAlert)->cleared_manually) {
                continue;
            }
            $alerts[] = [
                'key' => "tunnel-{$tunnel->id}",
                'type' => 'tunnel',
                'title' => optional($tunnel->device)->name.' · '.$tunnel->tunnel_name,
                'subtitle' => 'Tunnel down',
                'detail' => 'SD-WAN overlay',
                // X.733: critical only when the site is isolated. A single tunnel down
                // while another path survives is DEGRADED → warning (SD-WAN rerouted).
                'severity' => ($tunnel->device && $tunnel->device->hasWorkingWan()) ? 'warning' : 'critical',
                'started_at' => optional($open)->started_at ?? $tunnel->last_checked_at,
                'ticket_number' => null,
                // The alert row behind this entry, so the NOC can actually clear it.
                // Without a ref the dashboard filtered these out of the selectable
                // set entirely ("only alerts backed by a DeviceAlarm can be cleared"),
                // and a tunnel whose peer had migrated away — permanently down, never
                // coming back up on that name — had no route to being silenced at all.
                // The clear endpoint and the cleared_manually column both already
                // existed; nothing ever called them.
                'tunnel_alert_ref' => optional($open)->id,
                'device_id' => $tunnel->device_id,
                'device_name' => optional($tunnel->device)->name,
                'circuit_id' => null,
                'site_id' => optional($tunnel->device)->site_id,
            ];
        }

        // EdgeConnect tunnel-down SNMP alarms — the 'ec:…:Tunnel' rollup AND every
        // per-tunnel 'ec:…:to_<peer>' alarm — are TUNNEL signals, not generic
        // alarms. Classify them ALL as type='tunnel' so a hub with one down tunnel
        // and a hub with three read the same way (previously the per-tunnel alarms
        // were generic 'alarm's, so 3-on-a-device collapsed into a "Device alarms"
        // incident while a 1-tunnel hub showed its tunnel plainly). Skip devices the
        // SSH tunnel table already covers, so a tunnel is counted once.
        $sshTunnelDeviceIds = $downTunnels->pluck('device_id')->filter()->unique()->all();
        $allOpenAlarms = DeviceAlarm::whereNull('cleared_at')->with(['device.tunnels', 'device.nextHops', 'acknowledgedBy:id,name'])->get();
        [$tunnelAlarms, $genericAlarms] = $allOpenAlarms->partition(fn ($a) => $this->isTunnelAlarm((string) $a->alarm_id));

        // Map SD-WAN transport alarms (gateway / IP-SLA / tunnel) to the ISP circuit they
        // ride, so the operator can log an ISP dispatch ticket right on the alarm — even
        // when the ping still answers and there's no open outage row to hang it on.
        $edgeSiteIds = $allOpenAlarms->map(fn ($a) => optional($a->device)->site_id)->filter()->unique();
        $circuitsBySite = $edgeSiteIds->isEmpty() ? collect() : Circuit::whereIn('site_id', $edgeSiteIds)->get()->groupBy('site_id');
        $alarmResolver = new AlarmCircuitResolver;
        $circuitForAlarm = []; // DeviceAlarm id => Circuit
        foreach ($allOpenAlarms as $a) {
            $siteId = optional($a->device)->site_id;
            if ($siteId === null) {
                continue;
            }
            $c = $alarmResolver->resolve((string) $a->alarm_id, (string) $a->description,
                $circuitsBySite[$siteId] ?? collect(), optional($a->device)->nextHops ?? collect());
            if ($c) {
                $circuitForAlarm[$a->id] = $c;
            }
        }
        $ispTicketFor = function (int $alarmId) use ($circuitForAlarm): array {
            $c = $circuitForAlarm[$alarmId] ?? null;

            return $c ? ['circuit_id' => $c->id, 'isp_name' => $c->isp_name, 'circuit_code' => $c->circuit_id, 'isp_ticket' => $c->isp_ticket,
                'isp_ticket_url' => "/api/circuits/{$c->id}/isp-ticket",
                'dispatch_at' => optional($c->dispatch_at)->toIso8601String(),
                'dispatch_end_at' => optional($c->dispatch_end_at)->toIso8601String(), 'dispatch_note' => $c->dispatch_note,
                'dispatch_url' => "/api/circuits/{$c->id}/isp-dispatch"] : [];
        };

        foreach ($tunnelAlarms as $alarm) {
            if (in_array($alarm->device_id, $sshTunnelDeviceIds, true)) {
                continue; // the SSH table already lists this appliance's tunnels
            }
            $peer = $this->tunnelAlarmPeer((string) $alarm->alarm_id);
            $isQuality = $this->isQualityAlarm($alarm->description);
            $alerts[] = array_merge([
                'key' => "tunnel-snmp-{$alarm->id}",
                // The row this alert came from, so the operator can select it for a
                // bulk clear. Only alerts backed by a DeviceAlarm carry one.
                'alarm_ref' => $alarm->id,
                // A separate category so quality breaches can be filtered, counted
                // and cleared in bulk without touching real outages.
                'type' => $isQuality ? 'tunnel-quality' : 'tunnel',
                'title' => optional($alarm->device)->name.' · '.($peer !== '' ? "tunnel to {$peer}" : 'tunnels down'),
                'subtitle' => $isQuality ? 'Link quality threshold' : 'Tunnel down',
                'detail' => $alarm->description ?: 'SD-WAN tunnel down (SNMP).',
                // Quality breaches keep the poller's stored severity. A tunnel-DOWN
                // is X.733-graded by WAN health: warning if the appliance still has a
                // working path (degraded/rerouted), critical only if it's isolated.
                'severity' => $isQuality
                    ? ($alarm->severity ?: 'warning')
                    : (($alarm->device && $alarm->device->hasWorkingWan()) ? 'warning' : 'critical'),
                'started_at' => $alarm->first_seen_at,
                'ticket_number' => $alarm->ticket_number,
                'device_id' => $alarm->device_id,
                'device_name' => optional($alarm->device)->name,
                'circuit_id' => null,
                'site_id' => optional($alarm->device)->site_id,
                'acknowledged_at' => $alarm->acknowledged_at,
                'actions' => [
                    'ack' => ['url' => "/api/alarms/{$alarm->id}/acknowledge"],
                    'clear' => ['url' => "/api/alarms/{$alarm->id}/clear"],
                    'mute' => null,
                ],
            ], $ispTicketFor($alarm->id));
        }

        // Everything else stays a generic Orchestrator alarm (tunnel alarms above
        // are counted in the Tunnels KPI, not here).
        //
        // Gateway alarms among them name a next-hop IP. SSH opens its own NextHopAlert
        // on the same IP, so the one fault used to be listed twice with two different
        // wordings and two different severities (#075 wan0: one critical, one warning).
        // SNMP is authoritative, so the SNMP row is the one that stays — and it borrows
        // the interface name from the next-hop table, which SNMP does not carry.
        $gatewayAlarmIps = GatewayAlarm::ipsByDevice($genericAlarms);

        // stillFailing(), not just "open": an alert whose next-hop now reads up — or
        // whose appliance stopped answering SSH, so nothing ever closed it — is a
        // leftover, not an incident. See NextHopAlert::scopeStillFailing.
        $openNextHops = NextHopAlert::stillFailing()->with(['device', 'nextHop'])->get();

        // The SSH row graded itself critical when NO other next-hop was up — it was the
        // only signal that knew the appliance had lost every uplink. The appliance's own
        // alarm grades one gateway and often calls it minor, so dropping the SSH row
        // without its verdict turns "this site is isolated" into a warning. Carry it.
        $isolatedByGateway = [];
        foreach ($openNextHops as $nh) {
            $ip = optional($nh->nextHop)->ip_address ?? optional($nh->device)->next_hop_ip;
            if (! GatewayAlarm::covers($gatewayAlarmIps, $nh->device_id, $ip)) {
                continue;   // not suppressed — it still speaks for itself below
            }
            $othersUp = DeviceNextHop::where('device_id', $nh->device_id)
                ->when($nh->nextHop, fn ($q) => $q->where('id', '!=', $nh->nextHop->id))
                ->where('status', 'up')->exists();
            if (! $othersUp) {
                $isolatedByGateway[$nh->device_id][strtolower(trim((string) $ip))] = true;
            }
        }
        $gatewaySeverity = function (DeviceAlarm $alarm) use ($isolatedByGateway): string {
            $own = $alarm->severity === 'critical' ? 'critical' : 'warning';
            $ip = GatewayAlarm::gatewayIp((string) $alarm->alarm_id);

            return $ip !== null && isset($isolatedByGateway[$alarm->device_id][$ip]) ? 'critical' : $own;
        };
        $gatewayIface = function (DeviceAlarm $alarm): string {
            $ip = GatewayAlarm::gatewayIp((string) $alarm->alarm_id);
            if ($ip === null) {
                return '';
            }
            $nh = optional($alarm->device)->nextHops?->first(
                fn ($n) => strtolower(trim((string) $n->ip_address)) === $ip,
            );

            return $nh && $nh->interface ? " ({$nh->interface})" : '';
        };
        foreach ($genericAlarms as $alarm) {
            // A device that has stopped answering ICMP is DOWN — the most severe,
            // most actionable state. Surface it as such (not a vague "Orchestrator
            // alarm"), always critical, and tag it so same-site downs correlate into
            // one site-outage incident rather than a wall of separate criticals.
            $isDown = (string) $alarm->alarm_id === 'device-unreachable';
            $alerts[] = array_merge([
                'key' => "alarm-{$alarm->id}",
                'alarm_ref' => $alarm->id,
                'type' => 'alarm',
                'is_device_down' => $isDown,
                // Lead with the human description (e.g. "NTP not synchronized"), not the raw
                // code (ec:262153:System) — the operator needs to know WHAT it is at a glance;
                // the code stays available as event_id + in detail.
                'title' => optional($alarm->device)->name.($isDown ? ' — DOWN' : ' — '.($alarm->description ?: $alarm->alarm_id)),
                'subtitle' => $isDown ? 'Device unreachable (ICMP) — DOWN' : 'Orchestrator alarm',
                'detail' => $isDown ? $alarm->description : "{$alarm->description}{$gatewayIface($alarm)} · {$alarm->alarm_id}",
                'severity' => $isDown ? 'critical' : $gatewaySeverity($alarm),
                'started_at' => $alarm->first_seen_at,
                'ticket_number' => $alarm->ticket_number,
                'device_id' => $alarm->device_id,
                'device_name' => optional($alarm->device)->name,
                'device_ip' => optional($alarm->device)->ip_address,
                'event_id' => $alarm->alarm_id,
                'alarm_db_id' => $alarm->id,
                'acknowledged_at' => $alarm->acknowledged_at,
                'acknowledged_by' => optional($alarm->acknowledgedBy)->name,
                'circuit_id' => null,
                'site_id' => optional($alarm->device)->site_id,
                'actions' => [
                    'ack' => ['url' => "/api/alarms/{$alarm->id}/acknowledge"],
                    'clear' => ['url' => "/api/alarms/{$alarm->id}/clear"],
                    'mute' => null,
                ],
            ], $ispTicketFor($alarm->id));
        }

        foreach ($openNextHops as $nextHop) {
            $nh = $nextHop->nextHop;
            $ip = optional($nh)->ip_address ?? optional($nextHop->device)->next_hop_ip;
            // SNMP already reports this exact gateway down on this device. One fault,
            // one row — see App\Support\GatewayAlarm.
            if (GatewayAlarm::covers($gatewayAlarmIps, $nextHop->device_id, $ip)) {
                continue;
            }
            $intf = optional($nh)->interface ? " ({$nh->interface})" : '';
            // Critical only if every WAN next-hop is down; warning if another is up.
            $othersUp = $nextHop->device_id
                ? DeviceNextHop::where('device_id', $nextHop->device_id)
                    ->when($nh, fn ($q) => $q->where('id', '!=', $nh->id))
                    ->where('status', 'up')->exists()
                : false;

            $alerts[] = [
                'key' => "next_hop-{$nextHop->id}",
                'type' => 'next_hop',
                'title' => optional($nextHop->device)->name.' — next-hop'.$intf,
                'subtitle' => 'Next-hop unreachable',
                'detail' => "Gateway {$ip}{$intf}",
                'severity' => $othersUp ? 'warning' : 'critical',
                'started_at' => $nextHop->started_at,
                'ticket_number' => null,
                'device_id' => $nextHop->device_id,
                'device_name' => optional($nextHop->device)->name,
                'circuit_id' => null,
                'site_id' => optional($nextHop->device)->site_id,
            ];
        }

        usort($alerts, fn ($a, $b) => (string) $b['started_at'] <=> (string) $a['started_at']);

        return $alerts;
    }

    /**
     * Roll the raw signals into incidents so a NOC sees one actionable item per
     * outage, not a wall of symptoms. A device outage lights up several signals at
     * once (interface + next-hop + tunnel + Orchestrator alarms) that are all one
     * problem — group them by device; the drill-down keeps every member with its
     * own detail, ticket and actions. Circuits (no device) and lone signals stay
     * standalone.
     *
     * @param  array<int, array<string, mixed>>  $alerts
     * @return array<int, array<string, mixed>>
     */
    private function correlate(array $alerts): array
    {
        $byDevice = [];
        $out = [];
        foreach ($alerts as $a) {
            if ($a['device_id']) {
                $byDevice[$a['device_id']][] = $a;
            } else {
                $out[] = $a; // circuits etc. — nothing to correlate them with
            }
        }

        $deviceLevel = [];
        foreach ($byDevice as $members) {
            $deviceLevel[] = count($members) === 1 ? $members[0] : $this->makeIncident($members);
        }

        // One outage, one row. The circuit-down row and the appliance signals that map
        // to that same circuit are the same failure: on #207 St Cloud the dashboard
        // listed "Lumen — 448927876 · Circuit down" and "SC207-ECB01 · SD-WAN overlay
        // degraded" as two items, with three tickets hidden in the second. Fold them
        // only when the appliance's signals name exactly ONE circuit.
        $circuitRows = [];
        foreach ($out as $i => $o) {
            if (($o['type'] ?? '') === 'circuit' && ! empty($o['circuit_id'])) {
                $circuitRows[$o['circuit_id']] = $i;
            }
        }
        foreach ($deviceLevel as $d => $item) {
            $cids = $this->circuitIdsOf($item);
            if (count($cids) === 1 && isset($circuitRows[$cids[0]], $out[$circuitRows[$cids[0]]])) {
                $deviceLevel[$d] = $this->makeCircuitOutage($out[$circuitRows[$cids[0]]], $item);
                unset($out[$circuitRows[$cids[0]]]);
            }
        }
        $out = array_values($out);

        // Site-level correlation: when 2+ DEVICES at one site are all unreachable,
        // that is a single site outage (the site went dark from the WAN edge / power
        // — the SD-WAN appliance and the switch behind it drop together), not two
        // unrelated criticals. Group them so the NOC sees one actionable incident.
        // "Down" = a standalone unreachable alert, OR a device incident whose
        // signals include the unreachable one (the box went down and took its
        // interfaces/tunnels with it).
        $isDown = fn ($a) => ($a['is_device_down'] ?? false) === true
            || (($a['type'] ?? '') === 'incident'
                && collect($a['members'] ?? [])->contains(fn ($m) => ($m['is_device_down'] ?? false) === true));
        [$downs, $others] = collect($deviceLevel)->partition($isDown);
        foreach ($others as $o) {
            $out[] = $o;
        }
        foreach ($downs->groupBy('site_id') as $siteId => $group) {
            if ($siteId !== '' && $siteId !== null && $group->count() >= 2) {
                $out[] = $this->makeSiteOutage($group->values()->all());
            } else {
                foreach ($group as $g) {
                    $out[] = $g;
                }
            }
        }

        // Critical first, then most recent onset.
        usort($out, function ($a, $b) {
            $sev = fn ($x) => ($x['severity'] ?? 'warning') === 'critical' ? 0 : 1;

            return $sev($a) <=> $sev($b) ?: (string) $b['started_at'] <=> (string) $a['started_at'];
        });

        return $out;
    }

    /**
     * Build one correlated incident from several signals on the same device.
     *
     * @param  array<int, array<string, mixed>>  $members
     * @return array<string, mixed>
     */
    private function makeIncident(array $members): array
    {
        $device = $members[0]['device_name'] ?? 'Device';
        $deviceId = $members[0]['device_id'];
        $siteId = $members[0]['site_id'] ?? null;

        $types = array_column($members, 'type');
        $severity = in_array('critical', array_column($members, 'severity'), true) ? 'critical' : 'warning';

        // Incident onset = the earliest member.
        $starts = array_values(array_filter(array_column($members, 'started_at')));
        sort($starts);
        $startedAt = $starts[0] ?? null;

        // Root headline from the causal chain: a down WAN next-hop points at the
        // local access link (check interface/cable, then ISP); tunnels-only points
        // at the overlay; otherwise it's just device alarms.
        if (in_array('next_hop', $types, true)) {
            $subtitle = 'WAN uplink down — check interface & cable, then ISP ticket';
        } elseif (in_array('interface', $types, true)) {
            $subtitle = 'Interface down';
        } elseif (in_array('tunnel', $types, true)) {
            $subtitle = 'SD-WAN overlay degraded';
        } else {
            $subtitle = 'Device alarms';
        }

        // Surface a single, unambiguous port / circuit from the members so the incident
        // HEADLINE behaves like a standalone alarm — deep-link to the one port, and log the
        // ISP ticket on the one circuit — instead of losing those affordances to grouping.
        $ifMembers = array_values(array_filter($members, fn ($m) => ($m['type'] ?? '') === 'interface' && ! empty($m['if_name'])));
        $onePort = count($ifMembers) === 1 ? $ifMembers[0] : null;
        $ispMember = collect($members)->first(fn ($m) => ! empty($m['isp_ticket_url']));

        // Human breakdown of what's firing, e.g. "1 interface · 1 next-hop · 3 Orchestrator".
        $labels = ['interface' => 'interface', 'next_hop' => 'next-hop', 'tunnel' => 'tunnel', 'alarm' => 'Orchestrator'];
        $counts = array_count_values($types);
        $parts = [];
        foreach ($counts as $t => $n) {
            $parts[] = "{$n} ".($labels[$t] ?? $t).($n > 1 && $t !== 'alarm' ? 's' : '');
        }

        return [
            'key' => "incident-device-{$deviceId}",
            'type' => 'incident',
            // Every signal here is from one device, so the window either covers the
            // incident or it does not. Carried up because the grouped row is what the
            // operator actually reads — an unflagged headline over flagged members
            // reads as an unexplained critical.
            'in_maintenance' => ! collect($members)->contains(fn ($m) => ! ($m['in_maintenance'] ?? false)),
            'title' => $device,
            'subtitle' => $subtitle,
            'detail' => count($members).' correlated signals: '.implode(' · ', $parts),
            'severity' => $severity,
            'started_at' => $startedAt,
            'device_id' => $deviceId,
            'circuit_id' => $ispMember['circuit_id'] ?? null,
            'site_id' => $siteId,
            // Carried up from the members so the headline row can deep-link to the one port
            // and log the one circuit's ISP ticket (null when it's ambiguous).
            'if_name' => $onePort['if_name'] ?? null,
            'interface_id' => $onePort['interface_id'] ?? null,
            'isp_name' => $ispMember['isp_name'] ?? null,
            'isp_ticket' => $ispMember['isp_ticket'] ?? null,
            'isp_ticket_url' => $ispMember['isp_ticket_url'] ?? null,
            'dispatch_at' => $ispMember['dispatch_at'] ?? null,
            'dispatch_end_at' => $ispMember['dispatch_end_at'] ?? null,
            'dispatch_note' => $ispMember['dispatch_note'] ?? null,
            'dispatch_url' => $ispMember['dispatch_url'] ?? null,
            'member_count' => count($members),
            // Symptoms newest-first inside the drill-down; each keeps its actions.
            'members' => collect($members)->sortByDesc('started_at')->values()->all(),
        ];
    }

    /**
     * Distinct circuits the appliance signals of one item map to.
     *
     * @param  array<string, mixed>  $item
     * @return array<int, int>
     */
    private function circuitIdsOf(array $item): array
    {
        $members = ($item['type'] ?? '') === 'incident' ? ($item['members'] ?? []) : [$item];

        return array_values(array_unique(array_filter(array_map(
            fn ($m) => ($m['type'] ?? '') === 'circuit' ? null : ($m['circuit_id'] ?? null),
            $members,
        ))));
    }

    /**
     * A circuit outage with the appliance symptoms it caused, as one item.
     *
     * The headline reads as the circuit (that is what the ISP ticket is raised
     * against). Every member keeps its own detail, ticket and actions in the
     * drill-down. The headline itself carries no ack/clear: clearing "the incident"
     * would only clear one of its members.
     *
     * @param  array<string, mixed>  $circuit  the type=circuit row
     * @param  array<string, mixed>  $item  the device incident or lone alarm
     * @return array<string, mixed>
     */
    private function makeCircuitOutage(array $circuit, array $item): array
    {
        $symptoms = ($item['type'] ?? '') === 'incident' ? $item['members'] : [$item];
        $members = array_merge([$circuit], $symptoms);

        $starts = array_values(array_filter(array_column($members, 'started_at')));
        sort($starts);

        $labels = ['circuit' => 'circuit', 'interface' => 'interface', 'next_hop' => 'next-hop', 'tunnel' => 'tunnel', 'alarm' => 'Orchestrator'];
        $parts = [];
        foreach (array_count_values(array_column($members, 'type')) as $t => $n) {
            $parts[] = "{$n} ".($labels[$t] ?? $t).($n > 1 && $t !== 'alarm' ? 's' : '');
        }

        return array_merge($circuit, [
            'key' => "incident-circuit-{$circuit['circuit_id']}",
            'type' => 'incident',
            'is_circuit_outage' => true,
            'in_maintenance' => ! collect($members)->contains(fn ($m) => ! ($m['in_maintenance'] ?? false)),
            'detail' => count($members).' correlated signals: '.implode(' · ', $parts),
            'severity' => 'critical',
            'started_at' => $starts[0] ?? $circuit['started_at'],
            'device_id' => $item['device_id'] ?? null,
            'isp_name' => $item['isp_name'] ?? null,
            // The circuit row's ticket_number is the ISP's number (isp_ticket shows it),
            // and its ack covers only the circuit member. Neither describes the incident.
            'ticket_number' => null,
            'acknowledged_at' => null,
            'acknowledged_by' => null,
            'actions' => null,
            'member_count' => count($members),
            'members' => collect($members)->sortByDesc('started_at')->values()->all(),
        ]);
    }

    /**
     * Give each circuit outage on the list its master ticket (see
     * IncidentTicketService) and mark its members with it.
     *
     * @param  array<int, array<string, mixed>>  $items  correlated list
     * @return array<int, array<string, mixed>>
     */
    private function withMasterTickets(array $items): array
    {
        $incidents = new IncidentTicketService;
        $incidents->sweep();

        foreach ($items as $i => $item) {
            if (empty($item['is_site_outage'])) {
                $items[$i] = $this->withMasterTicket($item, $incidents);

                continue;
            }

            // A site outage wraps the circuit outage (PROD #207 2026-12-03: both WANs and
            // the switch down). Its row is the one the NOC sees, so it carries the master
            // of the earliest circuit outage inside it; each nested outage keeps its own.
            $members = array_map(fn ($m) => $this->withMasterTicket($m, $incidents), $item['members'] ?? []);
            $owner = collect($members)->filter(fn ($m) => ! empty($m['master_ticket']))->sortBy('started_at')->first();
            $items[$i]['members'] = array_map(fn ($m) => empty($m['master_ticket']) ? $m
                : array_merge($m, ['ticket_number' => $m['master_ticket'], 'master_ticket_number' => $m['master_ticket']]), $members);
            if ($owner) {
                $items[$i]['master_ticket'] = $owner['master_ticket'];
                $items[$i]['child_tickets'] = $owner['child_tickets'];
            }
        }

        return $items;
    }

    /** One circuit outage (incident row) stamped with its master ticket and children. */
    private function withMasterTicket(array $item, IncidentTicketService $incidents): array
    {
        if (($item['type'] ?? '') !== 'incident' || ! empty($item['is_site_outage'])) {
            return $item;
        }
        $cid = ($item['is_circuit_outage'] ?? false) ? $item['circuit_id'] : ($this->circuitIdsOf($item)[0] ?? null);
        if (! $cid || (! ($item['is_circuit_outage'] ?? false) && count($this->circuitIdsOf($item)) !== 1)) {
            return $item;
        }
        $alarms = array_values(array_filter($item['members'], fn ($m) => ! empty($m['alarm_ref']) && ! empty($m['ticket_number'])));
        $master = $incidents->forCircuit((int) $cid, array_map(fn ($m) => [
            'id' => $m['alarm_ref'], 'ticket_number' => $m['ticket_number'], 'first_seen_at' => $m['started_at'],
        ], $alarms));
        if (! $master) {
            return $item;
        }
        $item['master_ticket'] = $master['master'];
        $item['child_tickets'] = $master['children'];
        $item['members'] = array_map(fn ($m) => ! empty($m['alarm_ref'])
            ? array_merge($m, ['master_ticket_number' => $master['master']]) : $m, $item['members']);

        return $item;
    }

    /**
     * One critical incident for a site where multiple devices are unreachable at
     * once. The SD-WAN appliance (if among them) is the likely root — a site loses
     * reachability from its WAN edge, taking the switch behind it with it.
     *
     * @param  array<int, array<string, mixed>>  $members
     * @return array<string, mixed>
     */
    private function makeSiteOutage(array $members): array
    {
        $siteId = $members[0]['site_id'] ?? null;
        $names = array_filter(array_column($members, 'device_name'));

        $starts = array_values(array_filter(array_column($members, 'started_at')));
        sort($starts);

        return [
            'key' => "site-outage-{$siteId}",
            'type' => 'incident',
            'is_site_outage' => true,
            // Only when EVERY device in the outage is covered. One uncovered box at a
            // site being worked on is still a real outage and must keep the red.
            'in_maintenance' => ! collect($members)->contains(fn ($m) => ! ($m['in_maintenance'] ?? false)),
            'title' => count($members).' devices DOWN',
            'subtitle' => 'Site outage — devices unreachable (check WAN edge / power)',
            'detail' => count($members).' devices unreachable: '.implode(', ', $names),
            'severity' => 'critical',
            'started_at' => $starts[0] ?? null,
            'device_id' => null,
            'circuit_id' => null,
            'site_id' => $siteId,
            'member_count' => count($members),
            'members' => collect($members)->sortByDesc('started_at')->values()->all(),
        ];
    }

    /**
     * Stamp an alert (and any correlated members) with its site's name.
     *
     * @param  array<string, mixed>  $alert
     * @param  Collection<int, string>  $siteNames
     * @return array<string, mixed>
     */
    private function withSiteName(array $alert, $siteNames): array
    {
        $alert['site_name'] = $alert['site_id'] !== null ? ($siteNames[$alert['site_id']] ?? null) : null;

        if (! empty($alert['members'])) {
            $alert['members'] = array_map(fn (array $m) => $this->withSiteName($m, $siteNames), $alert['members']);
        }

        return $alert;
    }

    /**
     * The worst-performing devices/circuits, so the "what's broken" list leads with
     * anything down and fills out with healthy entries only if room remains.
     *
     * @return array<int, array<string, mixed>>
     */
    private function availability(): array
    {
        $rows = [];

        foreach (Circuit::orderByRaw("status = 'down' desc")->orderBy('isp_name')->limit(6)->get() as $circuit) {
            $rows[] = [
                'key' => "circuit-{$circuit->id}",
                'type' => 'circuit',
                'name' => "{$circuit->isp_name} — {$circuit->circuit_id}",
                'device_name' => null,
                'status' => $circuit->status,
                'route' => '/circuits',
            ];
        }

        // Exclude logical sub-units (ge-0/0/28.0) — they mirror their physical
        // parent and would just double the list.
        foreach (DeviceInterface::with('device')->where('admin_status', 'up')->where('alarm_suppressed', false)->where('if_name', 'not like', '%.%')->orderByRaw("status = 'down' desc")->orderBy('if_name')->limit(6)->get() as $interface) {
            $rows[] = [
                'key' => "interface-{$interface->id}",
                'type' => 'interface',
                'name' => $interface->if_name,
                'device_name' => optional($interface->device)->name,
                'status' => $interface->status,
                'route' => $interface->device_id ? "/devices/{$interface->device_id}" : '/devices',
            ];
        }

        foreach (Tunnel::with('device')->orderByRaw("status = 'down' desc")->orderBy('tunnel_name')->limit(4)->get() as $tunnel) {
            $rows[] = [
                'key' => "tunnel-{$tunnel->id}",
                'type' => 'tunnel',
                'name' => $tunnel->tunnel_name,
                'device_name' => optional($tunnel->device)->name,
                'status' => $tunnel->status,
                'route' => $tunnel->device_id ? "/devices/{$tunnel->device_id}" : '/devices',
            ];
        }

        // Down first, then alphabetical within each, capped so the widget stays scannable.
        usort($rows, function ($a, $b) {
            $aDown = $a['status'] === 'down' ? 0 : 1;
            $bDown = $b['status'] === 'down' ? 0 : 1;

            return $aDown <=> $bDown ?: strcmp($a['name'], $b['name']);
        });

        return array_slice($rows, 0, 8);
    }

    /**
     * 24 hourly points per KPI — what each headline number was on the hour, all day.
     *
     * A KPI without a trend cannot answer the only question worth asking at handover:
     * is this getting better or worse. "4 impacted" reads identically whether it was 1
     * an hour ago or 11.
     *
     * Every series is reconstructed from the alert/alarm INTERVALS rather than from a
     * counters table, because no such table exists and adding one would mean a new
     * writer on every poll loop. An alert row already states exactly when a thing was
     * broken and when it stopped being broken, so "how many were open at 14:00" is
     * answerable after the fact, for free, and it stays correct even for alerts that
     * opened and closed between two polls.
     *
     * Bucketed in PHP: the interval count is small (tens to low hundreds over a day)
     * and hour-truncation SQL differs between SQLite (dev/tests) and MySQL (prod).
     *
     * @return array<string, list<int>>
     */
    /**
     * Everything that cleared today, on the operator's calendar, newest first.
     *
     * Five alert tables, one list. Each row says WHERE, WHAT, how long it was
     * open, and — when a person closed it — who. A silent self-recovery and a
     * cleared-by-name row are different facts, so the difference is kept.
     *
     * @return array{count:int, rows:list<array<string,mixed>>}
     */
    private function resolvedToday(): array
    {
        $since = OpsTime::startOfLocalDay();
        $rows = [];

        foreach (DeviceAlarm::whereNotNull('cleared_at')->where('cleared_at', '>=', $since)
            ->with(['device.site:id,name', 'clearedBy:id,name'])->get() as $a) {
            $rows[] = $this->resolvedRow($a->device?->site?->name, (string) $a->description, 'alarm',
                $a->first_seen_at, $a->cleared_at, $a->clearedBy?->name);
        }
        foreach (CircuitAlert::whereNotNull('ended_at')->where('ended_at', '>=', $since)
            ->with(['circuit.site:id,name', 'clearedBy:id,name'])->get() as $a) {
            $rows[] = $this->resolvedRow($a->circuit?->site?->name,
                'Circuit outage · '.($a->circuit?->isp_name ?? 'ISP'), 'circuit',
                $a->started_at, $a->ended_at, $a->clearedBy?->name);
        }
        foreach (InterfaceAlert::whereNotNull('ended_at')->where('ended_at', '>=', $since)
            ->with(['deviceInterface.device.site:id,name', 'clearedBy:id,name'])->get() as $a) {
            $if = $a->deviceInterface;
            $rows[] = $this->resolvedRow($if?->device?->site?->name,
                'Port '.($if?->if_name ?? '?').' on '.($if?->device?->name ?? '?'), 'interface',
                $a->started_at, $a->ended_at, $a->clearedBy?->name);
        }
        foreach (TunnelAlert::whereNotNull('ended_at')->where('ended_at', '>=', $since)
            ->with(['tunnel.device.site:id,name', 'clearedBy:id,name'])->get() as $a) {
            $rows[] = $this->resolvedRow($a->tunnel?->device?->site?->name,
                'Tunnel '.($a->tunnel?->tunnel_name ?? '?'), 'tunnel',
                $a->started_at, $a->ended_at, $a->clearedBy?->name);
        }
        foreach (NextHopAlert::whereNotNull('ended_at')->where('ended_at', '>=', $since)
            ->with(['device.site:id,name', 'nextHop'])->get() as $a) {
            $rows[] = $this->resolvedRow($a->device?->site?->name,
                'Gateway '.($a->nextHop?->ip_address ?? '?').' unreachable', 'next_hop',
                $a->started_at, $a->ended_at, null);
        }

        usort($rows, fn ($x, $y) => strcmp($y['ended_at'], $x['ended_at']));

        return ['count' => count($rows), 'rows' => array_slice($rows, 0, 8)];
    }

    /** @return array<string,mixed> */
    private function resolvedRow(?string $site, string $title, string $kind, $startedAt, $endedAt, ?string $by): array
    {
        $started = $startedAt ? Carbon::parse($startedAt) : null;
        $ended = Carbon::parse($endedAt);

        return [
            'site_name' => $site,
            'title' => $title,
            'kind' => $kind,
            'ended_at' => $ended->toIso8601String(),
            'duration_min' => $started ? max(0, (int) $started->diffInMinutes($ended)) : null,
            'by' => $by,
        ];
    }

    private function trends(): array
    {
        return Cache::remember('dashboard.trends', 60, function () {
            $since = now()->subHours(23)->startOfHour();

            // The 24 sample instants — the top of each hour, oldest first.
            $marks = [];
            for ($i = 23; $i >= 0; $i--) {
                $marks[] = now()->subHours($i)->startOfHour();
            }

            $siteOfDevice = Device::pluck('site_id', 'id')->all();
            $siteOfCircuit = Circuit::pluck('site_id', 'id')->all();

            /** Intervals as [start, end|null, siteId|null]. */
            $collect = function ($rows, string $startCol, string $endCol, callable $site): array {
                $out = [];
                foreach ($rows as $r) {
                    if ($r->{$startCol} === null) {
                        continue;
                    }
                    $out[] = [$r->{$startCol}, $r->{$endCol}, $site($r)];
                }

                return $out;
            };

            // Only rows that could overlap the window: still open, or closed inside it.
            $open = fn ($q, string $endCol) => $q->where(fn ($w) => $w->whereNull($endCol)->orWhere($endCol, '>=', $since));

            $devices = $collect(
                // Occurrence history: the live alarm row forgets earlier outages on a flap.
                $open(DeviceAlarmOccurrence::where('alarm_id', DeviceAlarm::UNREACHABLE), 'ended_at')->get(['device_id', 'started_at', 'ended_at']),
                'started_at', 'ended_at',
                fn ($r) => $siteOfDevice[$r->device_id] ?? null,
            );
            $circuits = $collect(
                $open(CircuitAlert::query(), 'ended_at')->get(['circuit_id', 'started_at', 'ended_at']),
                'started_at', 'ended_at',
                fn ($r) => $siteOfCircuit[$r->circuit_id] ?? null,
            );
            $tunnels = $collect(
                $open(TunnelAlert::query(), 'ended_at')->get(['tunnel_id', 'started_at', 'ended_at']),
                'started_at', 'ended_at',
                fn ($r) => null,
            );
            $interfaces = $collect(
                $open(InterfaceAlert::query(), 'ended_at')->get(['device_interface_id', 'started_at', 'ended_at']),
                'started_at', 'ended_at',
                fn ($r) => null,
            );

            $openAt = function (array $intervals, $mark): array {
                $count = 0;
                $sites = [];
                foreach ($intervals as [$start, $end, $siteId]) {
                    if ($start->gt($mark) || ($end !== null && $end->lte($mark))) {
                        continue;
                    }
                    $count++;
                    if ($siteId !== null) {
                        $sites[$siteId] = true;
                    }
                }

                return [$count, $sites];
            };

            $series = ['sites_impacted' => [], 'devices_down' => [], 'circuits_down' => [], 'tunnels_down' => [], 'interfaces_down' => []];
            foreach ($marks as $mark) {
                [$dCount, $dSites] = $openAt($devices, $mark);
                [$cCount, $cSites] = $openAt($circuits, $mark);
                [$tCount] = $openAt($tunnels, $mark);
                [$iCount] = $openAt($interfaces, $mark);

                $series['devices_down'][] = $dCount;
                $series['circuits_down'][] = $cCount;
                $series['tunnels_down'][] = $tCount;
                $series['interfaces_down'][] = $iCount;
                $series['sites_impacted'][] = count($dSites + $cSites);
            }

            return $series;
        });
    }

    /**
     * Fleet WAN throughput over 24 hours — totals plus an hourly series.
     *
     * WAN-ONLY, deliberately. This used to sum every polled interface, which counts
     * LAN ports, trunks and uplinks as well, so one packet crossing an access port and
     * then an uplink landed in the total twice. The figure moved with the fleet but did
     * not mean anything in bytes, and it could not answer the question worth asking —
     * how close is a site to its contract. The WAN ports are the fleet's actual edge,
     * resolved exactly the way per-circuit bandwidth resolves them.
     *
     * `series` is hourly in/out bytes, so the chart shows the real shape of the day
     * (the working-hours ramp, the overnight backup window) instead of one number.
     */
    /**
     * 24-hour WAN-only traffic totals.
     *
     * WAN-only deliberately: summing every polled interface counts LAN ports, trunks
     * and uplinks too, so one packet crossing an access port and then an uplink lands
     * in the total twice — a figure that moves with the fleet but means nothing in
     * bytes. The WAN ports are the fleet's actual edge, resolved the same way
     * per-circuit bandwidth resolves them.
     *
     * No panel renders this today; per-circuit bandwidth on the Circuits page is where
     * throughput actually answers a question ("is this site near its contract?").
     * Kept because the payload has always carried it and the wallboard may want it.
     *
     * @return array<string, mixed>
     */
    private function traffic(): array
    {
        // Heavy aggregate over interface_metric_history, and the dashboard is polled
        // continuously by every open tab's notification bell — a 60s-stale 24h figure
        // is fine and keeps the query off the hot path.
        return Cache::remember('dashboard.traffic', 60, function () {
            $wanIds = (new CircuitBandwidth)->wanInterfaceIds();

            $blank = [
                'in_total' => 0, 'out_total' => 0, 'discards_total' => 0,
                'series' => [], 'wan_ports' => 0, 'scope' => 'wan',
            ];
            if ($wanIds === []) {
                // No circuit resolves to a port. Report zero ports rather than falling
                // back to every interface: a silent change of scope would make the
                // number wrong in a way nobody could see.
                return $blank;
            }

            $since = now()->subHours(24)->startOfHour();

            $agg = InterfaceMetricHistory::whereIn('device_interface_id', $wanIds)
                ->where('recorded_at', '>=', $since)
                ->selectRaw('COALESCE(SUM(in_octets_delta), 0) AS in_total')
                ->selectRaw('COALESCE(SUM(out_octets_delta), 0) AS out_total')
                ->selectRaw('COALESCE(SUM(in_discards_delta) + SUM(out_discards_delta), 0) AS discards_total')
                ->first();

            return [
                'in_total' => (int) ($agg->in_total ?? 0),
                'out_total' => (int) ($agg->out_total ?? 0),
                'discards_total' => (int) ($agg->discards_total ?? 0),
                'wan_ports' => count($wanIds),
                'scope' => 'wan',
                'series' => [],
            ];
        });
    }

    /**
     * Is this DeviceAlarm a SD-WAN tunnel-down signal? The EdgeConnect 'Tunnel'
     * rollup (ec:<t>:Tunnel), a per-tunnel alarm (ec:<t>:to_<peer>…), or a
     * 'tunnel_down' named alarm — all belong in the Tunnels bucket, not Alarms.
     */
    /**
     * Is this tunnel alarm a link-quality breach rather than an outage?
     *
     * The appliance raises alarms against a tunnel for two very different reasons.
     * One is the overlay being down, which is service-affecting. The other is a
     * sampled latency, jitter or loss figure crossing its configured threshold,
     * which on a bulk or management tunnel usually reflects orchestrator or cloud
     * conditions upstream and passes traffic throughout.
     *
     * Both arrive as 'ec:<typeId>:to_<peer>', so the alarm id alone cannot tell
     * them apart — the description is what distinguishes them. Presenting the
     * second as "Tunnel down" and forcing it to critical buried the real outages:
     * on the reference fleet every open alarm was a threshold breach, each stored
     * correctly as a warning and each displayed as a critical tunnel outage.
     */
    private function isQualityAlarm(?string $description): bool
    {
        return TunnelAlarm::isQuality($description);
    }

    private function isTunnelAlarm(string $alarmId): bool
    {
        return TunnelAlarm::isTunnel($alarmId);
    }

    /** The peer/hostname a per-tunnel alarm targets: ec:<t>:to_<peer>_<wan>-<wan> → <peer>. */
    private function tunnelAlarmPeer(string $alarmId): string
    {
        if (! preg_match('/^ec:\d+:to_(.+)$/i', $alarmId, $m)) {
            return '';
        }
        $rest = $m[1];                     // "SC0005-SC186_DIA1-Broadband1"
        $cut = strrpos($rest, '_');        // drop the trailing "_<localWan>-<remoteWan>"

        return $cut === false ? $rest : substr($rest, 0, $cut);
    }

    /**
     * Can an alarm actually reach a person right now?
     *
     * "Enabled" is not the same as "usable". A channel with an empty destination
     * throws on every send while still counting as configured, and one set to
     * critical-only leaves every warning silent. Both report ready and neither is —
     * the same false-healthy shape this codebase keeps being bitten by, so the check
     * is what the channel can actually deliver, not what it claims.
     *
     * @return array<string, mixed>
     */
    public static function alertingSnapshot(): array
    {
        $enabled = NotificationChannel::where('enabled', true)->get();

        $usable = $enabled->filter(function (NotificationChannel $c): bool {
            $cfg = $c->config ?? [];

            return match ($c->type) {
                'email' => filter_var($cfg['email'] ?? '', FILTER_VALIDATE_EMAIL) !== false,
                'slack', 'teams' => trim((string) ($cfg['webhook_url'] ?? '')) !== '',
                'webhook' => trim((string) ($cfg['url'] ?? '')) !== '',
                default => false,
            };
        });

        $warning = null;
        if ($enabled->isEmpty()) {
            $warning = 'No notification channel is enabled. Alarms are raised and recorded, but nobody is told — this dashboard is the only way to find out.';
        } elseif ($usable->isEmpty()) {
            $warning = 'Every enabled notification channel is missing its destination, so no alarm can be delivered.';
        } elseif ($usable->every(fn (NotificationChannel $c) => $c->min_severity === 'critical')) {
            $warning = 'Only critical alarms are delivered. Warnings are recorded but nobody is told.';
        }

        return [
            'channels_enabled' => $enabled->count(),
            'channels_usable' => $usable->count(),
            'can_notify' => $usable->isNotEmpty(),
            'warning' => $warning,
        ];
    }
}
