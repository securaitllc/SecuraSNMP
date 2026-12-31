<?php

namespace App\Services;

use App\Models\ArpEntry;
use App\Models\EndpointBaseline;
use App\Models\EndpointVerdict;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Finds endpoints on the network that nobody has said are ours.
 *
 * The sensor is the switch forwarding tables the MAC poller already stores: every
 * address a switch has learned, the port and the VLAN. What was missing is the other
 * half, a list of what belongs. Nobody keeps one, so it is built by baselining: an
 * operator accepts what is on a site today, and every address that turns up afterwards
 * is a new arrival to judge.
 *
 * Three kinds of address are deliberately not judged, and are reported as such rather
 * than counted as fine:
 *
 *  - Guest VLANs. Strangers are expected there.
 *  - Private (randomised) addresses behind an access point. A phone on Wi-Fi invents a
 *    new MAC per network and can rotate it, so it can be neither recognised nor
 *    baselined.
 *  - Anything no switch holds any more. It has left the network.
 *
 * Every one of those exemptions is something a person plugging in a device would like
 * to fall under, so none of them may rest on what the device itself controls:
 *
 *  - "Behind an access point" needs three things: the switch names an access point or
 *    switch on that port over LLDP, that neighbour's own address has been accepted as
 *    known at the site, AND the switch has learned that address on that same port. LLDP alone is only what the neighbour says about itself, so
 *    a device announcing itself as an access point earns nothing until an operator has
 *    accepted it. It never comes from how many addresses the port carries either: a
 *    hub with a few made-up addresses would otherwise hide itself. Such a port is
 *    reported as crowded, or as an unconfirmed access point, and everything on it is
 *    judged.
 *
 * What this cannot catch is a device that copies the address of one already accepted.
 * That is the limit of any list of addresses, and it is what 802.1X is for.
 *  - The guest exemption holds only if the address is on guest VLANs and nowhere else.
 *    One sighting on a corporate VLAN and it is judged.
 */
class EndpointWatch
{
    /** An address no switch has seen for this long has left the network. */
    public const FRESH_DAYS = 7;

    /**
     * The most addresses an access port carries: a handset, the PC behind it, a dock.
     * More than that with no LLDP neighbour means a hub or an unmanaged switch.
     */
    public const ACCESS_PORT_MAX = 4;

    public const CAP = 1000;

    /** LLDP neighbour types that make a port a shared one by design. */
    private const INFRASTRUCTURE = ['ap', 'switch', 'router'];

    /** "device id|port" => LLDP system names announced there; filled by infrastructurePorts(). */
    private array $neighbourNames = [];

    /** Ports that face another switch or router: "device id|port" => true. */
    private array $uplinks = [];

    /** Statuses in the order they are listed, the ones needing a person first. */
    private const ORDER = ['unauthorized' => 0, 'new' => 1, 'unreviewed' => 2, 'private' => 3, 'guest' => 4, 'known' => 5];

    /**
     * Devices marked unauthorized that no switch holds right now. The survey lists only
     * what is connected, so a device that talks in bursts, or one that was unplugged
     * after it was flagged, would drop out of sight exactly when someone goes looking.
     * These rows say where it was last, and that it is not there now.
     *
     * @param  list<array<string, mixed>>  $listed  the survey rows already shown
     * @return list<array<string, mixed>>
     */
    public function silentUnauthorized(?int $siteId, array $listed): array
    {
        $shown = [];
        foreach ($listed as $r) {
            $shown[$r['mac']] = true;
        }
        $verdicts = EndpointVerdict::query()->where('verdict', EndpointVerdict::UNAUTHORIZED)
            ->get(['mac', 'scope_site_id', 'label', 'note'])->reject(fn ($v) => isset($shown[$v->mac]))->keyBy('mac');
        if ($verdicts->isEmpty()) {
            return [];
        }

        $rows = [];
        DB::table('mac_addresses')
            ->join('devices', 'devices.id', '=', 'mac_addresses.device_id')
            ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'mac_addresses.device_interface_id')
            ->whereIn('mac_addresses.mac', $verdicts->keys()->all())
            ->whereNotNull('devices.site_id')
            ->when($siteId !== null, fn ($q) => $q->where('devices.site_id', $siteId))
            // The latest sighting on a port with the fewest other addresses is the best
            // guess at where it sat; the survey's uplink reasoning needs live rows.
            ->orderByDesc('mac_addresses.last_seen_at')
            ->get([
                'mac_addresses.mac', 'mac_addresses.vlan', 'mac_addresses.oui_vendor', 'mac_addresses.device_id',
                'mac_addresses.first_seen_at', 'mac_addresses.last_seen_at',
                'devices.site_id', 'devices.name as device_name', 'device_interfaces.if_name as interface_name',
            ])
            ->each(function ($s) use (&$rows, $verdicts) {
                $key = $s->site_id.'|'.$s->mac;
                if (isset($rows[$key])) {
                    $rows[$key]['first_seen_at'] = min($rows[$key]['first_seen_at'], Carbon::parse($s->first_seen_at)->toIso8601String());

                    return;
                }
                $v = $verdicts[$s->mac];
                if ((int) $v->scope_site_id !== EndpointVerdict::EVERYWHERE && (int) $v->scope_site_id !== (int) $s->site_id) {
                    return;
                }
                $rows[$key] = [
                    'mac' => $s->mac, 'site_id' => (int) $s->site_id, 'vlan' => (string) $s->vlan, 'vendor' => $s->oui_vendor,
                    'device_id' => (int) $s->device_id, 'device_name' => $s->device_name, 'interface_name' => $s->interface_name,
                    'attachment' => 'wired', 'neighbour_name' => null,
                    'private_address' => self::isPrivateAddress($s->mac),
                    'status' => 'unauthorized', 'label' => $v->label, 'note' => $v->note, 'managed' => false,
                    'connected' => false,
                    'first_seen_at' => Carbon::parse($s->first_seen_at)->toIso8601String(),
                    'last_seen_at' => Carbon::parse($s->last_seen_at)->toIso8601String(),
                ];
            });

        return array_values($rows);
    }

    /**
     * Every endpoint currently on the network, one row per site and address.
     *
     * @return array{rows: list<array<string,mixed>>, sites: array<int,array<string,mixed>>}
     */
    public function survey(?int $siteId = null, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $cut = $now->copy()->subDays(self::FRESH_DAYS);

        $sightings = DB::table('mac_addresses')
            ->join('devices', 'devices.id', '=', 'mac_addresses.device_id')
            ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'mac_addresses.device_interface_id')
            ->whereNotNull('devices.site_id')
            ->where('mac_addresses.last_seen_at', '>=', $cut)
            // Only what a switch still holds. A departed address must neither be
            // listed nor make a port look busier than it is.
            ->whereNull('mac_addresses.absent_since')
            // Every site is read even when one is asked for: an address heard over an
            // uplink is only recognised as such by finding where it really sits.
            ->orderBy('mac_addresses.id')
            ->get([
                'mac_addresses.mac', 'mac_addresses.vlan', 'mac_addresses.oui_vendor',
                'mac_addresses.device_id', 'mac_addresses.device_interface_id',
                'mac_addresses.first_seen_at', 'mac_addresses.last_seen_at',
                'devices.site_id', 'devices.name as device_name',
                'device_interfaces.if_name as interface_name',
            ]);

        $perPort = [];
        foreach ($sightings as $s) {
            if ($s->device_interface_id !== null) {
                $perPort[$s->device_interface_id][$s->mac] = true;
            }
        }

        $this->neighbourNames = [];
        $this->uplinks = [];
        $infrastructure = $this->infrastructurePorts($sightings->pluck('device_id')->unique()->all());

        // One endpoint per site and address. The sighting on the least-shared port is
        // where it is attached; first and last seen, and the VLANs, span every sighting.
        $endpoints = [];
        foreach ($sightings as $s) {
            $key = $s->site_id.'|'.$s->mac;
            $load = $s->device_interface_id === null ? PHP_INT_MAX : count($perPort[$s->device_interface_id]);
            $e = $endpoints[$key] ?? null;
            $vlans = ($e['vlans'] ?? []) + [strtolower((string) $s->vlan) => true];
            $onUplink = isset($this->uplinks[$s->device_id.'|'.self::portKey($s->interface_name)]);
            // Heard only over uplinks at this site, so far: one sighting on any other
            // port means it is plugged in here.
            $uplinkOnly = ($e['uplink'] ?? true) && $onUplink;

            // A port of its own beats an uplink whatever the load; then the least-shared.
            if ($e === null || ($e['on_uplink'] && ! $onUplink) || ($e['on_uplink'] === $onUplink && $load < $e['port_load'])) {
                $endpoints[$key] = [
                    'mac' => $s->mac, 'site_id' => (int) $s->site_id, 'vlan' => (string) $s->vlan,
                    'vendor' => $s->oui_vendor, 'device_id' => (int) $s->device_id,
                    'device_name' => $s->device_name, 'interface_name' => $s->interface_name,
                    'port_load' => $load,
                    'on_uplink' => $onUplink,
                    'on_port' => $s->device_interface_id === null ? [] : $perPort[$s->device_interface_id],
                    // The addresses of the access points or switches LLDP names on this port.
                    'neighbours' => $infrastructure[$s->device_id.'|'.self::portKey($s->interface_name)] ?? null,
                    // What the neighbour calls itself over LLDP. Shown, never trusted.
                    'neighbour_name' => implode(', ', array_unique($this->neighbourNames[$s->device_id.'|'.self::portKey($s->interface_name)] ?? [])) ?: null,
                    'first_seen_at' => $e ? min($e['first_seen_at'], $s->first_seen_at) : $s->first_seen_at,
                    'last_seen_at' => $e ? max($e['last_seen_at'], $s->last_seen_at) : $s->last_seen_at,
                ];
            } else {
                $endpoints[$key]['first_seen_at'] = min($e['first_seen_at'], $s->first_seen_at);
                $endpoints[$key]['last_seen_at'] = max($e['last_seen_at'], $s->last_seen_at);
            }
            $endpoints[$key]['vlans'] = $vlans;
            $endpoints[$key]['uplink'] = $uplinkOnly;
        }

        // Sites that share a LAN each hear the other's devices over the uplink between
        // them. An address is listed once, where it is plugged in: a site that only
        // hears it through a switch-to-switch link drops it when another site holds it
        // on a port that is not one. Heard only over uplinks everywhere, it stays at
        // the site with the least-shared port. Two sites that both hold it on their own
        // ports keep both rows: that is a moved or a copied address, and worth seeing.
        $bySite = [];
        foreach ($endpoints as $key => $e) {
            $bySite[$e['mac']][] = $key;
        }
        foreach ($bySite as $keys) {
            if (count($keys) < 2) {
                continue;
            }
            $direct = array_filter($keys, fn ($k) => ! $endpoints[$k]['uplink']);
            if ($direct !== []) {
                $drop = array_diff($keys, $direct);
            } else {
                $least = min(array_map(fn ($k) => $endpoints[$k]['port_load'], $keys));
                $drop = array_filter($keys, fn ($k) => $endpoints[$k]['port_load'] > $least);
            }
            // What the dropped sightings saw still counts: a guest-only device that
            // another site hears on a company VLAN is not guest-only.
            foreach (array_diff($keys, $drop) as $keep) {
                foreach ($drop as $k) {
                    $endpoints[$keep]['vlans'] += $endpoints[$k]['vlans'];
                    $endpoints[$keep]['first_seen_at'] = min($endpoints[$keep]['first_seen_at'], $endpoints[$k]['first_seen_at']);
                    $endpoints[$keep]['last_seen_at'] = max($endpoints[$keep]['last_seen_at'], $endpoints[$k]['last_seen_at']);
                }
            }
            foreach ($drop as $k) {
                unset($endpoints[$k]);
            }
        }
        if ($siteId !== null) {
            $endpoints = array_filter($endpoints, fn ($e) => $e['site_id'] === $siteId);
        }

        $verdicts = [];
        foreach (EndpointVerdict::query()->get(['mac', 'scope_site_id', 'verdict', 'label', 'note']) as $v) {
            $verdicts[$v->mac][(int) $v->scope_site_id] = $v;
        }
        $baselines = EndpointBaseline::query()->get(['site_id', 'baselined_at', 'endpoints'])->keyBy('site_id');
        $ignored = config('endpoints.ignore_vlans', []);
        $personal = config('endpoints.personal_vlans', []);
        $managed = $this->managedAddresses($siteId, $cut);

        $rows = [];
        $sites = [];
        foreach ($endpoints as $e) {
            // A person's verdict holds everywhere; a baseline's only at its own site.
            $verdict = $verdicts[$e['mac']][EndpointVerdict::EVERYWHERE] ?? $verdicts[$e['mac']][$e['site_id']] ?? null;
            $private = self::isPrivateAddress($e['mac']);
            $knownAt = fn (string $mac) => (($verdicts[$mac][EndpointVerdict::EVERYWHERE] ?? $verdicts[$mac][$e['site_id']] ?? null)?->verdict) === EndpointVerdict::KNOWN;
            // The neighbour's own address is not "behind" itself, so an access point
            // is never set aside on its own word.
            // Every neighbour named on the port must be accepted AND be an address the
            // switch has itself learned on that port. Announcing the address of an
            // access point that sits on another port earns nothing.
            $accepted = $e['neighbours'] !== null && $e['neighbours'] !== []
                && ! in_array($e['mac'], $e['neighbours'], true)
                && array_filter($e['neighbours'], fn ($mac) => ! $knownAt($mac) || ! isset($e['on_port'][$mac])) === [];
            $attachment = match (true) {
                $accepted => 'shared',
                $e['neighbours'] !== null => 'unconfirmed',
                $e['port_load'] > self::ACCESS_PORT_MAX => 'crowded',
                default => 'wired',
            };
            $guestOnly = $ignored !== [] && array_diff(array_keys($e['vlans']), $ignored) === [];
            // A made-up address that only ever appears on the personal-devices Wi-Fi, and
            // reaches the switch through something else (an access point, a trunk). One
            // plugged straight into a port of its own is a wired device, not a phone on
            // Wi-Fi, and is judged like any other.
            $personalOnly = $private && $personal !== [] && $attachment !== 'wired'
                && array_diff(array_keys($e['vlans']), $personal, $ignored) === [];
            $device = $managed["{$e['site_id']}|{$e['mac']}"] ?? null;

            $status = match (true) {
                $verdict?->verdict === EndpointVerdict::UNAUTHORIZED => 'unauthorized',
                $verdict?->verdict === EndpointVerdict::KNOWN => 'known',
                // One of the switches, firewalls or appliances Nodus itself polls.
                $device !== null => 'known',
                $guestOnly => 'guest',
                $private && $attachment === 'shared' => 'private',
                $personalOnly => 'private',
                $baselines->has($e['site_id']) => 'new',
                default => 'unreviewed',
            };

            $rows[] = [
                'mac' => $e['mac'], 'site_id' => $e['site_id'], 'vlan' => $e['vlan'], 'vendor' => $e['vendor'],
                'device_id' => $e['device_id'], 'device_name' => $e['device_name'],
                'interface_name' => $e['interface_name'],
                'attachment' => $attachment,
                'neighbour_name' => $e['neighbour_name'],
                'private_address' => $private,
                'status' => $status,
                'label' => $verdict?->label ?? $device, 'note' => $verdict?->note,
                'managed' => $device !== null && $verdict === null,
                // The store keeps UTC without a zone; say so, or the browser reads it as local.
                'first_seen_at' => Carbon::parse($e['first_seen_at'])->toIso8601String(),
                'last_seen_at' => Carbon::parse($e['last_seen_at'])->toIso8601String(),
            ];

            $sites[$e['site_id']] ??= ['site_id' => $e['site_id'], 'unauthorized' => 0, 'new' => 0, 'unreviewed' => 0, 'private' => 0, 'guest' => 0, 'known' => 0];
            $sites[$e['site_id']][$status]++;
        }

        foreach ($sites as $id => &$s) {
            $s['baselined_at'] = $baselines->get($id)?->baselined_at;
        }
        unset($s);

        usort($rows, fn ($a, $b) => [self::ORDER[$a['status']], $b['first_seen_at']] <=> [self::ORDER[$b['status']], $a['first_seen_at']]);

        return ['rows' => $rows, 'sites' => $sites];
    }

    /**
     * Ports where the switch names an access point, switch or router as its neighbour:
     * "device id|port" => the addresses those neighbours announce. A neighbour that
     * announces no address can never be accepted, so its port is never trusted.
     */
    private function infrastructurePorts(array $deviceIds): array
    {
        // A port is an uplink only when both ends say so: this switch names a managed
        // device on the port, and that device's own table names this switch back. The
        // second half is read from our own gear, so a box that merely announces itself
        // as a switch earns nothing.
        // When one switch names the same far device on several ports, only the ports
        // the far device names back by port count: a desk port announcing the name of
        // a switch that really is linked elsewhere must not pass as that link.
        $linked = [];
        $claims = [];
        DB::table('lldp_neighbors')->whereNull('absent_since')->whereNotNull('remote_device_id')
            // A switch never links to itself: a desk port announcing its own switch's name proves nothing.
            ->whereColumn('remote_device_id', '!=', 'device_id')
            ->get(['device_id', 'remote_device_id', 'local_port', 'remote_port'])
            ->each(function ($n) use (&$linked, &$claims) {
                $linked[$n->device_id.'>'.$n->remote_device_id][self::portKey($n->remote_port)] = true;
                $claims[$n->device_id.'>'.$n->remote_device_id][self::portKey($n->local_port)] = true;
            });

        $ports = [];
        foreach (array_chunk($deviceIds, 500) as $chunk) {
            DB::table('lldp_neighbors')
                ->whereIn('device_id', $chunk)
                ->whereIn('neighbor_type', self::INFRASTRUCTURE)
                ->whereNull('absent_since')
                ->whereNotNull('local_port')
                ->get(['device_id', 'local_port', 'remote_mac', 'remote_sysname', 'neighbor_type', 'remote_device_id'])
                ->each(function ($n) use (&$ports, $linked, $claims) {
                    $key = $n->device_id.'|'.self::portKey($n->local_port);
                    $back = $n->remote_device_id === null ? null : ($linked[$n->remote_device_id.'>'.$n->device_id] ?? null);
                    $sole = $n->remote_device_id !== null && count($claims[$n->device_id.'>'.$n->remote_device_id] ?? []) === 1;
                    // The far device may report a port description, not a port name. Only
                    // then is being the one port that names it enough; a port name that
                    // points somewhere else settles it the other way.
                    $named = $back !== null && array_filter(array_keys($back), fn ($p) => preg_match('/^[a-z]+-\d+\/\d+\/\d+$|^[a-z]{2,4}\d+$/', (string) $p)) !== [];
                    if ($n->neighbor_type !== 'ap' && $back !== null && (isset($back[self::portKey($n->local_port)]) || ($sole && ! $named))) {
                        $this->uplinks[$key] = true;
                    }
                    $ports[$key] ??= [];
                    if ($n->remote_mac) {
                        $ports[$key][] = strtoupper($n->remote_mac);
                    }
                    if ($n->remote_sysname) {
                        $this->neighbourNames[$key][] = $n->remote_sysname;
                    }
                });
        }

        return $ports;
    }

    /** ge-0/0/24 and ge-0/0/24.0 are the same port: LLDP and the FDB disagree on the unit. */
    private static function portKey(?string $name): string
    {
        return strtolower((string) preg_replace('/\.\d+$/', '', (string) $name));
    }

    /**
     * The hardware addresses of the devices Nodus manages: "site id|MAC" => device name.
     *
     * A managed device is known by definition; nobody should have to approve the
     * site's own switch or firewall. Only addresses the device itself reported over
     * its SNMP credentials count (DeviceAddressCollector). Nothing learned from the
     * wire does: an ARP entry or an LLDP announcement for a managed device's IP or
     * name is a claim anyone on the LAN can make.
     *
     * Limits, stated: a device that clones a managed device's address is not caught
     * (that needs 802.1X, as for any accepted address). And on SNMP v2c the answer is
     * only as good as the path to the device: someone who sits on that path and knows
     * the community can forge it. That same position already lets them forge every
     * other reading Nodus takes from the device, so it is accepted here; SNMPv3 on the
     * gear closes it.
     *
     * @return array<string, string>
     */
    private function managedAddresses(?int $siteId, CarbonInterface $cut): array
    {
        $out = [];
        DB::table('device_hardware_addresses')
            ->join('devices', 'devices.id', '=', 'device_hardware_addresses.device_id')
            ->whereNotNull('devices.site_id')
            ->when($siteId, fn ($q, $id) => $q->where('devices.site_id', $id))
            // Only what the device still reported recently. A device that has not
            // answered for a week no longer vouches for anything.
            ->where('device_hardware_addresses.last_seen_at', '>=', $cut)
            ->orderBy('devices.id')
            ->get(['devices.site_id', 'devices.name', 'device_hardware_addresses.mac'])
            ->each(function ($r) use (&$out) {
                $out["{$r->site_id}|{$r->mac}"] ??= $r->name;
            });

        return $out;
    }

    /** Attach the address each endpoint answers on, from the site's ARP tables. */
    public function withAddresses(array $rows): array
    {
        $ips = ArpEntry::addressesFor(array_column($rows, 'mac'));

        return array_map(fn ($r) => $r + ['ip' => $ips["{$r['mac']}|{$r['site_id']}"] ?? null], $rows);
    }

    /**
     * Accept the endpoints an operator has just reviewed on a site as known there.
     *
     * Only the addresses the operator's list actually showed ($reviewed) are accepted,
     * and only those that are still open now. Anything that appeared after the list was
     * loaded, or sat beyond what the list could show, stays open. On a site that already
     * has a baseline the new arrivals are exactly what the baseline exists to catch, so
     * they are accepted only when $acceptNew says so.
     *
     * The acceptance holds at this site only. Addresses already judged keep their
     * verdict, so an "unauthorized" is never cleared here. Guest addresses are left
     * out, and so is every private (made-up) address wherever it is plugged in: one
     * cannot be recognised again, so accepting it in bulk would only teach the list an
     * address anybody can invent. A person can still accept one by hand.
     *
     * @param  list<string>  $reviewed  the addresses on the list the operator reviewed
     */
    public function baseline(int $siteId, ?int $userId, array $reviewed, bool $acceptNew = false, ?CarbonInterface $now = null): int
    {
        $now ??= now();
        $statuses = EndpointBaseline::where('site_id', $siteId)->exists() && ! $acceptNew
            ? ['unreviewed']
            : ['unreviewed', 'new'];
        $reviewed = array_flip(array_map('strtoupper', $reviewed));

        $accept = array_filter(
            $this->survey($siteId, $now)['rows'],
            fn ($r) => in_array($r['status'], $statuses, true)
                && ! $r['private_address']
                && isset($reviewed[$r['mac']]),
        );

        DB::transaction(function () use ($accept, $siteId, $userId, $now) {
            foreach ($accept as $r) {
                EndpointVerdict::firstOrCreate(
                    ['mac' => $r['mac'], 'scope_site_id' => $siteId],
                    ['verdict' => EndpointVerdict::KNOWN, 'user_id' => $userId],
                );
            }
            EndpointBaseline::updateOrCreate(['site_id' => $siteId], [
                'user_id' => $userId, 'endpoints' => count($accept), 'baselined_at' => $now,
            ]);
        });

        return count($accept);
    }

    /** A locally administered address: made up by the device, not assigned by a maker. */
    public static function isPrivateAddress(string $mac): bool
    {
        return (hexdec(substr($mac, 0, 2)) & 0x02) === 0x02;
    }
}
