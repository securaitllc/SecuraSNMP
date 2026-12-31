<?php

namespace App\Services;

use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Answers "where is this, and how does it reach the network": a MAC, an IP or a
 * device name becomes a hop-by-hop path, built only from what the pollers already
 * stored (switch MAC tables, ARP tables, LLDP neighbours). Nothing is polled here.
 *
 * It reports what was seen and when. A switch that no longer lists the address is
 * shown as "last seen", never as where the device is now.
 */
class PathTraceService
{
    /** A port with more addresses than this is a hub or a missed uplink, not a lead. */
    private const SHARED_PORT_CAP = 8;

    /** Roles that end a path: the site's way out to the WAN. */
    private const EDGE_ROLES = ['edgeconnect', 'firewall', 'router'];

    public function trace(string $query, ?int $siteId = null): array
    {
        $q = trim($query);
        $result = ['query' => $q, 'kind' => 'none', 'candidates' => [], 'trace' => null];
        if ($q === '') {
            return $result;
        }

        if (filter_var($q, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $this->traceIp($q, $siteId, $result);
        }

        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $q));
        if (strlen($hex) === 12 && preg_match('/^[0-9A-Fa-f:.\- ]+$/', $q)) {
            $mac = implode(':', str_split($hex, 2));
            $result['kind'] = 'mac';
            $result['trace'] = $this->traceMac($mac, $siteId, null);

            return $result;
        }

        return $this->traceName($q, $result);
    }

    private function traceIp(string $ip, ?int $siteId, array $result): array
    {
        $result['kind'] = 'ip';

        // The address of a device Nodus manages: trace the device itself.
        $device = Device::where('ip_address', $ip)->first();
        if ($device) {
            $result['kind'] = 'device';
            $result['trace'] = $this->traceDevice($device);

            return $result;
        }

        // Sites reuse the same private ranges, so one address can be many devices.
        $owners = DB::table('arp_entries')
            ->leftJoin('sites', 'sites.id', '=', 'arp_entries.site_id')
            ->where('arp_entries.ip', $ip)
            ->orderByDesc('arp_entries.last_seen_at')
            ->get(['arp_entries.mac', 'arp_entries.site_id', 'arp_entries.last_seen_at', 'sites.name as site_name'])
            ->unique(fn ($r) => $r->mac.'|'.$r->site_id)
            ->values();

        if ($owners->isEmpty()) {
            return $result;
        }

        $result['candidates'] = $owners->map(fn ($r) => [
            'mac' => $r->mac,
            'site_id' => $r->site_id,
            'site_name' => $r->site_name,
            'last_seen' => $this->iso($r->last_seen_at),
        ])->all();

        $pick = ($siteId ? $owners->firstWhere('site_id', $siteId) : null) ?? $owners->first();
        $result['trace'] = $this->traceMac($pick->mac, $pick->site_id, $ip);

        return $result;
    }

    private function traceName(string $q, array $result): array
    {
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
        $devices = Device::with('site:id,name')
            ->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('snmp_hostname', 'like', $like))
            ->orderBy('name')
            ->limit(12)
            ->get();
        if ($devices->isEmpty()) {
            return $result;
        }

        $result['kind'] = 'device';
        $exact = $devices->first(fn ($d) => strcasecmp($d->name, $q) === 0);
        if (! $exact && $devices->count() > 1) {
            $result['candidates'] = $devices->map(fn ($d) => [
                'device_id' => $d->id,
                'name' => $d->name,
                'site_id' => $d->site_id,
                'site_name' => $d->site?->name,
            ])->all();

            return $result;
        }

        $result['trace'] = $this->traceDevice($exact ?? $devices->first());

        return $result;
    }

    /**
     * An endpoint: the port it is plugged into, the switches that carry it upward, and
     * the gateway that answers for its IP.
     */
    private function traceMac(string $mac, ?int $siteId, ?string $ip): array
    {
        $seen = DB::table('mac_addresses')
            ->join('devices', 'devices.id', '=', 'mac_addresses.device_id')
            ->leftJoin('sites', 'sites.id', '=', 'devices.site_id')
            ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'mac_addresses.device_interface_id')
            ->where('mac_addresses.mac', $mac)
            ->orderByDesc('mac_addresses.last_seen_at')
            ->get([
                'mac_addresses.device_id', 'mac_addresses.device_interface_id', 'mac_addresses.vlan', 'mac_addresses.oui_vendor',
                'mac_addresses.last_seen_at', 'mac_addresses.absent_since', 'devices.name as device_name', 'devices.role as device_role',
                'devices.site_id', 'sites.name as site_name', 'device_interfaces.if_name',
            ]);

        $arp = DB::table('arp_entries')
            ->join('devices', 'devices.id', '=', 'arp_entries.device_id')
            ->leftJoin('sites', 'sites.id', '=', 'arp_entries.site_id')
            ->where('arp_entries.mac', $mac)
            ->orderByDesc('arp_entries.last_seen_at')
            ->get([
                'arp_entries.ip', 'arp_entries.device_id', 'arp_entries.site_id', 'arp_entries.interface', 'arp_entries.last_seen_at',
                'devices.name as device_name', 'devices.role as device_role', 'sites.name as site_name',
            ]);

        // The site to trace in: the one asked for, else where it is listed now, else
        // where it was seen most recently.
        $bySite = $seen->groupBy('site_id');
        $site = $siteId
            ?? $seen->first(fn ($r) => $r->absent_since === null)?->site_id
            ?? $seen->first()?->site_id
            ?? $arp->first()?->site_id;
        $here = ($bySite[$site] ?? collect())->unique('device_id')->values();
        $arpHere = $arp->where('site_id', $site)->values();

        $trace = [
            'target' => [
                'kind' => 'endpoint',
                'mac' => $mac,
                'vendor' => $seen->first()?->oui_vendor,
                'ips' => $arpHere->pluck('ip')->when($ip, fn ($c) => $c->prepend($ip))->unique()->take(4)->values()->all(),
                'name' => null,
            ],
            'site' => ['id' => $site, 'name' => $here->first()?->site_name ?? $arpHere->first()?->site_name],
            'state' => 'unknown',
            'hops' => [],
            'also_seen' => [],
            'shares_port' => [],
            'other_sites' => $bySite->except([$site])->map(fn ($rows, $id) => [
                'site_id' => $id,
                'site_name' => $rows->first()->site_name,
                'last_seen' => $this->iso($rows->first()->last_seen_at),
                'present' => $rows->contains(fn ($r) => $r->absent_since === null),
            ])->values()->all(),
            'notes' => [],
        ];

        // LLDP of every switch at the site, not only those that learned the address:
        // the way up to the gateway can pass through one that has not reported it.
        $siteDevices = DB::table('devices')->where('site_id', $site)->get(['id', 'name', 'role'])->keyBy('id');
        $links = $this->links($siteDevices->keys()->merge($here->pluck('device_id')));
        $port = fn ($r) => $this->portKey($r->device_id, $r->if_name);
        $gw = $arpHere->first();

        // The access port: a port with no switch on its far end. If the address shows on
        // several, the one that still lists it wins, then the most recent.
        $access = $here
            ->filter(fn ($r) => $r->if_name && ! isset($links['switch'][$port($r)]) && ! str_starts_with(strtolower($r->if_name), 'ae'))
            ->sortBy(fn ($r) => [$r->absent_since === null ? 0 : 1, -strtotime((string) $r->last_seen_at)])
            ->first();

        $placed = [];
        $gatewayVia = null;
        if ($access) {
            $endpoint = $links['endpoint'][$port($access)] ?? null;
            // A phone announces a registration string, not a name; its extension reads better.
            $trace['target']['name'] = $endpoint
                ? ($endpoint->extension ? 'Extension '.$endpoint->extension : ($endpoint->remote_sysname ?: null))
                : null;
            $trace['state'] = $access->absent_since === null ? 'present' : 'last_seen';
            $trace['hops'][] = $this->hop('access', $access, $endpoint
                ? 'Plugged in here. The port reports '.($endpoint->endpoint_model ?: $endpoint->remote_sysname ?: 'a device').'.'
                : 'Plugged in here. No switch is on this port.');
            $placed[$access->device_id] = true;
            $trace['shares_port'] = $this->sharesPort($access, $mac, $site);
            if ($trace['shares_port']) {
                $first = $trace['shares_port'][0];
                $label = $first['name'] ?? $first['vendor'] ?? 'another device';
                $addr = $first['ips'][0] ?? $first['mac'];
                // A known-device label often carries the address already.
                $who = str_contains($label, $addr) ? $label : trim($label.' '.$addr);
                $more = count($trace['shares_port']) - 1;
                $trace['notes'][] = 'This port has no switch on it, yet it carries '.($more ? 'other addresses too' : 'one other address').': '.$who
                    .($more ? ' and '.$more.' more' : '').'. So this device reaches the network through or beside '
                    .($more ? 'them' : 'that one').': a pass-through port, a small unmanaged switch, or a box attached to it. Go to that device to find this one.';
            }

            // Walk upward, toward the gateway. Every switch at a site sees the address on
            // its link to the access switch, the ones below it as well as the ones above,
            // so "sees it on a link to the path" does not say which way is up. The way up
            // is the way the gateway lies.
            $up = $gw ? $this->wayUp($access->device_id, $gw->device_id, $site, $links) : null;
            if ($up !== null) {
                $below = $access->device_name;
                foreach ($up['switches'] as $id) {
                    $row = $here->firstWhere('device_id', $id);
                    $trace['hops'][] = $row
                        ? $this->hop('transit', $row, 'Carries it up from '.$this->shortName($below).' toward the gateway.')
                        : $this->deviceHop('transit', $siteDevices[$id], null, 'On the way up from '.$this->shortName($below).' to the gateway. It has not reported this address itself.');
                    $placed[$id] = true;
                    $below = $siteDevices[$id]->name ?? $below;
                }
                $gatewayVia = ' It connects to '.$this->shortName($below).($up['port'] ? ' port '.$up['port'] : '').'.';
            } elseif ($here->count() > 1) {
                $trace['notes'][] = 'Other switches see this address too, but Nodus cannot tell which of them lies between it and the gateway, so they are listed below and not drawn as the path.';
            }
        } elseif ($here->isNotEmpty()) {
            $trace['notes'][] = 'No access port found. The address is only seen on links between switches, so the device sits behind a switch Nodus does not poll, or on a port not polled yet.';
        } else {
            $trace['notes'][] = 'No switch has learned this address.';
        }

        foreach ($here as $r) {
            if (! isset($placed[$r->device_id])) {
                $far = $links['switch'][$port($r)] ?? null;
                $trace['also_seen'][] = $this->hop('seen', $r, $far ? 'On the link to '.$this->shortName($far->remote_sysname) : 'Port with no known far end');
            }
        }

        // The gateway: the device whose ARP table answers for this address.
        if ($gw) {
            $hopIndex = array_search($gw->device_id, array_column($trace['hops'], 'device_id'), true);
            if ($hopIndex !== false) {
                $trace['hops'][$hopIndex]['note'] .= ' It is also the gateway for '.$gw->ip.'.';
            } else {
                $trace['hops'][] = [
                    'role' => 'gateway',
                    'device_id' => $gw->device_id,
                    'device_name' => $gw->device_name,
                    'device_role' => $gw->device_role,
                    // EdgeConnect reports "lan0,Data", and sometimes only ",Data".
                    'port' => trim((string) $gw->interface, ', ') ?: null,
                    'vlan' => null,
                    'last_seen' => $this->iso($gw->last_seen_at),
                    'present' => true,
                    'note' => 'Gateway. Its ARP table answers for '.$gw->ip.'.'.$gatewayVia,
                ];
            }
        } elseif ($trace['hops']) {
            $trace['notes'][] = 'No gateway has this address in its ARP table, so its IP is not known.';
        }

        if ($trace['state'] === 'last_seen') {
            $trace['notes'][] = 'The switch no longer lists this address. This is where it was last seen, not proof of where it is now.';
        }

        return $trace;
    }

    /** A managed device: the chain of links from it up to the site's edge. */
    private function traceDevice(Device $device): array
    {
        $device->loadMissing('site:id,name');
        $trace = [
            'target' => ['kind' => 'device', 'mac' => null, 'vendor' => $device->vendor, 'ips' => array_values(array_filter([$device->ip_address])), 'name' => $device->name],
            'site' => ['id' => $device->site_id, 'name' => $device->site?->name],
            // A path drawn from LLDP says how the device is wired. It says nothing about
            // whether the device is up, so no "there now" is claimed for it.
            'state' => 'path',
            'hops' => [],
            'also_seen' => [],
            'other_sites' => [],
            'notes' => [],
        ];

        $siteDevices = Device::where('site_id', $device->site_id)->get(['id', 'name', 'role'])->keyBy('id');
        $rows = DB::table('lldp_neighbors')
            ->whereIn('device_id', $siteDevices->keys())
            ->whereNull('absent_since')
            ->whereNotNull('remote_device_id')
            ->get(['device_id', 'local_port', 'remote_device_id', 'remote_port']);

        // Each link once per direction: what the port is called on either end.
        $edges = [];
        foreach ($rows as $r) {
            if (! $siteDevices->has($r->remote_device_id)) {
                continue;
            }
            $edges[$r->device_id][$r->remote_device_id] ??= ['out' => $r->local_port, 'in' => $r->remote_port];
            $edges[$r->remote_device_id][$r->device_id] ??= ['out' => $r->remote_port, 'in' => $r->local_port];
        }

        $start = $this->deviceHop('device', $device, null, 'The device you asked about.');
        if (in_array($device->role, self::EDGE_ROLES, true)) {
            $start['note'] = 'This is the site edge. It is the way out to the WAN.';
            $trace['hops'][] = $start;

            return $trace;
        }

        // Shortest way to an edge device, link by link.
        $from = [$device->id => null];
        $queue = [$device->id];
        $goal = null;
        while ($queue && $goal === null) {
            $at = array_shift($queue);
            foreach (array_keys($edges[$at] ?? []) as $next) {
                if (array_key_exists($next, $from)) {
                    continue;
                }
                $from[$next] = $at;
                if (in_array($siteDevices[$next]->role, self::EDGE_ROLES, true)) {
                    $goal = $next;
                    break;
                }
                $queue[] = $next;
            }
        }

        if ($goal === null) {
            $trace['hops'][] = $start;
            $trace['notes'][] = ! empty($edges[$device->id])
                ? 'LLDP shows its neighbours, but no chain of links reaches a site edge device.'
                : 'No LLDP link is recorded for this device, so its path cannot be drawn.';

            return $trace;
        }

        $path = [];
        for ($at = $goal; $at !== null; $at = $from[$at]) {
            array_unshift($path, $at);
        }
        foreach ($path as $i => $id) {
            $nextId = $path[$i + 1] ?? null;
            $link = $nextId ? $edges[$id][$nextId] : null;
            $hop = $this->deviceHop($i === 0 ? 'device' : ($nextId ? 'transit' : 'edge'), $siteDevices[$id], $link['out'] ?? null, match (true) {
                $i === 0 => 'The device you asked about.',
                $nextId === null => 'Site edge. The way out to the WAN.',
                default => 'Passes through here.',
            });
            if ($nextId) {
                $hop['note'] .= ' Uplink to '.$siteDevices[$nextId]->name.($link['in'] ? ' port '.$link['in'] : '').'.';
            }
            $trace['hops'][] = $hop;
        }

        return $trace;
    }

    /**
     * LLDP on the given switches, split in two: ports with a switch on the far end,
     * and ports with an endpoint that names itself (phone, access point).
     *
     * @return array{switch: array<string, object>, endpoint: array<string, object>}
     */
    /**
     * The switches between an access switch and the gateway, nearest first, and the
     * port on the last of them that the gateway hangs off. Null when it cannot be told.
     *
     * Two sources, in order: the chain of LLDP links to the gateway device; and, where
     * the gateway does not speak LLDP (EdgeConnect), the port each switch has learned
     * the gateway's own address on, followed switch by switch.
     *
     * @return array{switches: list<int>, port: ?string}|null
     */
    private function wayUp(int $accessId, int $gatewayId, ?int $site, array $links): ?array
    {
        $next = []; // device id => [far device id => local port]
        foreach ($links['switch'] as $key => $l) {
            if ($l->remote_device_id) {
                $next[(int) explode('|', $key)[0]][$l->remote_device_id] ??= $l->local_port;
            }
        }

        // 1. LLDP: shortest chain of links from the access switch to the gateway.
        $from = [$accessId => null];
        $queue = [$accessId];
        while ($queue) {
            $at = array_shift($queue);
            if ($at === $gatewayId) {
                $path = [];
                for ($d = $from[$at]; $d !== null; $d = $from[$d]) {
                    array_unshift($path, $d);
                }
                $last = end($path) ?: $accessId;

                return ['switches' => array_slice($path, 1), 'port' => $next[$last][$gatewayId] ?? null];
            }
            foreach (array_keys($next[$at] ?? []) as $far) {
                if (! array_key_exists($far, $from)) {
                    $from[$far] = $at;
                    $queue[] = $far;
                }
            }
        }

        // 2. The gateway's own MAC: each switch learns it on its port toward the gateway.
        $ips = DB::table('interface_addresses')->where('device_id', $gatewayId)->pluck('ip')
            ->push(DB::table('devices')->where('id', $gatewayId)->value('ip_address'))->filter()->unique();
        $macs = DB::table('arp_entries')->where('site_id', $site)->whereIn('ip', $ips)->pluck('mac')->unique();
        if ($macs->isEmpty()) {
            return null;
        }
        $learned = []; // device id => port the gateway is learned on
        DB::table('mac_addresses')
            ->join('devices', 'devices.id', '=', 'mac_addresses.device_id')
            ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'mac_addresses.device_interface_id')
            ->where('devices.site_id', $site)->whereIn('mac_addresses.mac', $macs)->whereNull('mac_addresses.absent_since')
            ->orderByDesc('mac_addresses.last_seen_at')
            ->get(['mac_addresses.device_id', 'device_interfaces.if_name'])
            ->each(function ($m) use (&$learned) {
                if ($m->if_name) {
                    $learned[$m->device_id] ??= $m->if_name;
                }
            });

        $switches = [];
        $seen = [$accessId => true];
        for ($at = $accessId; ; ) {
            $port = $learned[$at] ?? null;
            if ($port === null) {
                return null; // this switch has not learned the gateway: direction unknown
            }
            $far = $links['switch'][$this->portKey($at, $port)]->remote_device_id ?? null;
            if (! $far) {
                return ['switches' => $switches, 'port' => $port]; // the gateway is on this port
            }
            if (isset($seen[$far])) {
                return null; // a loop in the data; do not draw it
            }
            $seen[$far] = true;
            $switches[] = $at = $far;
        }
    }

    private function links(Collection $deviceIds): array
    {
        $out = ['switch' => [], 'endpoint' => []];
        if ($deviceIds->isEmpty()) {
            return $out;
        }
        $rows = DB::table('lldp_neighbors')
            ->whereIn('device_id', $deviceIds->unique())
            ->whereNull('absent_since')
            ->get(['device_id', 'local_port', 'remote_sysname', 'remote_device_id', 'neighbor_type', 'endpoint_model', 'extension']);

        // LLDP does not always link a neighbour to its device record. Where it gives only
        // a name, match that name against the devices of the same sites: exact, no guessing.
        $byName = [];
        $sites = DB::table('devices')->whereIn('id', $deviceIds->unique())->pluck('site_id')->filter()->unique();
        foreach (DB::table('devices')->whereIn('site_id', $sites)->get(['id', 'name', 'snmp_hostname']) as $d) {
            foreach ([$d->name, $d->snmp_hostname] as $name) {
                if ($name) {
                    $byName[strtolower($this->shortName($name))] = $d->id;
                }
            }
        }

        foreach ($rows as $r) {
            $kind = ($r->neighbor_type === 'switch' || $r->remote_device_id) ? 'switch' : 'endpoint';
            if ($kind === 'switch' && ! $r->remote_device_id && $r->remote_sysname) {
                $r->remote_device_id = $byName[strtolower($this->shortName($r->remote_sysname))] ?? null;
            }
            $out[$kind][$this->portKey($r->device_id, $r->local_port)] = $r;
        }

        return $out;
    }

    /** "ge-0/1/0.0" and "ge-0/1/0" are one port. */
    /**
     * The other addresses the same access port has learned. On a port with no switch,
     * more than one address means something is plugged in behind or beside the first:
     * the lead a person on site needs to find a device that hangs off another.
     *
     * @return list<array{mac: string, vendor: ?string, name: ?string, ips: list<string>, last_seen: ?string, present: bool}>
     */
    private function sharesPort(object $access, string $mac, ?int $site): array
    {
        if ($access->device_interface_id === null) {
            return [];
        }
        $others = DB::table('mac_addresses')
            ->where('device_id', $access->device_id)
            ->where('device_interface_id', $access->device_interface_id)
            ->where('mac', '!=', $mac)
            ->where('last_seen_at', '>=', now()->subDays(EndpointWatch::FRESH_DAYS))
            // What is there now first, then the most recent.
            ->orderByRaw('absent_since is null desc')->orderByDesc('last_seen_at')
            ->limit(self::SHARED_PORT_CAP)
            ->get(['mac', 'oui_vendor', 'last_seen_at', 'absent_since'])->unique('mac')->values();
        if ($others->isEmpty()) {
            return [];
        }
        $macs = $others->pluck('mac')->all();
        $ips = DB::table('arp_entries')->whereIn('mac', $macs)->where('site_id', $site)
            ->orderByDesc('last_seen_at')->get(['mac', 'ip'])->groupBy('mac');
        $names = \App\Models\EndpointVerdict::whereIn('mac', $macs)
            ->where('scope_site_id', \App\Models\EndpointVerdict::EVERYWHERE)->whereNotNull('label')->pluck('label', 'mac');

        return $others->map(fn ($o) => [
            'mac' => $o->mac,
            'vendor' => $o->oui_vendor,
            'name' => $names[$o->mac] ?? null,
            'ips' => ($ips[$o->mac] ?? collect())->pluck('ip')->unique()->take(2)->values()->all(),
            'last_seen' => $this->iso($o->last_seen_at),
            'present' => $o->absent_since === null,
        ])->all();
    }

    private function portKey(int $deviceId, ?string $name): string
    {
        return $deviceId.'|'.preg_replace('/\.0$/', '', strtolower(trim((string) $name)));
    }

    private function hop(string $role, object $row, string $note): array
    {
        return [
            'role' => $role,
            'device_id' => $row->device_id,
            'device_name' => $row->device_name,
            'device_role' => $row->device_role,
            'port' => $row->if_name,
            'vlan' => $row->vlan !== '' ? $row->vlan : null,
            'last_seen' => $this->iso($row->last_seen_at),
            'present' => $row->absent_since === null,
            'note' => $note,
        ];
    }

    private function deviceHop(string $role, object $device, ?string $port, string $note): array
    {
        return [
            'role' => $role,
            'device_id' => $device->id,
            'device_name' => $device->name,
            'device_role' => $device->role,
            'port' => $port,
            'vlan' => null,
            'last_seen' => null,
            'present' => true,
            'note' => $note,
        ];
    }

    private function shortName(?string $sysname): string
    {
        return $sysname ? explode('.', $sysname)[0] : 'another switch';
    }

    private function iso(mixed $at): ?string
    {
        return $at ? CarbonImmutable::parse($at, 'UTC')->toIso8601String() : null;
    }
}
