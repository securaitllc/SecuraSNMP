<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Circuit;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceInterface;
use App\Models\Site;
use App\Models\TopologyPosition;
use App\Models\Tunnel;
use App\Support\Maintenance;
use App\Support\Measurement;
use App\Support\TunnelAlarm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Derives a logical network topology per site (and a roll-up for the whole
 * organization) from the live inventory: ISP circuits, the Silver Peak edge,
 * its next-hop gateway, the LAN switches and firewalls. Every node/edge carries
 * a live status, and the same-site dependency chain is used to name the root
 * cause of an outage — the ISP underlay — and mark the rest as symptoms.
 *
 * Column order encodes the dependency (kill) chain, upstream → downstream:
 *   0 ISP cloud · 1 next-hop gateway · 2 Silver Peak edge · 3 switch · 4 firewall
 */
class TopologyController extends Controller
{
    public function site(Site $site): JsonResponse
    {
        return response()->json($this->buildSite($site));
    }

    public function organization(): JsonResponse
    {
        // The org roll-up walks every site, so it is cached. Fresh for 15s; for the next
        // 45s a caller is answered at once from the last build while ONE rebuild runs
        // after the response (flexible holds a lock, so concurrent polls do not each
        // rebuild). Clients poll every 30s, which keeps the cache warm; after 60s with
        // no caller the next request rebuilds inline, so nothing older than a minute is
        // ever served.
        return response()->json(Cache::flexible('topology.organization', [15, 60], function () {
            return ['sites' => $this->buildOrganization()];
        }));
    }

    /** @return Collection<int, array> */
    private function buildOrganization(): Collection
    {
        // Branches with no manual hub assignment are homed from the SD-WAN overlay
        // (tunnel peers) so they group under their real hub instead of "Unassigned".
        $inferredHubs = $this->inferHubsFromTunnels();

        // One eager load for the whole fleet (about 20 queries) instead of buildSite
        // loading the same relations site by site (about 20 queries × every site).
        $sites = Site::with(['hubs:id', ...self::siteRelations()])->orderBy('name')->get();

        return $sites->map(function (Site $site) use ($inferredHubs) {
            $t = $this->buildSite($site, rollupOnly: true);
            $incident = $t['incident'];
            $nonUp = collect($t['nodes'])->filter(fn ($n) => $n['status'] !== 'up');
            $degraded = $nonUp->isNotEmpty();
            // Every device that is not up is inside an active maintenance window. The
            // site is NOT healthy — it is being worked on, which is a third answer, and
            // the org grid says so rather than picking red or green.
            $allPlanned = $degraded && $nonUp->every(fn ($n) => ($n['in_maintenance'] ?? false));

            // A branch homes to N hubs; fall back to the legacy single column.
            $hubIds = $site->hubs->pluck('id')->all();
            if ($hubIds === [] && $site->hub_site_id) {
                $hubIds = [$site->hub_site_id];
            }

            // Last resort: infer the hub from the branch's tunnels to a hub appliance.
            $hubInferred = false;
            if ($hubIds === [] && $site->site_type !== 'hub' && isset($inferredHubs[$site->id])) {
                $hubIds = [$inferredHubs[$site->id]];
                $hubInferred = true;
            }

            return [
                'id' => $site->id,
                'name' => $site->name,
                'address' => $site->address,
                'site_type' => $site->site_type,
                'hub_site_id' => $site->hub_site_id,
                'hub_site_ids' => $hubIds,
                'hub_inferred' => $hubInferred,
                'state' => $allPlanned ? 'maint' : ($incident['active'] ? 'crit' : ($degraded ? 'warn' : 'up')),
                // Down flags along the chain, for the org card's mini-topology.
                'chain' => [
                    'cloud' => collect($t['nodes'])->where('type', 'cloud')->contains(fn ($n) => $n['status'] === 'down'),
                    'gw' => collect($t['nodes'])->where('type', 'gw')->contains(fn ($n) => $n['status'] === 'down'),
                    'edge' => collect($t['nodes'])->where('type', 'edge')->contains(fn ($n) => $n['status'] !== 'up'),
                    'switch' => collect($t['nodes'])->where('type', 'switch')->contains(fn ($n) => $n['status'] !== 'up'),
                ],
                'summary' => $allPlanned
                    ? 'Under maintenance'
                    : ($incident['active']
                        ? $incident['summary']
                        : ($degraded ? 'Degraded' : 'Healthy')),
                'device_count' => collect($t['nodes'])->whereNotIn('type', ['cloud', 'gw'])->count(),
            ];
        })->values();
    }

    /**
     * Infer a branch's hub when it carries no manual hub assignment, from the SD-WAN
     * overlay: a branch EdgeConnect builds bonded tunnels to the hub EdgeConnect, and
     * each tunnel records the hub's label (the `to_<peer>_<class>` name with its
     * -PRI/-SEC suffix dropped). We resolve that label to a hub SITE by its edge-device
     * base name or a distinctive word in the hub's name, and pick the hub a branch has
     * the most tunnels to. Returns [branchSiteId => hubSiteId].
     *
     * @return array<int, int>
     */
    private function inferHubsFromTunnels(): array
    {
        $hubs = Site::where('site_type', 'hub')->with('devices:id,site_id,name,role')->get();
        if ($hubs->isEmpty()) {
            return [];
        }

        // token (UPPER) => hubSiteId, from each hub's edge-device base names plus its
        // distinctive name words (≥4 chars so short tokens like "HQ"/"FL" can't match).
        $hubTokens = [];
        foreach ($hubs as $hub) {
            foreach ($hub->devices as $d) {
                if ($d->role !== 'edgeconnect') {
                    continue;
                }
                $base = strtoupper(preg_replace('/-(PRI|SEC|PRIMARY|SECONDARY)$/i', '',
                    preg_replace('/_SDW$/i', '', (string) $d->name)));
                if ($base !== '') {
                    $hubTokens[$base] ??= $hub->id;
                }
            }
            foreach (preg_split('/[^A-Za-z0-9]+/', (string) $hub->name) as $word) {
                if (strlen($word) >= 4 && ! ctype_digit($word)) {
                    $hubTokens[strtoupper($word)] ??= $hub->id;
                }
            }
        }
        if ($hubTokens === []) {
            return [];
        }

        $rows = DB::table('tunnels')
            ->join('devices', 'tunnels.device_id', '=', 'devices.id')
            ->whereNotNull('tunnels.hub')
            ->where('tunnels.hub', '!=', '')
            ->whereNotNull('devices.site_id')
            ->get(['devices.site_id', 'tunnels.hub']);

        $tally = []; // [branchSiteId => [hubSiteId => tunnelCount]]
        foreach ($rows as $r) {
            $hubSiteId = $this->matchHubToken(strtoupper((string) $r->hub), $hubTokens);
            if ($hubSiteId === null || $hubSiteId === (int) $r->site_id) {
                continue; // no hub match, or a hub's own tunnels
            }
            $tally[(int) $r->site_id][$hubSiteId] = ($tally[(int) $r->site_id][$hubSiteId] ?? 0) + 1;
        }

        $inferred = [];
        foreach ($tally as $siteId => $counts) {
            arsort($counts);
            $inferred[$siteId] = (int) array_key_first($counts);
        }

        return $inferred;
    }

    /** Resolve a tunnel hub-label to a hub site id via exact or prefix token match. */
    private function matchHubToken(string $label, array $hubTokens): ?int
    {
        if (isset($hubTokens[$label])) {
            return $hubTokens[$label];
        }
        foreach ($hubTokens as $token => $hubId) {
            if (str_starts_with($token, $label) || str_starts_with($label, $token)) {
                return $hubId;
            }
        }

        return null;
    }

    /**
     * Everything buildSite reads off a site. One list, so a single-site request and the
     * fleet-wide org roll-up load exactly the same data.
     *
     * @return array<int|string, mixed>
     */
    private static function siteRelations(): array
    {
        return [
            'circuits.ispProvider:id,support_phone',
            'circuits.latestAlert',
            'sharedCircuits.ispProvider:id,support_phone',
            'sharedCircuits.site:id,name',
            'sharedCircuits.latestAlert',
            'devices.tunnels',
            'devices.tunnels.latestAlert',
            'devices.nextHopAlerts' => fn ($q) => $q->whereNull('ended_at'),
            // Open alarms plus a hand-cleared device-down whose device still fails ICMP,
            // so isDown() stays true for it (DeviceAlarm::marksDeviceDown).
            'devices.alarms' => fn ($q) => $q->openOrDeviceDown(),
            'devices.health',
            'devices.interfaces:id,device_id,if_name,status,admin_status,alarm_suppressed',
            'devices.interfaces.alerts' => fn ($q) => $q->whereNull('ended_at'),
            'devices.lldpNeighbors' => fn ($q) => $q->present(),
            'devices.nextHops',
            'devices.members',
        ];
    }

    /**
     * $rollupOnly skips what only the single-site map draws (per-node interface stats,
     * link stats, saved positions) — the org grid reads node status and the incident.
     *
     * @return array{site: array, nodes: array, edges: array, incident: array}
     */
    private function buildSite(Site $site, bool $rollupOnly = false): array
    {
        // loadMissing, not load: the org roll-up eager-loads the whole fleet in one
        // pass (siteRelations) and must not have every relation re-queried per site.
        $site->loadMissing(self::siteRelations());

        $nodes = [];
        $edges = [];

        $edgeDevices = $site->devices->where('role', 'edgeconnect')->values();
        $switches = $site->devices->whereIn('role', ['switch', 'router'])->values();
        $firewalls = $site->devices->where('role', 'firewall')->values();

        // Circuits serving this site = its own + any shared TO it from another site.
        $sharedIds = $site->sharedCircuits->pluck('id')->all();
        // Paused circuits (monitoring off — an old line kept on file until it is removed,
        // #087 / SC181) are not in service, so they are not drawn: a topology shows what
        // carries the site's traffic.
        $circuits = $site->circuits->concat($site->sharedCircuits)->unique('id')
            ->filter(fn ($c) => $c->monitoring_enabled !== false)->values();

        // --- ISP clouds (one per circuit) ---
        foreach ($circuits as $c) {
            $isShared = in_array($c->id, $sharedIds, true);
            // Down, but the NOC already cleared the outage: not an incident any more,
            // and not silently healthy either — the node says so on its face.
            $cCleared = $c->status === 'down' && $this->outageCleared($c);
            $nodes[] = [
                'id' => "isp-{$c->id}",
                'type' => 'cloud',
                'label' => $c->isp_name,
                'sub' => $c->circuit_id.($isShared ? ' · shared' : '').($cCleared ? ' · cleared' : ''),
                'status' => $this->circuitLive($c) ? 'down' : 'up',
                'cleared' => $cCleared ?: null,
                'cleared_note' => $cCleared ? 'Outage cleared by the NOC — the monitor still reads this circuit down.' : null,
                'col' => 0,
                'ip' => $c->monitored_ip,
                'model' => $this->circuitTypeLabel($c->circuit_type),
                'role' => 'ISP · '.$this->circuitTypeLabel($c->circuit_type).($isShared ? ' · shared from '.optional($c->site)->name : ''),
                'circuit_id' => $c->id,
                'support_phone' => optional($c->ispProvider)->support_phone ?? $c->support_phone,
                // Local Exchange Carrier — the company that actually owns the last
                // mile (distinct from the ISP contract), i.e. who to call for a
                // physical line fault.
                'lec_name' => $c->lec_name,
                'lec_circuit_id' => $c->lec_circuit_id,
            ];
        }

        // --- Silver Peak edge(s) + their next-hops ---
        // A next-hop on a WAN interface (wan0/wan1) is the ISP gateway and belongs
        // upstream, in the WAN area (col 1). A next-hop on a LAN interface
        // (lan0/tlan0 — physically cabled to the Juniper per LLDP) is the LAN-side
        // gateway and belongs in the LAN area (col 3), hung off the edge — NOT in
        // the ISP chain, where it would wrongly read as an internet path.
        // HA SD-WAN: group the edges by ha_group and pick each group's EFFECTIVE
        // active — the member actually carrying traffic. Normally the active-role
        // member; but if it has lost all its WAN next-hops (appliance down) while a
        // standby still has an up next-hop, the standby has taken over and becomes
        // effective-active. Only the effective-active shows next-hops; the passive
        // standby contributes none (a passive appliance has no live gateways).
        // A drawn link is an INFERENCE, not a measurement — nothing probes the cable
        // between two devices. It may only be called up while BOTH ends are still
        // answering. #045 hovered the LAN link from an appliance that had been
        // unreachable for hours and read "Reachable", because the status was the
        // literal string 'up' written at construction time.
        $unreachableById = $site->devices->mapWithKeys(fn ($d) => [$d->id => $d->isDown()])->all();
        $linkStatus = function (?int ...$deviceIds) use ($unreachableById): string {
            foreach ($deviceIds as $id) {
                if ($id !== null && ($unreachableById[$id] ?? false)) {
                    // Nothing probes a cable: this link is Measurement::INFERRED, so
                    // with an end that will not answer it is unknown, not up.
                    return Measurement::state('up', false);
                }
            }

            return 'up';
        };

        $edgeStandbyIds = [];   // device_id => true (render as standby, no next-hops)
        $hasUpNextHop = fn (Device $d) => $d->nextHops->contains(fn ($nh) => $nh->status !== 'down');
        $edgeGroups = [];
        foreach ($edgeDevices as $d) {
            if ($d->ha_group) {
                $edgeGroups[$d->ha_group][] = $d;
            }
        }
        $edgeActiveOfGroup = [];  // ha_group => effective-active device id
        foreach ($edgeGroups as $gkey => $members) {
            $members = collect($members);
            $active = $members->firstWhere('ha_role', 'active') ?? $members->first();
            // Failover: keep the active unless it's down and another member is up.
            $effective = $hasUpNextHop($active)
                ? $active
                : ($members->first(fn ($m) => $hasUpNextHop($m)) ?? $active);
            $edgeActiveOfGroup[$gkey] = $effective->id;
            foreach ($members as $m) {
                if ($m->id !== $effective->id) {
                    $edgeStandbyIds[$m->id] = true;
                }
            }
        }

        $nhByEdge = [];    // device_id => WAN next-hops [['id','status','ip'], ...]
        $lanNhByEdge = []; // device_id => LAN next-hops [['id','status'], ...]
        foreach ($edgeDevices as $d) {
            $isStandby = isset($edgeStandbyIds[$d->id]);
            $downTunnels = $this->downTunnelCount($d);
            $sshDownTunnels = $d->tunnels->filter(fn ($t) => $t->status === 'down' && ! $this->outageCleared($t))->count();
            // Which hubs SNMP says have tunnels down — used to correct the SSH per-hub
            // grid below, which lags by a full sweep.
            $snmpDownHubs = TunnelAlarm::downHubs($d->alarms);
            // Only the detail-free rollup is left unexplained. With per-tunnel alarms we
            // know which hub and how many, so the grid is corrected rather than caveated.
            $tunnelsFromSnmpOnly = $downTunnels > 0 && $sshDownTunnels === 0 && $snmpDownHubs === [];
            $totalTunnels = max($d->tunnels->count(), $downTunnels);
            $paths = $this->wanPaths($d);
            // SNMP alarms are the fast, authoritative WAN signal; a lagging SSH
            // next-hop alert on a reachable appliance is ignored (see edgeWanDown).
            $nextHopDown = $this->edgeWanDown($d);
            // WANs whose IP-SLA is down (reachable next-hop but no internet) — their
            // next-hop pill must read down even though the appliance ARPs it up.
            $slaDownWans = $this->ipSlaDownWans($d);
            // The appliance itself is unreachable — every next-hop it reports is stale
            // (frozen at its last poll), so nothing hanging off it can read "up".
            $edgeDown = $d->isDown();

            // A passive standby has no live gateways — render the appliance, but no
            // next-hop pills and no WAN chain hanging off it.
            if ($isStandby) {
                $nhByEdge[$d->id] = [];
                $lanNhByEdge[$d->id] = [];
                $nodes[] = [
                    'id' => "ec-{$d->id}",
                    'type' => 'edge',
                    'label' => $d->name,
                    'sub' => 'Standby · '.($d->model ?? 'EdgeConnect'),
                    'status' => 'up',
                    'col' => 2,
                    'ip' => $d->ip_address,
                    'model' => trim(($d->vendor ? ucfirst($d->vendor).' ' : '').($d->model ?? '')) ?: 'Silver Peak',
                    'role' => 'Silver Peak EdgeConnect · HA standby',
                    'device_id' => $d->id,
                    'serial' => $d->serial_number,
                    'health' => $this->healthOf($d),
                    'ha_role' => 'standby',
                    'tunnels' => null,
                ];

                continue;
            }

            // Next-hops the SP reports (small logical gateway markers — NOT device
            // cards). Fall back to a single WAN placeholder if none yet.
            $nhList = [];
            $lanList = [];
            if ($d->nextHops->isNotEmpty()) {
                foreach ($d->nextHops as $nh) {
                    // The DeviceNextHop.status is set by the slow SSH sweep too, so a
                    // recovered next-hop reads 'down' until the sweep catches up. Only
                    // show a pill down when the authoritative device-level signal
                    // agrees the WAN is down (edgeWanDown) — else it's a stale straggler.
                    // A WAN whose IP-SLA is down reads down even though it ARPs up.
                    $slaDown = in_array(strtolower((string) $nh->interface), $slaDownWans, true);
                    // If the appliance is unreachable its next-hops are stale → down.
                    // A WAN whose IP-SLA is down still has a next hop that answers: the
                    // break is beyond it. The hop reads up and says so; the circuit
                    // above it carries the red.
                    $st = ($edgeDown || ($nh->status === 'down' && $nextHopDown)) ? 'down' : 'up';
                    $beyondDead = $slaDown && $st === 'up';
                    $isLan = (bool) preg_match('/^t?lan/i', (string) $nh->interface);
                    $nodes[] = [
                        'id' => "nh-{$nh->id}", 'type' => 'nexthop',
                        'label' => $nh->ip_address, 'sub' => ($nh->interface ?: 'next-hop').($beyondDead ? ' · answers, nothing passes beyond it' : ''),
                        'status' => $st, 'col' => $isLan ? 3 : 1, 'ip' => $nh->ip_address, 'model' => $nh->reachability ?: '—',
                        'role' => ($isLan ? 'LAN next-hop' : 'ISP next-hop').($nh->interface ? " · {$nh->interface}" : ''),
                        'device_id' => $d->id,
                        // The appliance port this gateway is reached through. Carried so
                        // the hover card can report THAT link rather than the whole box.
                        'interface' => $nh->interface,
                    ];
                    if ($isLan) {
                        $lanList[] = ['id' => "nh-{$nh->id}", 'status' => $st];
                    } else {
                        $nhList[] = ['id' => "nh-{$nh->id}", 'status' => $st, 'ip' => $nh->ip_address, 'interface' => $nh->interface];
                    }
                }
            } else {
                $gwStatus = ($edgeDown || $nextHopDown) ? 'down' : 'up';
                $nodes[] = [
                    'id' => "gw-{$d->id}", 'type' => 'nexthop',
                    'label' => $d->next_hop_ip ?: 'Next-hop', 'sub' => $d->next_hop_ip ? 'next-hop' : 'not set',
                    'status' => $gwStatus, 'col' => 1, 'ip' => $d->next_hop_ip ?: '—', 'model' => '—',
                    'role' => 'ISP next-hop', 'device_id' => $d->id,
                ];
                $nhList[] = ['id' => "gw-{$d->id}", 'status' => $gwStatus, 'ip' => $d->next_hop_ip];
            }
            $nhByEdge[$d->id] = $nhList;
            $lanNhByEdge[$d->id] = $lanList;

            $isHa = (bool) $d->ha_group;
            // $edgeDown (computed above): an unreachable appliance is DOWN and its
            // last-polled tunnel data is stale, so it must NOT read "up · 15 tunnels up"
            // (that made a completely dead site — #165 — look connected on the map).
            $nodes[] = [
                'id' => "ec-{$d->id}",
                'type' => 'edge',
                'label' => $d->name,
                'sub' => ($isHa ? 'Active · ' : '').($d->model ?? 'EdgeConnect'),
                'status' => $edgeDown ? 'down' : (($downTunnels > 0 || $nextHopDown) ? 'warn' : 'up'),
                'col' => 2,
                'ip' => $d->ip_address,
                'model' => trim(($d->vendor ? ucfirst($d->vendor).' ' : '').($d->model ?? '')) ?: 'Silver Peak',
                'role' => 'Silver Peak EdgeConnect'.($isHa ? ' · HA active' : ''),
                'device_id' => $d->id,
                'serial' => $d->serial_number,
                'health' => $this->healthOf($d),
                'ha_role' => $isHa ? 'active' : null,
                'tunnels' => $edgeDown
                    ? 'appliance unreachable'
                    : ($totalTunnels > 0
                        ? ($paths && $paths['down'] > 0 && $sshDownTunnels === 0
                            ? "{$paths['down']} of {$paths['total']} WAN tunnels down"
                            : ($tunnelsFromSnmpOnly
                            ? 'tunnel alarm, count not known'
                            : ($downTunnels > 0 ? "{$downTunnels}/{$totalTunnels} tunnels down" : "{$totalTunnels} tunnels up")))
                        : null),
                // Per-WAN tunnels as the appliance reports them; null when not reported.
                'wan_paths' => $edgeDown ? null : $paths,
                // Overlay tunnels grouped by hub — each hub is up unless any of its
                // tunnels is down, so the operator sees per-hub SD-WAN health.
                'tunnel_hubs' => $this->tunnelHubs($d, $snmpDownHubs),
                // The appliance's SNMP says tunnels are down but the (slow) SSH table
                // still shows them all up — the per-hub breakdown above is STALE. The
                // UI must warn instead of drawing a misleading all-green grid.
                'tunnels_stale' => $tunnelsFromSnmpOnly && ! ($paths && $paths['down'] > 0),
            ];
        }

        // HA link: connect the active appliance to each standby peer so the pair
        // reads as one redundant unit (drawn as a dashed sync link between them).
        foreach ($edgeGroups as $gkey => $members) {
            $activeId = $edgeActiveOfGroup[$gkey] ?? null;
            if (! $activeId) {
                continue;
            }
            foreach ($members as $m) {
                if ($m->id !== $activeId) {
                    $edges[] = ['from' => "ec-{$activeId}", 'to' => "ec-{$m->id}", 'label' => 'HA', 'status' => $linkStatus($activeId, $m->id), 'ha' => true];
                }
            }
        }

        // --- switches + firewalls (HA members collapse into one node) ---
        $switchUnits = $this->haUnits($switches);
        $fwUnits = $this->haUnits($firewalls);
        foreach ($switchUnits as $unit) {
            $nodes[] = $this->lanNode($unit, 'switch', 3);
        }
        foreach ($fwUnits as $unit) {
            $nodes[] = $this->lanNode($unit, 'fw', 4);
        }

        // A device inside an active maintenance window is being worked on. Its node
        // keeps its real status — the box IS down, and painting it up is the
        // false-healthy failure this map has been fixed for twice — but it carries the
        // reason, so the operator reads "planned" instead of chasing a site outage.
        // Stamped in one pass over every device node (edge, switch, firewall, HA
        // member) rather than in each builder, which is how the surfaces drifted apart
        // in the first place.
        $maintenanceDeviceIds = Maintenance::deviceIds();
        foreach ($nodes as $i => $n) {
            if (! isset($n['device_id'])) {
                continue;
            }
            $covered = array_filter(
                $n['ha_member_ids'] ?? [$n['device_id']],
                fn ($mid) => isset($maintenanceDeviceIds[$mid]),
            );
            $nodes[$i]['in_maintenance'] = $covered !== [];
        }

        // --- discovered LLDP adjacencies: real links between this site's devices ---
        // Map EVERY device id (including collapsed HA standby members) to its node,
        // so a link discovered on a standby resolves to the unit's node.
        $deviceNode = [];
        foreach ($nodes as $n) {
            if (! isset($n['device_id']) || ! in_array($n['type'], ['edge', 'switch', 'fw'], true)) {
                continue;
            }
            foreach ($n['ha_member_ids'] ?? [$n['device_id']] as $mid) {
                $deviceNode[$mid] = ['id' => $n['id'], 'col' => $n['col']];
            }
        }
        $lldpPairs = [];   // pair key => index into $edges
        foreach ($site->devices as $d) {
            foreach ($d->lldpNeighbors as $nb) {
                $a = $deviceNode[$d->id] ?? null;
                $b = $nb->remote_device_id ? ($deviceNode[$nb->remote_device_id] ?? null) : null;
                if (! $a || ! $b || $a['id'] === $b['id']) {
                    continue;
                }
                // Spanning tree has blocked this local port (dot1dStpPortState = 2):
                // the link is physically up but a standby path, not forwarding.
                $blocked = ((int) $nb->stp_state) === 2;
                $pair = min($d->id, $nb->remote_device_id).'-'.max($d->id, $nb->remote_device_id);
                if (isset($lldpPairs[$pair])) {
                    // Second row for the same link — STP blocks on one end, so if
                    // THIS end is blocked, flag the already-drawn edge.
                    if ($blocked) {
                        $edges[$lldpPairs[$pair]]['stp_blocked'] = true;
                    }

                    continue;
                }
                // Orient the edge upstream→downstream (lower column first) so it
                // renders left-to-right; label ports local-first for that end.
                [$from, $fromPort, $fromDev, $to, $toPort, $toDev] = $a['col'] <= $b['col']
                    ? [$a['id'], $nb->local_port, $d->id, $b['id'], $nb->remote_port, $nb->remote_device_id]
                    : [$b['id'], $nb->remote_port, $nb->remote_device_id, $a['id'], $nb->local_port, $d->id];
                // Interface token only — never the free-text port description a switch
                // may advertise (e.g. "xe-0/1/3 : UPLINK-TO-CORE"). Sanitize at render
                // so no matter what a poll stored, the label shows just the port.
                $label = trim($this->ifToken($fromPort).' · '.$this->ifToken($toPort), " \u{00b7}") ?: 'LLDP';
                $edges[] = ['from' => $from, 'to' => $to, 'label' => $label, 'status' => $linkStatus($d->id, $nb->remote_device_id), 'lldp' => true, 'stp_blocked' => $blocked,
                    // Each end's port, so the map can name the port beside its device and
                    // read the load of THIS link instead of the device's busiest port.
                    'from_port' => $this->ifToken($fromPort) ?: null, 'to_port' => $this->ifToken($toPort) ?: null,
                    'from_device_id' => $fromDev, 'to_device_id' => $toDev];
                $lldpPairs[$pair] = count($edges) - 1;
            }
        }

        // --- edges (dependency chain) ---
        // The primary edge (WAN chain, circuit pairing, incident root) is the
        // effective-active appliance, never a passive standby.
        $edgeDev = $edgeDevices->first(fn ($d) => ! isset($edgeStandbyIds[$d->id])) ?? $edgeDevices->first();
        $firstSwitchId = isset($switchUnits[0]) ? 'sw-'.$switchUnits[0]->first()->id : null;
        $nhList = $edgeDev ? ($nhByEdge[$edgeDev->id] ?? []) : [];
        $ecId = $edgeDev ? "ec-{$edgeDev->id}" : null;

        // ISP cloud → its WAN next-hop, ONLY on a definite signal: the circuit's WAN
        // interface matching a next-hop's interface (wan0 ↔ wan0), then its monitored
        // IP matching a next-hop IP. Each next-hop is owned by one circuit at most.
        // A DHCP circuit behind ISP NAT (public IP never equals the private
        // gateway) only ever binds by interface — which is exactly why the cable
        // circuit needs its wan_interface set.
        $pairing = [];
        $usedNh = [];
        if ($edgeDev && $nhList) {
            foreach ($circuits as $c) {
                foreach ($nhList as $x) {
                    if ($c->wan_interface && ($x['interface'] ?? null) === $c->wan_interface && ! in_array($x['id'], $usedNh, true)) {
                        $pairing[$c->id] = $x['id'];
                        $usedNh[] = $x['id'];

                        continue 2;
                    }
                }
                foreach ($nhList as $x) {
                    if ($x['ip'] && $x['ip'] === $c->monitored_ip && ! in_array($x['id'], $usedNh, true)) {
                        $pairing[$c->id] = $x['id'];
                        $usedNh[] = $x['id'];

                        continue 2;
                    }
                }
            }
            // Unbound circuits used to take "the next unused next-hop" in turn — a guess
            // that drew SC181's old DSL line onto wan1, a port it is not cabled to. Now only
            // a deduction binds: exactly ONE in-service circuit left and exactly ONE
            // next-hop left. Anything else is drawn to the appliance itself, marked so
            // the operator sets the circuit's WAN port.
            $looseCircuits = $circuits->reject(fn ($c) => isset($pairing[$c->id]))->values();
            $looseNh = array_values(array_filter($nhList, fn ($x) => ! in_array($x['id'], $usedNh, true)));
            if ($looseCircuits->count() === 1 && count($looseNh) === 1) {
                $pairing[$looseCircuits[0]->id] = $looseNh[0]['id'];
                $usedNh[] = $looseNh[0]['id'];
            }
        }
        foreach ($circuits as $c) {
            $cloudId = "isp-{$c->id}";
            $circuitDown = $this->circuitLive($c);
            // Carry the circuit's live packet-loss so a link-hover card can show it.
            $meta = ['label' => 'circuit', 'status' => $circuitDown ? 'down' : 'up',
                'loss_pct' => $c->last_loss_pct !== null ? (float) $c->last_loss_pct : null];
            if ($edgeDev && $nhList && isset($pairing[$c->id])) {
                $edges[] = ['from' => $cloudId, 'to' => $pairing[$c->id]] + $meta;
            } elseif ($edgeDev) {
                $edges[] = ['from' => $cloudId, 'to' => $ecId] + $meta
                    + ($nhList ? ['wan_unknown' => true, 'dashed' => true, 'label' => 'WAN port not set'] : []);
            } elseif ($firstSwitchId) {
                $edges[] = ['from' => $cloudId, 'to' => $firstSwitchId] + $meta;
            }
        }
        // each WAN next-hop → the SP (status = the next-hop's reachability).
        foreach ($nhList as $nh) {
            $edges[] = ['from' => $nh['id'], 'to' => $ecId, 'label' => 'next-hop', 'status' => $nh['status']];
        }
        // LAN-side next-hop(s): the SP's LAN gateway, drawn downstream of the edge
        // (SP → LAN next-hop) in the LAN area, not as an ISP path.
        foreach (($edgeDev ? ($lanNhByEdge[$edgeDev->id] ?? []) : []) as $lanNh) {
            $edges[] = ['from' => $ecId, 'to' => $lanNh['id'], 'label' => 'LAN gateway', 'status' => $lanNh['status']];
        }

        // The switch fabric forms LLDP-connected clusters (a core switch with
        // access switches chaining off it). LLDP already drew every switch↔switch
        // link inside a cluster; what LLDP CAN'T see is the SD-WAN → core uplink,
        // because the Silver Peak doesn't advertise LLDP the Junipers resolve. So
        // we infer exactly ONE uplink per cluster — from the core (highest LLDP
        // degree) to the edge — instead of wiring every switch to the SD-WAN (the
        // old "everything hangs off the SD-WAN" bug) OR suppressing all uplinks and
        // leaving the fabric floating.
        $swUnitById = [];
        $primaryOf = [];   // any switch member id => its unit's primary id
        $adj = [];         // core-fabric adjacency: primary id => set of primary ids
        foreach ($switchUnits as $u) {
            $swUnitById[$u->first()->id] = $u;
            $adj[$u->first()->id] = [];
            foreach ($u as $m) {
                $primaryOf[$m->id] = $u->first()->id;
            }
        }
        // Branch SD-WAN uplink: a switch that sees a ROUTER over LLDP (the Silver
        // Peak advertises router capability) is the one physically cabled to the
        // SD-WAN LAN — that local port (e.g. ge-0/0/47) is the uplink. Detect it so
        // the topology draws the real switch→SD-WAN link with its port, and treats
        // that switch as the cluster core. Works for every branch.
        $switchUplinkPort = [];
        foreach ($switchUnits as $u) {
            foreach ($u as $m) {
                $r = $m->lldpNeighbors->first(fn ($nb) => $nb->neighbor_type === 'router' && $nb->remote_device_id === null);
                if ($r) {
                    $switchUplinkPort[$u->first()->id] = $r->local_port;
                    break;
                }
            }
        }
        foreach ($switchUnits as $u) {
            foreach ($u as $m) {
                foreach ($m->lldpNeighbors as $nb) {
                    if ($nb->remote_device_id && isset($primaryOf[$nb->remote_device_id])) {
                        $a = $u->first()->id;
                        $b = $primaryOf[$nb->remote_device_id];
                        if ($a !== $b) {
                            $adj[$a][$b] = true;
                            $adj[$b][$a] = true;
                        }
                    }
                }
            }
        }
        // Connected components of the switch fabric (isolated switch = its own).
        $seen = [];
        $components = [];
        foreach (array_keys($adj) as $sid) {
            if (isset($seen[$sid])) {
                continue;
            }
            $stack = [$sid];
            $comp = [];
            while ($stack) {
                $x = array_pop($stack);
                if (isset($seen[$x])) {
                    continue;
                }
                $seen[$x] = true;
                $comp[] = $x;
                foreach (array_keys($adj[$x]) as $y) {
                    if (! isset($seen[$y])) {
                        $stack[] = $y;
                    }
                }
            }
            // Core first: the switch that uplinks to the SD-WAN (router LLDP
            // neighbour) wins; else highest LLDP degree, tie-break lowest id.
            usort($comp, function ($p, $q) use ($adj, $switchUplinkPort) {
                $up = (isset($switchUplinkPort[$q]) <=> isset($switchUplinkPort[$p]));

                return $up !== 0 ? $up : ((count($adj[$q]) <=> count($adj[$p])) ?: ($p <=> $q));
            });
            $components[] = $comp;
        }

        // A lone switch whose uplink LLDP hasn't resolved to a managed neighbour is a
        // LEAF, not a fabric core — even if it advertises LLDP to endpoints (phones,
        // APs). Left alone the code below would wire it to BOTH the SD-WAN and the
        // firewall as if it were a core (the "Ross hangs off the SD-WAN" bug). A switch
        // is a real core only if it uplinks to the SD-WAN (router LLDP) or has a resolved
        // LLDP link to an edge appliance. Everything else that lands as a singleton is an
        // orphan we attach — dashed, uplink-uncertain — to the real fabric core instead.
        // A switch's uplink is "resolved" if it sees the SD-WAN router (switchUplinkPort)
        // or has an LLDP link to a managed edge appliance OR firewall — a switch cabled
        // only to the FortiGate has a real uplink, not a missing one.
        $uplinkTargetIds = array_merge($edgeDevices->pluck('id')->all(), $firewalls->pluck('id')->all());
        $hasResolvedUplink = fn ($sid) => isset($switchUplinkPort[$sid])
            || $swUnitById[$sid]->contains(fn ($m) => $m->lldpNeighbors->contains(fn ($nb) => in_array($nb->remote_device_id, $uplinkTargetIds, true)));

        // The fabric's real core: prefer the cluster that uplinks to the SD-WAN (router
        // LLDP), else any cluster core with a resolved uplink. Null only when NO switch
        // in the site has a resolved uplink at all.
        $primaryCore = null;
        foreach ($components as $comp) {
            if (isset($switchUplinkPort[$comp[0]])) {
                $primaryCore = $comp[0];
                break;
            }
        }
        if ($primaryCore === null) {
            foreach ($components as $comp) {
                if ($hasResolvedUplink($comp[0])) {
                    $primaryCore = $comp[0];
                    break;
                }
            }
        }

        // An orphan is a LEAF: a lone switch with no resolved uplink, attachable to a real
        // core. Only classify orphans when a core EXISTS to anchor them to — if no switch
        // has a resolved uplink (a tiny single-switch site, or a core whose router LLDP
        // hasn't resolved yet), fall back to the inferred edge/firewall uplink rather than
        // leaving the switch floating with no edges at all.
        $isOrphanComp = fn (array $comp) => $primaryCore !== null
            && count($comp) === 1
            && $comp[0] !== $primaryCore
            && ! $hasResolvedUplink($comp[0]);

        // Hierarchy: place each switch in a column by its TIER — hop distance from the
        // cluster core over LLDP. Core = column 3, the floor switches cabled to it = 4,
        // the access switches under those = 5, and so on. This reads cores → floors →
        // access left-to-right; the old "everything that isn't the core lands in one
        // column" piled a 25-switch site into a single overflowing stack.
        $depthOf = [];
        foreach ($components as $comp) {
            $root = $comp[0];
            $depthOf[$root] = 0;
            $queue = [$root];
            while ($queue) {
                $x = array_shift($queue);
                foreach (array_keys($adj[$x] ?? []) as $y) {
                    if (! isset($depthOf[$y])) {
                        $depthOf[$y] = $depthOf[$x] + 1;
                        $queue[] = $y;
                    }
                }
            }
        }
        // Orphans (no LLDP) hang one tier below the primary core they're dashed to.
        foreach ($components as $comp) {
            if ($isOrphanComp($comp) && $comp[0] !== $primaryCore) {
                $depthOf[$comp[0]] = ($depthOf[$primaryCore] ?? 0) + 1;
            }
        }
        // Cap the spread so a deep chain doesn't run off the right edge.
        $maxTier = 3;
        foreach ($nodes as &$nn) {
            $did = $nn['device_id'] ?? null;
            if (($nn['type'] ?? '') === 'switch' && isset($depthOf[$did])) {
                $nn['col'] = 3 + min($depthOf[$did], $maxTier);
            }
        }
        unset($nn);

        // edge → each fabric cluster's core (LAN uplink). Skip a cluster that
        // already has a switch with a REAL resolved LLDP link to the edge.
        if ($edgeDev) {
            $edgeIds = $edgeDevices->pluck('id')->all();
            foreach ($components as $comp) {
                // Orphans have no LLDP — don't claim a false SD-WAN uplink for them.
                if ($isOrphanComp($comp)) {
                    continue;
                }
                $lldpToEdge = false;
                foreach ($comp as $sid) {
                    if ($swUnitById[$sid]->contains(fn ($m) => $m->lldpNeighbors->contains(fn ($nb) => in_array($nb->remote_device_id, $edgeIds, true)))) {
                        $lldpToEdge = true;
                        break;
                    }
                }
                if ($lldpToEdge) {
                    continue;
                }
                $core = $comp[0];
                $pair = min($edgeDev->id, $core).'-'.max($edgeDev->id, $core);
                if (isset($lldpPairs[$pair])) {
                    continue;
                }
                // Real port when the core sees the SD-WAN router over LLDP.
                $uplinkPort = $switchUplinkPort[$core] ?? null;
                $label = $uplinkPort ? ($uplinkPort.' · SD-WAN') : (count($comp) > 1 ? 'LAN · uplink' : 'LAN');
                $edges[] = ['from' => "ec-{$edgeDev->id}", 'to' => "sw-{$core}", 'label' => $label, 'status' => $linkStatus($edgeDev->id, $core)];
            }
            // SD-WAN overlay rides every underlay, so draw one overlay arc per ISP
            // cloud back to the appliance. If the appliance itself is unreachable the
            // overlay is down regardless of the (stale) tunnel count.
            $downTunnels = $this->downTunnelCount($edgeDev);
            $overlayUp = $downTunnels === 0 && ! $edgeDev->isDown();
            foreach ($circuits as $c) {
                $edges[] = ['from' => "ec-{$edgeDev->id}", 'to' => "isp-{$c->id}", 'label' => 'SD-WAN overlay', 'status' => $overlayUp ? 'up' : 'down', 'overlay' => true];
            }
            // Where the underlay is already on the drawing (isp -> next-hop ->
            // appliance), that second ec->isp edge is the SAME relationship drawn a
            // second time: it skips the next-hop tier, sweeps back across the whole
            // canvas, and drops its label on top of the other one — #045 rendered
            // "SD-WAN overlaySD-WAN overlay" as two arcs crossing every other link.
            // Mark the path that is already drawn instead of drawing a rival one.
            $edges = self::foldOverlayIntoUnderlay($edges);
        }
        // fabric core → firewalls (trunk). Only the cluster core trunks to the
        // firewall (not every access switch), and only when LLDP hasn't mapped it.
        foreach ($components as $comp) {
            // Orphans have no LLDP — don't trunk them straight to the firewall.
            if ($isOrphanComp($comp)) {
                continue;
            }
            $core = $comp[0];
            foreach ($fwUnits as $fwUnit) {
                $fwId = $fwUnit->first()->id;
                $pair = min($core, $fwId).'-'.max($core, $fwId);
                if (isset($lldpPairs[$pair])) {
                    continue;
                }
                $edges[] = ['from' => "sw-{$core}", 'to' => "fw-{$fwId}", 'label' => 'trunk', 'status' => $linkStatus($core, $fwId)];
            }
        }

        // Orphan switches (no LLDP): one dashed, explicitly-uncertain uplink to the
        // fabric core — truthful about "we don't know its real uplink" instead of
        // fabricating solid links to the SD-WAN and firewall.
        if ($primaryCore !== null) {
            foreach ($components as $comp) {
                if (! $isOrphanComp($comp) || $comp[0] === $primaryCore) {
                    continue;
                }
                $edges[] = ['from' => "sw-{$comp[0]}", 'to' => "sw-{$primaryCore}", 'label' => 'uplink unknown · no LLDP', 'status' => 'warn', 'dashed' => true, 'inferred' => true];
            }
        }

        $firstNhId = $edgeDev ? ($nhByEdge[$edgeDev->id][0]['id'] ?? null) : null;
        $incident = $this->rootCause($site, $edgeDev, $edges, $firstNhId, $circuits);

        // Mark the root-cause edge for the badge.
        if ($incident['active'] && $incident['root_edge']) {
            foreach ($edges as &$e) {
                if ($e['from'] === $incident['root_edge']['from'] && $e['to'] === $incident['root_edge']['to']) {
                    $e['root'] = true;
                }
            }
            unset($e);
        }

        // Per-node interface roll-up (busiest-link util, error/discard deltas, port
        // counts) so the trace can show a per-hop load bar and a hover card can show
        // health at a glance. One grouped query — no N+1. CASE-max (not GREATEST) so
        // SQLite dev and MySQL prod agree.
        $deviceIds = collect($nodes)->pluck('device_id')->filter()->unique()->values();
        if (! $rollupOnly && $deviceIds->isNotEmpty()) {
            $stats = DeviceInterface::whereIn('device_id', $deviceIds)
                ->selectRaw("device_id,
                    MAX(CASE WHEN status = 'up' THEN (CASE WHEN in_util_pct > out_util_pct THEN in_util_pct ELSE out_util_pct END) ELSE 0 END) as util,
                    SUM(in_errors_delta + out_errors_delta) as errors,
                    SUM(in_discards_delta + out_discards_delta) as discards,
                    SUM(CASE WHEN status = 'down' AND admin_status = 'up' THEN 1 ELSE 0 END) as ports_down,
                    COUNT(*) as ports")
                ->groupBy('device_id')
                ->get()->keyBy('device_id');
            foreach ($nodes as &$n) {
                // A next-hop is ONE link on the appliance, not the appliance. It carries
                // the device's id so the map can trace it, and that used to be enough to
                // stamp it with the whole box's roll-up: every gateway on #887 showed the
                // same discard total and a "busiest link" belonging to some other port.
                // Its own link stats are attached below.
                if (($n['type'] ?? '') === 'nexthop') {
                    continue;
                }
                $s = empty($n['device_id']) ? null : $stats->get($n['device_id']);
                if ($s) {
                    $n['util'] = (int) round((float) $s->util);
                    $n['stats'] = [
                        'util' => (int) round((float) $s->util),
                        'errors' => (int) $s->errors,
                        'discards' => (int) $s->discards,
                        'ports_down' => (int) $s->ports_down,
                        'ports' => (int) $s->ports,
                    ];
                }
            }
            unset($n);
        }

        if (! $rollupOnly) {
            $this->attachLinkStats($nodes);
            $this->attachEdgeStats($edges);
        }

        return [
            'site' => ['id' => $site->id, 'name' => $site->name, 'address' => $site->address],
            'nodes' => $nodes,
            'edges' => $edges,
            'incident' => collect($incident)->except('root_edge')->all(),
            // Operator-saved node positions (global per site); the SPA overrides the
            // auto-layout with these so a hand-corrected map is what everyone sees.
            // Only positions saved under the CURRENT layout: coordinates from the old
            // left-to-right canvas would drag every node into the wrong place.
            'positions' => $rollupOnly ? [] : TopologyPosition::where('site_id', $site->id)
                ->where('layout', TopologyPosition::LAYOUT)
                ->get()->mapWithKeys(fn ($p) => [$p->node_id => ['x' => $p->x, 'y' => $p->y]]),
        ];
    }

    /** Save operator-arranged node positions for a site (global — everyone sees them). */
    public function savePositions(Request $request, Site $site): JsonResponse
    {
        $data = $request->validate([
            'positions' => ['required', 'array', 'max:400'],
            'positions.*.x' => ['required', 'numeric'],
            'positions.*.y' => ['required', 'numeric'],
        ]);

        foreach ($data['positions'] as $nodeId => $pos) {
            // Node ids are internal tokens ("sw-7", "ec-8", "isp-6", "nh-3", "gw-8").
            if (! preg_match('/^[a-z]{2,4}-\d+$/', (string) $nodeId)) {
                continue;
            }
            TopologyPosition::updateOrCreate(
                ['site_id' => $site->id, 'node_id' => (string) $nodeId],
                ['layout' => TopologyPosition::LAYOUT, 'x' => (float) $pos['x'], 'y' => (float) $pos['y']],
            );
        }

        return response()->json(['saved' => true]);
    }

    /** Clear a site's saved positions and fall back to the auto-computed layout. */
    public function resetPositions(Site $site): JsonResponse
    {
        TopologyPosition::where('site_id', $site->id)->delete();

        return response()->json(['reset' => true]);
    }

    /**
     * Live health for the selected-node panel: CPU / RAM / temperature / uptime.
     *
     * @return array<string, mixed>|null
     */
    private function healthOf(Device $d): ?array
    {
        $h = $d->health;
        if (! $h) {
            return null;
        }

        // Health is polled over SNMP. A device that stopped answering keeps the last
        // numbers it gave, and a 9% CPU bar beside "unreachable" reads as a healthy
        // appliance. See Measurement.
        return Measurement::stamp([
            'cpu_pct' => $h->cpu_pct,
            'mem_pct' => $h->mem_pct,
            'temperature_c' => $h->temperature_c,
            'uptime_seconds' => $h->uptime_seconds,
        ], ! $d->isDown(), Measurement::SNMP, $h->updated_at, 'last reading — the device is not answering');
    }

    /**
     * Collapse a device collection into logical units: devices sharing an
     * ha_group become one unit (an HA pair/cluster); everything else is a unit of
     * one. The "active" member (or the first) is the unit's primary.
     *
     * @return array<int, Collection<int, Device>>
     */
    private function haUnits($devices): array
    {
        $units = [];
        $singles = [];
        $groups = [];
        foreach ($devices as $d) {
            if ($d->ha_group) {
                $groups[$d->ha_group][] = $d;
            } else {
                $singles[] = collect([$d]);
            }
        }
        foreach ($groups as $members) {
            // Active member first, so it's the primary for the WAN chain / labels.
            $units[] = collect($members)->sortByDesc(fn ($m) => $m->ha_role === 'active')->values();
        }

        return array_merge($units, $singles);
    }

    /**
     * Has this circuit's / tunnel's outage already been dispositioned by the NOC?
     *
     * The monitor's `status` column and the alert row answer two different questions.
     * The column is the last measurement; the alert row is the incident's lifecycle.
     * Clearing an outage from the UI closes the row and never touches the column, and
     * both openers are EDGE-triggered — CircuitMonitor opens on `$wasUp && ! $isUp`,
     * SshVerifier on `$wasUp && down`. So a circuit or tunnel cleared while it was
     * still down keeps a `down` column with no alert behind it and no way to ever open
     * a new one, because the up→down edge never comes round again.
     *
     * Topology read that column alone, so those sites stayed red and "Impacted" on the
     * map while the Alarms page showed nothing open — two views permanently
     * disagreeing, with no row left for the NOC to act on.
     *
     * The column still decides what is DOWN. The alert row decides whether that down is
     * a LIVE incident:
     *   - an OPEN alert   → live incident. The normal case.
     *   - a CLOSED alert  → the NOC dispositioned it. It stops driving the incident and
     *     the site's impacted state — but it is not redrawn as healthy either: the node
     *     carries `cleared`, so the map says "cleared · monitor still reads down"
     *     instead of quietly going green.
     *   - NO alert row    → unknown lifecycle (seeded, imported, or an alert the poller
     *     never opened). Absence of a signal is never a good signal: keep trusting the
     *     column and treat it as live.
     *
     * Next-hops are deliberately NOT covered. NextHopPoller is level-triggered
     * (`status === 'down' && ! $open` opens one), so a cleared next-hop alert reopens on
     * the next sweep by itself — there is no stuck state to fix, and suppressing one
     * would only hide a real fault for the length of a poll.
     *
     * @param  Circuit|Tunnel  $obj  with `latestAlert` eager-loaded
     */
    private function outageCleared($obj): bool
    {
        $latest = $obj->latestAlert;

        return $latest !== null && $latest->ended_at !== null;
    }

    /** A circuit that is down AND still an open incident (see outageCleared). */
    private function circuitLive(Circuit $c): bool
    {
        return $c->status === 'down' && ! $this->outageCleared($c);
    }

    /** True when this member has no open (unsuppressed) interface-down alert and no active alarm. */
    private function memberHealthy(Device $d): bool
    {
        $ifDown = $d->interfaces->filter(fn ($i) => ! $i->alarm_suppressed && $i->alerts->isNotEmpty())->count();

        return $ifDown === 0 && $d->alarms->count() === 0 && $d->status === 'active';
    }

    /**
     * @param  Collection<int, Device>  $unit
     */
    /** Human circuit-transport label. */
    private function circuitTypeLabel(?string $type): string
    {
        return ['fiber' => 'Fiber', 'cable' => 'Cable Modem', 'lte' => 'LTE'][$type] ?? ucfirst($type ?? 'circuit');
    }

    private function lanNode($unit, string $type, int $col): array
    {
        $d = $unit->first();               // primary
        $ha = $unit->count() > 1;
        $healthy = $unit->filter(fn ($m) => $this->memberHealthy($m))->count();

        // Virtual Chassis members (Juniper VC — several physical switches, one IP).
        // A member that fell out of the VC reads 'missing' → the chassis is degraded
        // even though it still answers on its management IP.
        $vcMembers = $unit->flatMap(fn ($m) => $m->members)->values();
        $vcOffline = $vcMembers->where('status', 'missing')->count();

        // Every member is unreachable (device-unreachable) → the unit is DOWN, HA or
        // not. This is the real-outage case; the old logic dropped a single unreachable
        // switch to 'warn' (not 'down'), so a fully-dead site (#165) still drew an amber
        // switch that read as "connected‑ish" instead of a red down node.
        $allUnreachable = $unit->every(fn ($m) => $m->isDown());

        // Redundancy-aware status: all unreachable = down; all healthy = up; anything in
        // between (an HA pair with one member down, or a reachable-but-alarming unit) is
        // degraded = warn. A VC with a dead member is degraded even if the unit answers.
        $status = $allUnreachable
            ? 'down'
            : ($healthy === $unit->count()
                ? ($vcOffline > 0 ? 'warn' : 'up')
                : 'warn');

        // Node-id prefix: switches use "sw-" to match the LAN/trunk edge refs
        // ("switch-" here would silently orphan those edges). Firewalls use "fw-".
        $prefix = $type === 'switch' ? 'sw' : $type;
        $label = $ha ? $unit->pluck('name')->implode(' / ') : $d->name;

        return [
            'id' => "{$prefix}-{$d->id}",
            'type' => $type,
            'label' => $label,
            'sub' => ($d->model ?? ($type === 'fw' ? 'Firewall' : 'Switch'))
                .($vcMembers->count() > 1 ? ' · VC ×'.$vcMembers->count().($vcOffline > 0 ? " ({$vcOffline} down)" : '') : ''),
            'status' => $status,
            'col' => $col,
            'ip' => $d->ip_address,
            'model' => trim(($d->vendor ? ucfirst($d->vendor).' ' : '').($d->model ?? '')) ?: '—',
            'role' => ($ha ? 'HA ' : '').($type === 'fw' ? 'Firewall' : 'Switch'),
            'device_id' => $d->id,
            'serial' => $d->serial_number,
            'health' => $this->healthOf($d),
            'ha' => $ha,
            'ha_members' => $ha ? $unit->map(fn ($m) => ['name' => $m->name, 'role' => $m->ha_role, 'status' => $this->memberHealthy($m) ? 'up' : 'down'])->all() : null,
            'ha_member_ids' => $unit->pluck('id')->all(),
            // Virtual Chassis: member count + any offline member, so the map can badge
            // "VC ×3" and flag a degraded chassis.
            'vc_count' => $vcMembers->count() ?: null,
            'vc_offline' => $vcOffline ?: null,
            'vc_members' => $vcMembers->isNotEmpty()
                ? $vcMembers->map(fn ($m) => [
                    'member_id' => $m->member_id,
                    'role' => $m->role,
                    'model' => $m->model,
                    'serial' => $m->serial_number,
                    'status' => $m->status,
                ])->all()
                : null,
            // Unmanaged LLDP neighbors (Mist APs, PoE phones, endpoints) with the
            // switch port they're on — what's plugged into this switch. A 'router'
            // neighbour is the SD-WAN uplink (drawn as its own link), not an endpoint.
            'lldp_endpoints' => $unit->flatMap(fn ($m) => $m->lldpNeighbors)
                ->filter(fn ($nb) => $nb->remote_device_id === null && $nb->neighbor_type !== 'router')
                ->map(fn ($nb) => [
                    'port' => $this->ifToken($nb->local_port),
                    'name' => $nb->remote_sysname,
                    'type' => $nb->neighbor_type ?: 'other',
                    'remote_port' => $this->ifToken($nb->remote_port),
                    'ip' => $nb->remote_mgmt_addr,
                    // Endpoint identity parsed out of what the neighbour advertises —
                    // the extension is what a user quotes when they report a fault.
                    'extension' => $nb->extension,
                    'model' => $nb->endpoint_model,
                    'mac' => $nb->remote_mac,
                ])->values()->all(),
            // The unsuppressed interface-down alarms on this switch — which ports
            // are down and since when — so the operator can see and act on them.
            'alarmed_interfaces' => $unit->flatMap(fn ($m) => $m->interfaces)
                ->filter(fn ($i) => ! $i->alarm_suppressed && $i->alerts->isNotEmpty())
                ->map(fn ($i) => [
                    'id' => $i->id,
                    'name' => $i->if_name,
                    'alert_id' => optional($i->alerts->first())->id,
                    'ticket' => optional($i->alerts->first())->ticket_number,
                    'acknowledged' => optional($i->alerts->first())->acknowledged_at !== null,
                    'since' => optional($i->alerts->first())->started_at,
                ])->values()->all(),
        ];
    }

    /**
     * The interface token out of an LLDP port string — drops any trailing free-text
     * description a neighbour advertises (lldpRemPortDesc), e.g.
     * "xe-0/1/3 : UPLINK-TO-CORE" -> "xe-0/1/3". A pure-numeric or unrecognised
     * value is returned untouched (a raw port number, not a description).
     */
    /**
     * How many of an edge's SD-WAN tunnels are down. The per-tunnel SSH table is
     * authoritative and carries the per-hub breakdown, so use it whenever the
     * appliance has SSH tunnel data; only fall back to the SNMP 'tunnel_down'
     * rollup alarm (which has no per-tunnel/hub detail) for appliances whose
     * tunnels aren't SSH-polled. This keeps the summary count consistent with the
     * "tunnels by hub" panel — a stale rollup alarm no longer shows "1 down" while
     * every hub reads 0.
     */
    /**
     * Per-hub tunnel health for the node panel.
     *
     * The SSH sweep supplies the inventory (how many tunnels reach each hub); the SNMP
     * alarms supply the truth about which are down right now. Where they disagree the
     * SNMP count wins, so a hub does not read "5 up" while a critical alarm names one
     * of its tunnels as down.
     *
     * @param  array<string, int>  $snmpDownHubs  hub => tunnels SNMP reports down
     * @return list<array{hub: string, total: int, down: int}>
     */
    private function tunnelHubs(Device $d, array $snmpDownHubs): array
    {
        // The per-hub table is SSH-polled. An appliance that is not answering cannot
        // refresh it, so its rows are last-known values of unknown age — #045 showed
        // "AZURE 5 up · FL0001-HQ 10 up" on a box that had been unreachable for hours,
        // directly under the words "appliance unreachable".
        $measured = ! $d->isDown();

        $hubs = $d->tunnels->whereNotNull('hub')->groupBy('hub')->map(fn ($ts, $hub) => Measurement::stamp([
            'hub' => (string) $hub,
            'total' => $ts->count(),
            'down' => $ts->filter(fn ($t) => $t->status === 'down' && ! $this->outageCleared($t))->count(),
        ], $measured, Measurement::SSH, $ts->max('updated_at'), 'last SSH sweep — the appliance is not answering'))->keyBy('hub')->all();

        foreach ($snmpDownHubs as $hub => $down) {
            $known = $hubs[$hub] ?? ['hub' => (string) $hub, 'total' => $down, 'down' => 0];
            // An SNMP alarm IS a live measurement, so a hub named by one is known
            // even while the SSH table is frozen.
            $hubs[$hub] = Measurement::stamp([
                'hub' => $known['hub'],
                // A hub the SSH table has never seen still has at least the tunnels the
                // alarms name.
                'total' => max($known['total'], $down),
                'down' => max($known['down'], $down),
            ], true, Measurement::SNMP, now());
        }

        return array_values($hubs);
    }

    /**
     * Fold each "SD-WAN overlay" edge onto the underlay path already being drawn.
     *
     * The overlay genuinely rides every circuit, and when there is no next-hop node
     * the direct appliance-to-ISP arc is the only way to show it — those are kept.
     * But when isp -> nh -> ec is on the map, the arc adds no information and costs
     * a canvas-crossing curve plus a duplicate label, so the nh -> ec edge carries
     * the overlay flag and the arc is dropped.
     *
     * @param  list<array<string, mixed>>  $edges
     * @return list<array<string, mixed>>
     */
    private static function foldOverlayIntoUnderlay(array $edges): array
    {
        $ispToNh = [];
        $nhToEc = [];
        foreach ($edges as $i => $e) {
            if (str_starts_with((string) $e['from'], 'isp-') && str_starts_with((string) $e['to'], 'nh-')) {
                $ispToNh[$e['from']][] = $e['to'];
            }
            if (str_starts_with((string) $e['from'], 'nh-') && str_starts_with((string) $e['to'], 'ec-')) {
                $nhToEc[$e['from']] = $i;
            }
        }

        $drop = [];
        foreach ($edges as $i => $e) {
            if (! ($e['overlay'] ?? false) || ! str_starts_with((string) $e['to'], 'isp-')) {
                continue;
            }
            foreach ($ispToNh[$e['to']] ?? [] as $nh) {
                if (isset($nhToEc[$nh])) {
                    // NOT 'overlay' — that flag picks the drawing, an arc that bulges
                    // out past the tier. Setting it here turned every next-hop link
                    // into a sweeping curve with its label flung ~100px clear of the
                    // wire. This edge merely CARRIES the overlay; it is still the
                    // straight underlay run and must be drawn as one.
                    $edges[$nhToEc[$nh]]['carries_overlay'] = true;
                    $drop[$i] = true;
                }
            }
        }

        return array_values(array_diff_key($edges, $drop));
    }

    /**
     * The appliance's per-WAN tunnels, counted per circuit. The bonded overlay
     * tunnels stay up while one WAN still carries them, so these are what say which
     * circuit lost its tunnels. Null when the appliance has not reported them
     * within the last half hour: then nothing is claimed.
     *
     * @return array{total:int, down:int, as_of:string, by_wan:list<array{wan:string, total:int, down:int}>}|null
     */
    private function wanPaths(?Device $d): ?array
    {
        if (! $d) {
            return null;
        }
        $paths = \App\Models\TunnelPath::where('device_id', $d->id)->where('last_checked_at', '>=', now()->subMinutes(30))->get();
        if ($paths->isEmpty()) {
            return null;
        }
        $circuits = Circuit::where('site_id', $d->site_id)->whereNotNull('gateway_ip')->get(['id', 'gateway_ip', 'wan_interface', 'isp_name']);
        $byWan = [];
        foreach ($paths as $p) {
            $c = $p->local_ip ? $circuits->first(fn ($c) => \App\Services\CircuitTransportLoss::sameHandoff((string) $p->local_ip, (string) $c->gateway_ip)) : null;
            $wan = $c ? trim(strtoupper((string) $c->wan_interface).' '.($c->isp_name ?? '')) : 'circuit not matched';
            $byWan[$wan] ??= ['wan' => $wan, 'total' => 0, 'down' => 0];
            $byWan[$wan]['total']++;
            $byWan[$wan]['down'] += $p->status === 'down' ? 1 : 0;
        }
        ksort($byWan);

        return ['total' => $paths->count(), 'down' => $paths->where('status', 'down')->count(), 'as_of' => $paths->max('last_checked_at')->toIso8601String(), 'by_wan' => array_values($byWan)];
    }

    /** "3 of 6 WAN tunnels down (WAN0 Spectrum 3 of 3)" */
    private static function pathsText(array $p): string
    {
        $where = collect($p['by_wan'])->where('down', '>', 0)->map(fn ($w) => "{$w['wan']} {$w['down']} of {$w['total']}")->implode(', ');

        return "{$p['down']} of {$p['total']} WAN tunnels down".($where !== '' ? " ({$where})" : '');
    }

    private function downTunnelCount(?Device $d): int
    {
        if (! $d) {
            return 0;
        }

        // Policy: SNMP is the authoritative, real-time signal (the 90s alarm loop);
        // SSH only CONFIRMS and adds per-tunnel detail, and its sweep can be hours
        // stale — a stale SSH table showing "all up" must never hide a live SNMP
        // tunnel alarm (that made a site read Healthy with a critical alarm open).
        //
        // The per-tunnel SNMP alarm (ec:<type>:to_<peer>_<class>) names exactly which
        // tunnel dropped, so it gives a real count, not just "something is wrong". It
        // used to be missed entirely here — only the ':Tunnel' rollup was matched — so
        // an appliance with a live critical tunnel alarm drew all-green.
        $sshDown = $d->tunnels->filter(fn ($t) => $t->status === 'down' && ! $this->outageCleared($t))->count();
        $snmpDown = array_sum(TunnelAlarm::downHubs($d->alarms));

        if ($sshDown > 0 || $snmpDown > 0) {
            return max($sshDown, $snmpDown);
        }

        // Nothing per-tunnel: the vague rollup alone still means the site has a problem.
        return TunnelAlarm::hasRollup($d->alarms) ? 1 : 0;
    }

    /**
     * Is any WAN uplink / next-hop on this edge down RIGHT NOW?
     *
     * Two signals detect a down WAN, at very different speeds:
     *   - The appliance's OWN SNMP alarms — a gateway/next-hop-unreachable alarm
     *     (ec:<t>:gw:<ip>) or a WAN link-down alarm (ec:<t>:wanN) — fire on the
     *     90s alarm loop. Fast.
     *   - The SSH `show system nexthops` poller, which probes each gateway from
     *     the appliance itself. It catches a dead gateway even when the link is
     *     up and no SNMP alarm fires (a local-access/last-mile fault), so it's an
     *     independent detector we must NOT ignore.
     *
     * The SSH poller sweeps ~140 appliances sequentially, so a sweep takes
     * minutes and its NextHopAlert lingers long after the WAN recovers — a
     * restored site kept reading "next-hop DOWN" for minutes. The fix targets
     * only that staleness: if a WAN/gw SNMP alarm has CLEARED at or after the SSH
     * alert opened, the fast SNMP loop already confirmed the WAN is back, so the
     * still-open SSH alert is a straggler → treat as up. When no SNMP alarm ever
     * fired, the SSH poller is the sole detector and is honored as-is.
     */
    private function edgeWanDown(?Device $d): bool
    {
        if (! $d) {
            return false;
        }
        // Live WAN/gw SNMP alarm → down now (fast, authoritative).
        if ($d->alarms->contains(fn ($a) => (bool) preg_match('/:gw:|:wan\d/i', (string) $a->alarm_id))) {
            return true;
        }
        // The appliance's IP-SLA can't reach the internet out a WAN — the next-hop
        // gateway ARPs fine ("reachable") but real traffic (ping 8.8.8.8 -I wanN)
        // fails. That's a WAN down even though `show system nexthops` says up.
        if ($this->ipSlaDownWans($d) !== []) {
            return true;
        }
        // No open SSH next-hop alert → up.
        $openedAt = $d->nextHopAlerts->min('started_at');
        if ($openedAt === null) {
            return false;
        }
        // SSH says a next-hop is down. Stale straggler, or a real SSH-only fault?
        // Stale iff a WAN/gw SNMP alarm cleared at/after this alert opened.
        $recovered = DeviceAlarm::where('device_id', $d->id)
            ->whereNotNull('cleared_at')
            ->where('cleared_at', '>=', $openedAt)
            ->where(fn ($q) => $q->where('alarm_id', 'like', '%:gw:%')->orWhere('alarm_id', 'like', '%:wan%'))
            ->exists();

        return ! $recovered;
    }

    /**
     * WAN interfaces whose IP-SLA monitor is DOWN — the appliance's own end-to-end
     * internet reachability test ("Ping for sp-ipsla…,8.8.8.8… on Port wanN") is
     * failing, so that WAN can't pass traffic even though its next-hop gateway is
     * reachable at layer 2/3. Returns lowercased wan tokens (e.g. ['wan0']).
     *
     * @return list<string>
     */
    /** Read this site again now: next hops, outbound path per circuit, LLDP. */
    public function refresh(Site $site, \App\Services\SiteRefresh $refresh): JsonResponse
    {
        $lock = \Illuminate\Support\Facades\Cache::lock("site_refresh:{$site->id}", 90);
        abort_unless($lock->get(), 429, 'This site is already being read. Wait for it to finish.');
        // At most two sites are read at once across the whole app.
        $slot = null;
        foreach ([1, 2] as $n) {
            $try = \Illuminate\Support\Facades\Cache::lock("site_refresh_slot:{$n}", 90);
            if ($try->get()) {
                $slot = $try;
                break;
            }
        }
        if (! $slot) {
            $lock->release();
            abort(429, 'Two other sites are being read right now. Try again in a minute.');
        }
        try {
            return response()->json($refresh->run($site));
        } finally {
            $slot->release();
            $lock->release();
        }
    }

    private function ipSlaDownWans(?Device $d): array
    {
        if (! $d) {
            return [];
        }
        $wans = [];
        foreach ($d->alarms as $a) {
            $id = (string) $a->alarm_id;
            // A target name that did not resolve is not the monitor going down.
            if (\App\Services\CircuitMonitor::isIpSlaDnsNotice($id)) {
                continue;
            }
            if ((stripos($id, 'ipsla') !== false || stripos($id, 'Ping for') !== false)
                && preg_match('/\bPort (wan\d+)/i', $id, $m)) {
                $wans[strtolower($m[1])] = true;
            }
        }

        return array_keys($wans);
    }

    /**
     * Remediation wording for a down WAN, correct for WHY it's down:
     *   - link down (the wanN interface itself): check the appliance WAN port and
     *     the cable to the modem/ONT first — that's the local side.
     *   - reachable gateway but no traffic (IP-SLA down): do NOT chase the local
     *     cable. The gateway usually sits at the ISP head-end, so it pinging does
     *     not mean the circuit is good — reboot the modem, then open an ISP ticket
     *     to check the circuit path.
     */
    private function wanDownAction(bool $isLinkDown, bool $onBackup): string
    {
        $tail = $onBackup ? ' The SD-WAN is still passing traffic on its backup, but there is no redundancy left.' : '';

        if ($isLinkDown) {
            return 'The WAN interface link is down — check the appliance WAN port and the physical cable to the cable modem / ONT first. If those are good, open an ISP ticket for the modem / fiber.'.$tail;
        }

        return 'The gateway still answers but the circuit is not passing traffic to the internet — and the gateway usually sits at the ISP head-end, so a reachable gateway does NOT mean the circuit is good. Reboot the cable modem first; if that does not restore it, open an ISP ticket to have them check the circuit path end-to-end.'.$tail;
    }

    /**
     * Per-LINK stats for the next-hop markers: the load on the appliance port that
     * gateway is reached through.
     *
     * #887 is what this is for. Every next-hop on an appliance was being stamped with
     * the device-wide interface roll-up, so each gateway reported the same discard and
     * error totals, and "busiest link" was whatever the appliance's hottest port
     * happened to be — never the WAN the operator was pointing at. No traffic figure
     * was shown at all, which is the one thing you actually want when a circuit alarms.
     *
     * Matched exactly on the port name, the same way a circuit resolves its WAN
     * (CircuitBandwidth::resolveInterface): `if_name` or the canonical `if_canonical_name`.
     * A guess would be worse than nothing here — attributing another port's load to this
     * gateway is a wrong reading, not a missing one.
     *
     * When the port cannot be found, or has not been polled recently, the payload says
     * so rather than showing zeros. A quiet link and an unmeasured one look identical in
     * a number and must not look identical on screen.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     */
    private function attachLinkStats(array &$nodes): void
    {
        $wanted = [];   // device id => [lowercased port name, ...]
        foreach ($nodes as $n) {
            $name = strtolower(trim((string) ($n['interface'] ?? '')));
            if (($n['type'] ?? '') === 'nexthop' && $name !== '' && ! empty($n['device_id'])) {
                $wanted[$n['device_id']][$name] = true;
            }
        }
        if ($wanted === []) {
            return;
        }

        $names = collect($wanted)->flatMap(fn ($set) => array_keys($set))->unique()->values()->all();
        $ports = DeviceInterface::whereIn('device_id', array_keys($wanted))
            ->where(fn ($q) => $q->whereIn(DB::raw('LOWER(if_name)'), $names)
                ->orWhereIn(DB::raw('LOWER(if_canonical_name)'), $names))
            ->get(['device_id', 'if_name', 'if_canonical_name', 'status', 'admin_status', 'speed_bps',
                'in_util_pct', 'out_util_pct', 'in_errors_delta', 'out_errors_delta',
                'in_discards_delta', 'out_discards_delta', 'last_polled_at']);

        $byKey = [];
        foreach ($ports as $port) {
            foreach ([$port->if_canonical_name, $port->if_name] as $candidate) {
                $key = $port->device_id.'|'.strtolower(trim((string) $candidate));
                // The canonical name wins: it is the port's own ifName, while if_name may
                // be an operator label that another row also carries.
                $byKey[$key] ??= $port;
            }
        }

        // The interface poller runs every POLL_INTERFACE_SECONDS (default 300). Three
        // missed sweeps and the counters are history, not a reading.
        $fresh = now()->subSeconds(max(900, 3 * (int) config('monitoring.interface_interval', 300)));

        foreach ($nodes as &$n) {
            if (($n['type'] ?? '') !== 'nexthop') {
                continue;
            }
            $name = strtolower(trim((string) ($n['interface'] ?? '')));
            $port = $name === '' ? null : ($byKey[$n['device_id'].'|'.$name] ?? null);
            $measured = $port !== null && $port->last_polled_at !== null && $port->last_polled_at->gte($fresh);

            $why = $port === null
                ? ($name === '' ? 'the appliance does not name a port for this gateway' : "no port named {$name} on this appliance")
                : ($port->last_polled_at === null ? 'this port has never been polled' : 'this port has not been polled recently');

            $in = (float) ($port->in_util_pct ?? 0);
            $out = (float) ($port->out_util_pct ?? 0);
            $speed = (int) ($port->speed_bps ?? 0);

            $n['link'] = Measurement::stamp([
                'if_name' => $port?->if_canonical_name ?: ($port?->if_name ?: ($n['interface'] ?? null)),
                'speed_bps' => $measured && $speed > 0 ? $speed : null,
                'in_util_pct' => $measured ? round($in, 1) : null,
                'out_util_pct' => $measured ? round($out, 1) : null,
                // Load in bits/sec, derived from the utilisation the poller recorded
                // against the port speed. Null without a speed — a percentage of an
                // unknown line rate is not a traffic figure.
                'in_bps' => $measured && $speed > 0 ? (int) round($speed * $in / 100) : null,
                'out_bps' => $measured && $speed > 0 ? (int) round($speed * $out / 100) : null,
                'errors' => $measured ? (int) $port->in_errors_delta + (int) $port->out_errors_delta : null,
                'discards' => $measured ? (int) $port->in_discards_delta + (int) $port->out_discards_delta : null,
                'port_status' => $measured ? Measurement::state((string) $port->status, true) : 'unknown',
            ], $measured, Measurement::SNMP, $port?->last_polled_at, $why);
        }
        unset($n);
    }

    /**
     * Load and counters for each LLDP link, read from the port at one of its ends.
     *
     * The upstream end is tried first, then the downstream end: both ports carry the
     * same traffic, so either is a true reading of the link. A link whose ports cannot
     * be found, or have gone unpolled, says so and carries no numbers.
     */
    private function attachEdgeStats(array &$edges): void
    {
        $wanted = [];   // device id => [lowercased port name => true]
        foreach ($edges as $e) {
            foreach ([['from_device_id', 'from_port'], ['to_device_id', 'to_port']] as [$dev, $port]) {
                foreach ($this->portNames($e[$port] ?? null) as $name) {
                    if (! empty($e[$dev])) {
                        $wanted[$e[$dev]][$name] = true;
                    }
                }
            }
        }
        if ($wanted === []) {
            return;
        }

        $names = collect($wanted)->flatMap(fn ($set) => array_keys($set))->unique()->values()->all();
        $ports = DeviceInterface::whereIn('device_id', array_keys($wanted))
            ->where(fn ($q) => $q->whereIn(DB::raw('LOWER(if_name)'), $names)
                ->orWhereIn(DB::raw('LOWER(if_canonical_name)'), $names))
            ->get(['device_id', 'if_name', 'if_canonical_name', 'status', 'admin_status', 'speed_bps',
                'in_util_pct', 'out_util_pct', 'in_errors_delta', 'out_errors_delta',
                'in_discards_delta', 'out_discards_delta', 'last_polled_at']);

        $byKey = [];
        foreach ($ports as $port) {
            foreach ([$port->if_canonical_name, $port->if_name] as $candidate) {
                $byKey[$port->device_id.'|'.strtolower(trim((string) $candidate))] ??= $port;
            }
        }

        $fresh = now()->subSeconds(max(900, 3 * (int) config('monitoring.interface_interval', 300)));

        foreach ($edges as &$e) {
            if (empty($e['lldp'])) {
                continue;
            }
            $found = null;      // freshly polled port
            $stale = null;      // a port that exists but has no recent reading
            foreach ([['from_device_id', 'from_port'], ['to_device_id', 'to_port']] as [$dev, $portKey]) {
                foreach ($this->portNames($e[$portKey] ?? null) as $name) {
                    $port = $byKey[($e[$dev] ?? '').'|'.$name] ?? null;
                    if ($port === null) {
                        continue;
                    }
                    if ($port->last_polled_at !== null && $port->last_polled_at->gte($fresh)) {
                        $found ??= $port;
                    } else {
                        $stale ??= $port;
                    }
                }
            }
            $port = $found ?? $stale;
            $measured = $found !== null;
            $why = $port === null
                ? 'neither end reports a port for this link'
                : ($port->last_polled_at === null ? 'this port has never been polled' : 'this port has not been polled recently');

            $in = (float) ($port->in_util_pct ?? 0);
            $out = (float) ($port->out_util_pct ?? 0);
            $speed = (int) ($port->speed_bps ?? 0);

            $e['link'] = Measurement::stamp([
                'if_name' => $port?->if_canonical_name ?: $port?->if_name,
                'speed_bps' => $measured && $speed > 0 ? $speed : null,
                'in_util_pct' => $measured ? round($in, 1) : null,
                'out_util_pct' => $measured ? round($out, 1) : null,
                'in_bps' => $measured && $speed > 0 ? (int) round($speed * $in / 100) : null,
                'out_bps' => $measured && $speed > 0 ? (int) round($speed * $out / 100) : null,
                'errors' => $measured ? (int) $port->in_errors_delta + (int) $port->out_errors_delta : null,
                'discards' => $measured ? (int) $port->in_discards_delta + (int) $port->out_discards_delta : null,
            ], $measured, Measurement::SNMP, $port?->last_polled_at, $why);
        }
        unset($e);
    }

    /**
     * The names a port may be stored under: as LLDP reports it, and without a
     * logical-unit suffix (LLDP says "xe-0/1/0.0", the interface table "xe-0/1/0").
     *
     * @return string[]
     */
    private function portNames(?string $port): array
    {
        $name = strtolower(trim((string) $port));
        if ($name === '') {
            return [];
        }
        $base = preg_replace('/\.\d+$/', '', $name);

        return array_values(array_unique([$name, $base]));
    }

    private function ifToken(?string $port): ?string
    {
        if ($port === null || $port === '') {
            return $port;
        }
        $port = trim($port);

        return preg_match('#^[A-Za-z]+[\w./:-]*\d#', $port, $m) ? rtrim($m[0], '.:-') : $port;
    }

    /**
     * Name the root cause from the same-site dependency chain: a down underlay
     * circuit with a downstream next-hop/tunnel failure is the root; the rest are
     * symptoms. A tunnel/next-hop failure with the circuit still up points at the
     * Silver Peak / last mile instead.
     */
    private function rootCause(Site $site, ?Device $edgeDev, array $edges, ?string $firstNhId = null, $circuits = null): array
    {
        $downCircuit = ($circuits ?? $site->circuits)->first(fn ($c) => $this->circuitLive($c));

        // The appliance's OWN SNMP alarms are the authoritative, real-time WAN
        // signal — the SSH next-hop poller can lag or miss it (see edgeWanDown).
        // Pull the gateway IP a gw:<ip> alarm names, to label the down next-hop.
        $gwAlarmIp = '';
        if ($edgeDev) {
            foreach ($edgeDev->alarms as $a) {
                if (preg_match('/:gw:([0-9.]+)/i', (string) $a->alarm_id, $m)) {
                    $gwAlarmIp = $m[1];
                }
            }
        }

        $nextHopDown = $this->edgeWanDown($edgeDev);
        $downTunnels = $this->downTunnelCount($edgeDev);

        // Name the actual down WAN next-hop(s) from the polled table; the
        // device-level next_hop_ip is usually empty on multi-WAN edges.
        $downNhIps = '';
        if ($nextHopDown && $edgeDev) {
            $downNhIps = $edgeDev->nextHops
                ->where('status', 'down')
                ->pluck('ip_address')
                ->filter()
                ->implode(', ');
            // Fall back to the gateway IP the appliance named in its alarm, then to
            // the device's configured next hop.
            $downNhIps = $downNhIps !== '' ? $downNhIps : ($gwAlarmIp !== '' ? $gwAlarmIp : (string) $edgeDev->next_hop_ip);
        }

        // IP-SLA down with no gateway or link alarm and no next hop measured down:
        // the next hop answers and the break is beyond it. Saying "unreachable"
        // there contradicts the appliance's own next-hop table.
        $hopAnswers = $nextHopDown && $edgeDev
            && ! $edgeDev->alarms->contains(fn ($a) => (bool) preg_match('/:gw:|:wan\d/i', (string) $a->alarm_id))
            && $edgeDev->nextHops->where('status', 'down')->isEmpty()
            && $this->ipSlaDownWans($edgeDev) !== [];
        $hopWords = null;
        if ($hopAnswers) {
            $wans = $this->ipSlaDownWans($edgeDev);
            $ips = $edgeDev->nextHops->filter(fn ($nh) => in_array(strtolower((string) $nh->interface), $wans, true))->pluck('ip_address')->filter()->implode(', ');
            $hopWords = strtoupper(implode(', ', $wans)).': next hop'.($ips !== '' ? " {$ips}" : '').' answers, but nothing passes beyond it (the appliance\'s IP-SLA test is down)';
        }

        $symptomList = [];
        if ($hopAnswers) {
            $symptomList[] = $hopWords;
        } elseif ($nextHopDown) {
            $symptomList[] = $downNhIps !== ''
                ? "next-hop {$downNhIps} unreachable"
                : 'next-hop unreachable';
        }
        $paths = $this->wanPaths($edgeDev);
        $sshDownOverlays = $edgeDev ? $edgeDev->tunnels->filter(fn ($t) => $t->status === 'down' && ! $this->outageCleared($t))->count() : 0;
        // What is actually known about the tunnels, in words that claim no more.
        $tunnelWords = null;
        if ($downTunnels > 0) {
            $overlayTotal = $edgeDev ? $edgeDev->tunnels->count() : 0;
            if ($sshDownOverlays > 0) {
                $tunnelWords = "{$sshDownOverlays} of {$overlayTotal} SD-WAN overlay tunnels down";
            } elseif ($paths && $paths['down'] > 0) {
                $tunnelWords = self::pathsText($paths).($overlayTotal ? "; all {$overlayTotal} overlay tunnels still up on the other WAN" : '');
            } else {
                $tunnelWords = 'the appliance has a tunnel-down alarm; which tunnels is not known yet';
            }
            $symptomList[] = $tunnelWords;
        }

        // Is the site STILL passing traffic? An up tunnel or a second live WAN
        // next-hop means the SD-WAN failed over — the site is degraded (redundancy
        // lost), not down. This is what distinguishes "1 of 2 circuits down, still
        // working" from a real outage.
        $allCircuits = $circuits ?? $site->circuits;
        $downCircuitCount = $allCircuits->filter(fn ($c) => $this->circuitLive($c))->count();
        $upTunnels = $edgeDev ? $edgeDev->tunnels->where('status', 'up')->count() : 0;
        // A WAN whose IP-SLA is down ARPs its gateway ("reachable") but can't pass
        // traffic — it is NOT a working WAN, so don't let it mask a real outage when
        // every uplink is dead.
        $slaDownWans = $this->ipSlaDownWans($edgeDev);
        $upNextHops = $edgeDev ? $edgeDev->nextHops
            ->where('status', '!=', 'down')
            ->reject(fn ($nh) => in_array(strtolower((string) $nh->interface), $slaDownWans, true))
            ->count() : 0;
        // Both signals above are SSH-polled off the appliance, and SSH cannot refresh
        // what will not answer: when the appliance goes unreachable its tunnel and
        // next-hop tables simply FREEZE at their last values, every one of them "up".
        // Site #045 went completely dark with both Lumen circuits down and the
        // topology reported "running on backup WAN, redundancy lost" off those frozen
        // rows — the exact inversion of the rule this app is built on. A device that
        // is not answering confirms nothing.
        $edgeUnreachable = $edgeDev !== null && $edgeDev->isDown();

        // And a tunnel has to ride a circuit. When every circuit we actually monitor
        // at the site is down, there is no path left for one to be up on. Muted
        // circuits are excluded on purpose: a paused circuit's status is not evidence
        // of anything, in either direction.
        $monitoredCircuits = $allCircuits->where('monitoring_enabled', true);
        $everyCircuitDown = $monitoredCircuits->isNotEmpty()
            && $monitoredCircuits->every(fn ($c) => $c->status === 'down');

        $hasWorkingWan = ! $edgeUnreachable
            && ! $everyCircuitDown
            && ($upTunnels > 0 || $upNextHops > 0);

        // A per-layer readout so the UI can answer "is it the circuit, the next-hop, or
        // the tunnels?" at a glance instead of only in the prose action line. Every
        // active incident carries this.
        $tunnelTotal = $edgeDev ? $edgeDev->tunnels->count() : 0;
        $layers = [
            'circuit' => [
                'state' => $downCircuit ? 'down' : 'up',
                'label' => $downCircuit ? "{$downCircuit->isp_name} {$downCircuit->circuit_id} down" : 'WAN circuit up',
            ],
            // Both of these are read off the appliance over SSH. If it is not
            // answering they are last-known values of unknown age, so they are
            // reported as UNMEASURED — never as a green tick, and never as a red
            // cross either. We do not know; saying so is the whole point.
            'next_hop' => [
                'state' => Measurement::state($nextHopDown && ! $hopAnswers ? 'down' : 'up', ! $edgeUnreachable),
                'source' => Measurement::SSH,
                'label' => $edgeUnreachable
                    ? 'next-hop not measured — appliance unreachable'
                    : ($hopAnswers ? $hopWords : ($nextHopDown ? ($downNhIps !== '' ? "next-hop {$downNhIps} unreachable" : 'next-hop unreachable') : 'next-hop reachable')),
            ],
            'tunnels' => [
                'state' => Measurement::state($downTunnels > 0 ? ($upTunnels > 0 ? 'degraded' : 'down') : 'up', ! $edgeUnreachable),
                'source' => Measurement::SSH,
                'label' => $edgeUnreachable
                    ? 'tunnels not measured — appliance unreachable'
                    : ($downTunnels > 0 ? ($tunnelWords ?? 'SD-WAN tunnels down') : 'SD-WAN tunnels up'),
            ],
            'passing_traffic' => $hasWorkingWan,
        ];

        // DEGRADED (not an outage): a WAN circuit/next-hop is down but the SD-WAN is
        // still up on another path. Warn — don't cry "outage" and send a tech when
        // the site is running on its backup WAN.
        if (($downCircuit || $nextHopDown) && $hasWorkingWan && $edgeDev) {
            // Name the actual down WAN so the operator sees WHICH uplink failed —
            // the interface (wan0/wan1) from the appliance's link-down alarm, and
            // the ISP/circuit riding that interface — not just a bare next-hop IP.
            $downWan = '';
            $isLinkDown = false; // a real wanN link-down alarm (interface itself down)
            foreach ($edgeDev->alarms as $a) {
                if (preg_match('/:(wan\d)\b/i', (string) $a->alarm_id, $m)) {
                    $downWan = strtolower($m[1]);
                    $isLinkDown = true;
                    break;
                }
            }
            // Or the WAN whose IP-SLA can't reach the internet (reachable next-hop,
            // no traffic) — "Port wanN" in the IP-SLA alarm, not a ":wanN" link alarm.
            $downWan = $downWan ?: ($this->ipSlaDownWans($edgeDev)[0] ?? '');
            $wanCircuit = $downCircuit ?? ($downWan ? $allCircuits->firstWhere('wan_interface', $downWan) : null);
            if ($wanCircuit) {
                $what = trim(($downWan ? strtoupper($downWan).' — ' : '')."{$wanCircuit->isp_name} {$wanCircuit->circuit_id}");
            } elseif ($downWan) {
                $what = strtoupper($downWan);
            } else {
                $what = $downNhIps !== '' ? "next-hop {$downNhIps}" : 'a WAN path';
            }

            return [
                'active' => true,
                // A WAN going down is CRITICAL even when failover holds — the site is
                // running with no redundancy and one more failure isolates it. Loud,
                // but the summary makes clear traffic is still flowing on the backup.
                'severity' => 'critical',
                'root_type' => 'degraded',
                'root_label' => $edgeDev->name,
                'device_id' => $edgeDev->id,
                'circuit_id' => ($downCircuit ?? $wanCircuit)?->id,
                'support_phone' => $wanCircuit ? (optional($wanCircuit->ispProvider)->support_phone ?? $wanCircuit->support_phone) : null,
                'symptoms' => $symptomList,
                'layers' => $layers,
                'summary' => "{$what} DOWN — running on backup WAN, redundancy lost",
                'action' => $this->wanDownAction($isLinkDown, true),
                'root_edge' => null,
            ];
        }

        // Root = the ISP underlay: a circuit is down AND there is no working WAN
        // left, so downstream failed. All circuits down = the site is isolated.
        if ($downCircuit && ($nextHopDown || $downTunnels > 0 || ! $hasWorkingWan)) {
            $rootEdge = null;
            if ($edgeDev) {
                $to = $firstNhId ?? "ec-{$edgeDev->id}";
                $rootEdge = ['from' => "isp-{$downCircuit->id}", 'to' => $to];
            }
            $isolated = $downCircuitCount > 1 && $allCircuits->where('status', '!=', 'down')->isEmpty();
            $summary = $isolated
                ? "Site isolated — all {$downCircuitCount} WAN circuits down"
                : "ISP outage — {$downCircuit->isp_name} {$downCircuit->circuit_id} down";

            return [
                'active' => true,
                'severity' => 'critical',
                'root_type' => 'circuit',
                'root_label' => "{$downCircuit->isp_name} {$downCircuit->circuit_id}",
                'circuit_id' => $downCircuit->id,
                'support_phone' => optional($downCircuit->ispProvider)->support_phone ?? $downCircuit->support_phone,
                'symptoms' => $symptomList,
                'layers' => $layers,
                'summary' => $summary,
                'action' => 'Open an ISP ticket to have the circuit checked; the monitored IP is unreachable.',
                'root_edge' => $rootEdge,
            ];
        }

        // A WAN is down with no failover left. TWO different faults land here, and
        // they need different remediation:
        //   - next-hop UNREACHABLE (gateway doesn't even ARP) or a wanN link-down →
        //     the local side: check the WAN port + cable to the modem/ONT first.
        //   - IP-SLA down (gateway reachable, no internet traffic) → NOT the local
        //     cable; reboot the modem, then ISP ticket for the circuit path.
        if ($nextHopDown && ! $downCircuit && $edgeDev) {
            $linkOrGwDown = $edgeDev->alarms->contains(fn ($a) => (bool) preg_match('/:gw:|:wan\d/i', (string) $a->alarm_id))
                || $edgeDev->nextHops->where('status', 'down')->isNotEmpty();
            $slaWan = $this->ipSlaDownWans($edgeDev)[0] ?? '';

            if (! $linkOrGwDown && $slaWan !== '') {
                $summary = 'WAN '.strtoupper($slaWan)." can't reach the internet at {$edgeDev->name} — gateway reachable, no traffic";
            } else {
                $nhText = $downNhIps !== '' ? " — next-hop {$downNhIps} unreachable" : '';
                $summary = "WAN uplink down at {$edgeDev->name}{$nhText}";
            }

            return [
                'active' => true,
                'root_type' => 'access',
                'root_label' => $edgeDev->name,
                'device_id' => $edgeDev->id,
                'support_phone' => null,
                'symptoms' => $symptomList,
                'layers' => $layers,
                'summary' => $summary,
                'action' => $this->wanDownAction($linkOrGwDown, false),
                'root_edge' => null,
            ];
        }

        // Next-hop reachable but SD-WAN tunnels are down → the overlay / appliance,
        // not the local access link.
        if ($downTunnels > 0 && ! $downCircuit && $edgeDev) {
            return [
                'active' => true,
                'root_type' => 'edge',
                'root_label' => $edgeDev->name,
                'device_id' => $edgeDev->id,
                'support_phone' => null,
                'symptoms' => $symptomList,
                'layers' => $layers,
                'summary' => "SD-WAN overlay degraded at {$edgeDev->name}",
                'action' => 'The next-hop is reachable but SD-WAN tunnels are down — check the EdgeConnect overlay / Business Intent config or the far-end appliance.',
                'root_edge' => null,
            ];
        }

        // A down circuit with no edge downstream — still an ISP problem.
        if ($downCircuit) {
            return [
                'active' => true,
                'root_type' => 'circuit',
                'root_label' => "{$downCircuit->isp_name} {$downCircuit->circuit_id}",
                'circuit_id' => $downCircuit->id,
                'support_phone' => optional($downCircuit->ispProvider)->support_phone ?? $downCircuit->support_phone,
                'symptoms' => $symptomList,
                'layers' => $layers,
                'summary' => "Circuit down — {$downCircuit->isp_name} {$downCircuit->circuit_id}",
                'action' => 'Open an ISP ticket to have the circuit checked; the monitored IP is unreachable.',
                'root_edge' => null,
            ];
        }

        // No WAN fault, but a managed access switch is unreachable (device-down):
        // that switch — and everything hanging off it — is dark. Name it, don't
        // leave the site looking healthy.
        $downSwitch = $site->devices->first(fn ($d) => in_array($d->role, ['switch', 'firewall'], true)
            && $d->alarms->contains(fn ($a) => $a->alarm_id === 'device-unreachable'));
        if ($downSwitch) {
            return [
                'active' => true,
                'severity' => 'critical',
                'root_type' => 'switch',
                'root_label' => $downSwitch->name,
                'device_id' => $downSwitch->id,
                'support_phone' => null,
                'symptoms' => ["{$downSwitch->name} unreachable"],
                'summary' => "Switch down — {$downSwitch->name} unreachable",
                'action' => 'The switch is unreachable (power, its uplink, or the switch itself). Check its uplink port and power; endpoints on it are offline.',
                'root_edge' => null,
            ];
        }

        return ['active' => false, 'summary' => 'Healthy', 'symptoms' => [], 'action' => null, 'root_edge' => null];
    }
}
