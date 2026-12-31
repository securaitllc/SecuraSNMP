<?php

namespace App\Services;

use App\Models\Circuit;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\Site;

/**
 * Cross-site tunnel correlation for the SD-WAN overlay.
 *
 * A hub holds a tunnel to every spoke, so when a spoke's transport fails the HUB
 * alarms too ("to_<spoke>" tunnel down) — and a hub outage erupts as ~130 tunnel
 * alarms across the fleet. Both are symptoms of ONE end's real problem.
 *
 * The rule: a tunnel alarm "to_<remote>" is a symptom of the REMOTE end — so when
 * that remote site has a genuine LOCAL-transport problem (its edge unreachable, or
 * its gateway / IP-SLA / circuit down), the tunnel alarm is suppressed from wherever
 * it landed and rolled under the remote site's incident. This works in BOTH
 * directions with no special-casing:
 *   - hub "to_<spoke>" alarms suppress when the spoke's transport is down;
 *   - every spoke's "to_<hub>" alarm suppresses when the hub's transport is down
 *     (one hub incident affecting N spokes, instead of N scattered tunnel alarms).
 *
 * The tunnel ROLLUP (":Tunnel") and the per-tunnel symptom are never used to judge
 * health — only a site's own local transport is, so this can't chase its own tail.
 */
class TunnelCorrelation
{
    /** @return array{suppressed_alarm_ids: list<int>, incidents: list<array<string,mixed>>} */
    public function analyze(): array
    {
        // Every appliance's label token → its site, so a "to_<token>" resolves to a site.
        // Tokens are compared in a canonical form (leading zeros stripped per digit-run),
        // because a hub's tunnel label and the peer's device name disagree on zero-padding
        // — the hub names the tunnel "to_LA0001-SC63" while the edge is "LA0001-SC063_SDW".
        // Left unnormalized, that one-character mismatch left every tunnel symptom on the
        // hub instead of rolling it under the branch that was actually down (#063).
        //
        // Index EVERY name the appliance has answered to, not just the record's. A
        // rename on the console is invisible to `devices.name` until an operator
        // adopts it, but the peers pick it up within minutes — so on 18 September
        // the hubs began raising "to_SC125-ECB01_*" while the record still read
        // "GA0008-SC125_SDW" (tokens sc125-ecb1 vs ga8-sc125). Nothing matched, so
        // every tunnel symptom for that branch stayed on the HQ hubs and read as an
        // HQ fault. `snmp_hostname` is what the box says now and `previous_name` is
        // what it said before an adopt, which covers the window on either side of
        // the rename.
        //
        // `snmp_hostname` is whatever the appliance chooses to answer, so it may only
        // fill a gap: a token an operator-recorded name (`name`, `previous_name`)
        // already claims stays with that site, and a token claimed by more than one
        // site maps to nothing. Otherwise one appliance answering with another's
        // hostname would pull that peer's tunnel alarms onto its own site and, if its
        // site is unhealthy, hide them from the NOC.
        $edges = Device::where('role', 'edgeconnect')->get(['id', 'site_id', 'name', 'snmp_hostname', 'previous_name']);
        $owned = [];
        $observed = [];
        foreach ($edges as $e) {
            if ($e->site_id === null) {
                continue;
            }
            foreach ([$e->name, $e->previous_name] as $alias) {
                $t = self::canonicalToken(self::labelToken((string) $alias));
                if ($t !== '') {
                    $owned[$t][$e->site_id] = true;
                }
            }
            $t = self::canonicalToken(self::labelToken((string) $e->snmp_hostname));
            if ($t !== '') {
                $observed[$t][$e->site_id] = true;
            }
        }
        $tokenToSite = [];
        foreach ($owned as $t => $sites) {
            if (count($sites) === 1) {
                $tokenToSite[$t] = array_key_first($sites);
            }
        }
        foreach ($observed as $t => $sites) {
            if (! isset($owned[$t]) && count($sites) === 1) {
                $tokenToSite[$t] = array_key_first($sites);
            }
        }

        $unhealthy = $this->unhealthySites();      // site_id => reason
        if ($unhealthy === [] || $tokenToSite === []) {
            return ['suppressed_alarm_ids' => [], 'incidents' => []];
        }

        $siteNames = Site::whereIn('id', array_keys($unhealthy))->pluck('name', 'id');
        $deviceById = $edges->keyBy('id');

        // Active per-tunnel alarms ("ec:<t>:to_<remote>_<localWan>-<remoteWan>").
        // ":to" narrows it in SQL; remoteToken() below confirms the exact "to_" shape
        // (a bound "\_" escape is unreliable across SQLite/MySQL, so we filter in PHP).
        $tunnelAlarms = DeviceAlarm::whereNull('cleared_at')
            ->where('alarm_id', 'like', '%:to%')
            ->get(['id', 'device_id', 'alarm_id']);

        $bySite = [];        // rootSiteId => [alarm ids]
        $peersBySite = [];   // rootSiteId => set of device names carrying the symptom
        foreach ($tunnelAlarms as $a) {
            $token = self::remoteToken($a->alarm_id);
            $token = $token !== null ? self::canonicalToken($token) : null;
            $remoteSite = $token !== null ? ($tokenToSite[$token] ?? null) : null;
            if ($remoteSite === null || ! isset($unhealthy[$remoteSite])) {
                continue; // remote end healthy or unknown → this is a real local alarm, keep it
            }
            // A down circuit explains only the tunnels that ride it.
            if (isset($this->circuitOnly[$remoteSite]) && ! self::ridesDownCircuit($a->alarm_id, $this->circuitOnly[$remoteSite])) {
                continue;
            }
            $bySite[$remoteSite][] = $a->id;
            $carrier = optional($deviceById->get($a->device_id))->name;
            if ($carrier) {
                $peersBySite[$remoteSite][$carrier] = true;
            }
        }

        $suppressed = [];
        $incidents = [];
        foreach ($bySite as $siteId => $ids) {
            $suppressed = array_merge($suppressed, $ids);
            $peers = array_keys($peersBySite[$siteId] ?? []);
            $incidents[] = [
                'kind' => 'tunnel',
                'site_id' => $siteId,
                'site_name' => $siteNames[$siteId] ?? null,
                'root_device_name' => $siteNames[$siteId] ?? "site {$siteId}",
                'root_role' => 'sd-wan',
                'reason' => $unhealthy[$siteId],
                'affected' => ['tunnels' => count($ids)],
                'affected_total' => count($ids),
                'suppressed_count' => count($ids),
                'suppressed_alarm_ids' => $ids,
                'suppressed_device_names' => $peers,
            ];
        }

        return ['suppressed_alarm_ids' => array_values(array_unique($suppressed)), 'incidents' => $incidents];
    }

    /**
     * Sites with a genuine LOCAL-transport failure — the root a tunnel symptom rolls up
     * to. Edge unreachable, an active gateway/IP-SLA alarm, or a down circuit. NOT the
     * tunnel rollup itself (that is the symptom, and would make this circular).
     *
     * @return array<int,string> site_id => short reason
     */
    private function unhealthySites(): array
    {
        $out = [];

        // Edge appliance unreachable.
        DeviceAlarm::deviceDown()
            ->join('devices', 'devices.id', '=', 'device_alarms.device_id')
            ->where('devices.role', 'edgeconnect')
            ->pluck('devices.site_id')->filter()
            ->each(function ($s) use (&$out) {
                $out[$s] = 'edge unreachable';
            });

        // Local-transport alarm (gateway / IP-SLA) on the site's edge.
        DeviceAlarm::whereNull('cleared_at')
            ->join('devices', 'devices.id', '=', 'device_alarms.device_id')
            ->where('devices.role', 'edgeconnect')
            ->get(['device_alarms.alarm_id', 'device_alarms.description', 'devices.site_id'])
            ->each(function ($a) use (&$out) {
                if (! isset($out[$a->site_id]) && AlarmCircuitResolver::isLocalTransport($a->alarm_id, (string) $a->description)) {
                    $out[$a->site_id] = 'gateway / IP-SLA down';
                }
            });

        // A circuit at the site is down. Only a monitored circuit counts: a paused one
        // keeps the status it had when it was paused, which says nothing about now.
        $this->circuitOnly = [];
        Circuit::where('monitoring_enabled', true)->whereNotNull('site_id')
            ->get(['id', 'site_id', 'status', 'wan_interface', 'circuit_type'])
            ->groupBy('site_id')
            ->each(function ($circuits, $s) use (&$out) {
                if (isset($out[$s]) || ! $circuits->contains(fn (Circuit $c) => self::isDown($c))) {
                    return;
                }
                $out[$s] = 'circuit down';
                $this->circuitOnly[$s] = $circuits;
            });

        return $out;
    }

    /**
     * Sites whose only fault is a down circuit, with their monitored circuits. The
     * edge is still up there, so a tunnel over another circuit is its own problem.
     *
     * @var array<int, \Illuminate\Support\Collection<int, Circuit>>
     */
    private array $circuitOnly = [];

    private static function isDown(Circuit $c): bool
    {
        return strtolower((string) $c->status) === 'down';
    }

    /**
     * Does this tunnel alarm ride a down circuit at the remote site?
     *
     * The alarm names the remote WAN label ("..._DIA1-DIA2" ends on the remote "dia2").
     * When that label is one of the site's circuits, that circuit decides. When it
     * cannot be told, the tunnel is explained only if every circuit there is down:
     * with another circuit still up, the alarm stays visible.
     *
     * @param  \Illuminate\Support\Collection<int, Circuit>  $circuits  the remote site's monitored circuits
     */
    private static function ridesDownCircuit(string $alarmId, $circuits): bool
    {
        $last = ltrim((string) strrchr(AlarmCircuitResolver::sourceOf($alarmId), '_'), '_');   // "DIA1-DIA2"
        $dash = strrpos($last, '-');
        $remoteWan = $dash === false ? '' : strtolower(trim(substr($last, $dash + 1)));

        $match = $remoteWan === '' ? collect() : $circuits->filter(fn (Circuit $c) => strtolower(trim((string) $c->wan_interface)) === $remoteWan
            || strtolower(trim((string) $c->circuit_type)) === $remoteWan);
        if ($match->count() === 1) {
            return self::isDown($match->first());
        }

        return $circuits->every(fn (Circuit $c) => self::isDown($c));
    }

    /** "FL0092-HCF_SDW" → "fl0092-hcf" — the token that appears in tunnel labels. */
    public static function labelToken(?string $deviceName): string
    {
        $n = strtolower(trim((string) $deviceName));

        return trim((string) preg_replace('/[_\- ]*sdw\d*$/', '', $n));
    }

    /**
     * Canonical form for comparing appliance tokens: strip leading zeros inside each
     * digit-run so "la0001-sc63" and "la0001-sc063" (and "la1-sc63") all compare equal.
     * The peer number keeps its value ("sc63" ≠ "sc163"), only zero-padding is ignored.
     */
    public static function canonicalToken(string $token): string
    {
        return (string) preg_replace_callback('/\d+/', fn ($m) => ltrim($m[0], '0') ?: '0', strtolower(trim($token)));
    }

    /** "ec:65537:to_FL0034-SC055_DIA1-DIA1" → "fl0034-sc055" (the remote appliance token). */
    public static function remoteToken(string $alarmId): ?string
    {
        $src = AlarmCircuitResolver::sourceOf($alarmId); // "to_FL0034-SC055_DIA1-DIA1"
        if (! str_starts_with(strtolower($src), 'to_')) {
            return null;
        }
        $afterTo = substr($src, 3);                       // "FL0034-SC055_DIA1-DIA1"
        $lastUnderscore = strrpos($afterTo, '_');
        $token = $lastUnderscore === false ? $afterTo : substr($afterTo, 0, $lastUnderscore);
        $token = strtolower(trim($token));

        return $token === '' ? null : $token;
    }
}
