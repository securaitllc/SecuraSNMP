<?php

namespace App\Services;

use App\Models\ArpEntry;
use App\Models\InterfaceAddress;
use App\Models\MacAddress;
use App\Support\NetworkInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Endpoints on a site LAN that hold an address from a network that is not the site's.
 *
 * A gateway ARP table records the address a device announces, whoever handed it out.
 * So an address from somebody else's network, seen on our LAN, is evidence of where
 * that device has been or what it is doing:
 *
 *  - 'hotspot': the device answers as the gateway of a connection-sharing range (the
 *    .1 of an iPhone, Android, Windows or macOS hotspot range). It is sharing a
 *    connection onto the LAN: a second, unfiltered way in and out of the network.
 *  - 'served': several devices at one site hold addresses from the same sharing range.
 *    Something on site is handing those addresses out.
 *  - 'carried': the device also holds a proper site address. It brought the other one
 *    with it from a network it was on before (a phone that was tethered announces its
 *    old address as it joins). Not an intrusion by itself; it does say the device
 *    moves between this network and one nobody here controls.
 *  - 'stray': an address that is not the site's, and no site address beside it. A
 *    hand-set address, or one served by something other than the site's DHCP.
 *  - 'unlearned': as stray or carried, but no site switch has learned the device.
 *    Usually the carrier's modem heard on a gateway port not labelled as WAN.
 *  - 'other_site': the address belongs to a subnet of another of our sites. Usually
 *    a tablet or laptop that moved. Both of these are kept and returned, never
 *    dropped; the page folds them away by default.
 *
 * What "the site's" means is taken from the subnets configured on the site's own
 * devices. That knowledge can be incomplete (a LAN on a device Nodus does not poll),
 * and calling a whole LAN foreign would be worse than saying nothing, so:
 *
 *  - a site where more than a quarter of the addresses would be foreign is not judged
 *    for plain 'stray' addresses, and is reported as not judged;
 *  - a sharing range is the site's own only when a named LAN interface of a site
 *    device is configured in it. A site that really uses 192.168.2.0/24 on gear Nodus
 *    does not poll will be reported, and there is no way to quiet that from the page:
 *    a "known" verdict says whose the device is, not that it may share a connection.
 *    The number of devices in the range never clears a finding either, because anyone
 *    on the LAN can raise it.
 */
class ForeignAddresses
{
    public const FRESH_DAYS = 7;

    /** Above this share of foreign addresses, the site's subnets are not known well enough. */
    private const UNJUDGED_SHARE = 0.25;

    /** Ranges that connection sharing hands out by default: [network, prefix, who]. */
    private const SHARING = [
        ['172.20.10.0', 28, 'iPhone Personal Hotspot'],
        ['192.168.43.0', 24, 'Android hotspot'],
        ['192.168.137.0', 24, 'Windows Mobile Hotspot or Internet Connection Sharing'],
        ['192.168.2.0', 24, 'macOS Internet Sharing'],
        ['10.42.0.0', 24, 'Linux connection sharing'],
    ];

    /** Out-of-band management ports: me0, vme, fxp0, em0, mgmt0, bme0. */
    private const MANAGEMENT_PORT = '/^(me|vme|fxp|em|bme|mgmt|management)[\d\/.:-]*$/i';

    private const ORDER = ['hotspot' => 0, 'served' => 1, 'stray' => 2, 'carried' => 3, 'unlearned' => 4, 'other_site' => 5];

    /**
     * @return array{rows: list<array<string,mixed>>, sites_not_judged: list<int>, left_out: array{other_site: int, not_on_switch: int}}
     */
    public function find(?int $siteId = null, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $cut = $now->copy()->subDays(self::FRESH_DAYS);

        $subnets = []; // site id => list of [network, mask, on a named LAN port]
        $fleet = [];   // "network/mask" => [network, mask]: every subnet of every site
        InterfaceAddress::query()
            ->join('devices', 'devices.id', '=', 'interface_addresses.device_id')
            ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'interface_addresses.device_interface_id')
            ->whereNotNull('devices.site_id')
            ->whereNotNull('interface_addresses.prefix_len')
            ->whereBetween('interface_addresses.prefix_len', [8, 30])
            ->get(['devices.site_id', 'interface_addresses.ip', 'interface_addresses.prefix_len', 'device_interfaces.if_name'])
            ->each(function ($i) use (&$subnets, &$fleet) {
                // Only LAN-facing subnets are the site's own. A carrier hand-off or a
                // control interface must not make its range look like the LAN.
                if (Ipam::isWanInterface($i->if_name) || NetworkInterface::isControlPlane($i->if_name)) {
                    return;
                }
                if (($long = ip2long($i->ip)) !== false) {
                    $mask = -1 << (32 - (int) $i->prefix_len);
                    // A subnet clears a sharing range only when it sits on a named LAN
                    // port. One on a management port, or on an interface Nodus could
                    // not name, still counts as the site's for ordinary addresses.
                    $lan = trim((string) $i->if_name) !== '' && ! preg_match(self::MANAGEMENT_PORT, (string) $i->if_name);
                    $subnets[$i->site_id][] = [$long & $mask, $mask, $lan];
                    $fleet[($long & $mask).'/'.$mask] = [$long & $mask, $mask];
                }
            });

        $bySite = []; // site id => list of entries
        ArpEntry::query()->whereNotNull('site_id')
            ->when($siteId, fn ($q, $id) => $q->where('site_id', $id))
            ->where('last_seen_at', '>=', $cut)
            ->orderBy('id')
            ->select(['site_id', 'ip', 'mac', 'interface', 'first_seen_at', 'last_seen_at'])
            ->chunk(5000, function ($entries) use (&$bySite, $subnets, $fleet) {
                foreach ($entries as $a) {
                    // The carrier side of a gateway is somebody else's network by design.
                    if (Ipam::isIncomplete($a->mac) || ! Ipam::isPrivate($a->ip) || Ipam::isWanInterface($a->interface)) {
                        continue;
                    }
                    $long = ip2long($a->ip);
                    $own = $onLan = false;
                    foreach ($subnets[$a->site_id] ?? [] as [$network, $mask, $lan]) {
                        if (($long & $mask) === $network) {
                            $own = true;
                            $onLan = $onLan || $lan;
                        }
                    }
                    // One of our own networks, just not this site's: a tablet or laptop
                    // that came from another site and still answers with the address it
                    // had there. Ours, so not a finding.
                    $elsewhere = false;
                    if (! $own) {
                        foreach ($fleet as [$network, $mask]) {
                            if (($long & $mask) === $network) {
                                $elsewhere = true;
                                break;
                            }
                        }
                    }
                    $bySite[$a->site_id][] = [
                        'mac' => strtoupper($a->mac), 'ip' => $a->ip, 'long' => $long, 'own' => $own, 'elsewhere' => $elsewhere,
                        'sharing' => $onLan ? null : self::sharingRange($long),
                        'first_seen_at' => $a->first_seen_at, 'last_seen_at' => $a->last_seen_at,
                    ];
                }
            });

        $rows = [];
        $leftOut = ['other_site' => 0, 'not_on_switch' => 0];
        $alertSeen = []; // "site|mac" => newest sighting of an alertable finding
        $notJudged = [];
        foreach ($bySite as $site => $entries) {
            $foreign = array_filter($entries, fn ($e) => ! $e['own'] || $e['sharing'] !== null);
            if ($foreign === []) {
                continue;
            }
            $notOwn = count(array_filter($entries, fn ($e) => ! $e['own'] && ! $e['elsewhere']));
            $judged = isset($subnets[$site]) && $notOwn / count($entries) <= self::UNJUDGED_SHARE;
            if (! $judged) {
                $notJudged[] = (int) $site;
            }

            $ownOf = [];      // mac => a site address it also holds
            foreach ($entries as $e) {
                if ($e['own']) {
                    $ownOf[$e['mac']] ??= $e['ip'];
                }
            }
            $inRange = [];    // sharing range index => count of addresses at this site
            foreach ($foreign as $e) {
                if ($e['sharing'] !== null) {
                    $inRange[$e['sharing']][$e['mac']] = true;
                }
            }

            foreach ($foreign as $e) {
                // A sharing range stays one however many devices sit in it: a count is
                // something anyone on the LAN can inflate. Only a subnet configured on a
                // site device (handled above as the site's own) or a person marking the
                // device known makes it legitimate.
                $range = $e['sharing'];
                if ($range === null && ($e['own'] || ! $judged)) {
                    continue;
                }

                $kind = match (true) {
                    $range !== null && $e['long'] === ip2long(self::SHARING[$range][0]) + 1 => 'hotspot',
                    $range !== null && count($inRange[$range]) >= 3 => 'served',
                    isset($ownOf[$e['mac']]) => 'carried',
                    default => 'stray',
                };
                // An address in one of the site's subnets is only reported for sharing.
                if ($e['own'] && ! in_array($kind, ['hotspot', 'served'], true)) {
                    continue;
                }
                // Kept, as the quietest kind: the range is ours, but that alone does not
                // prove this device came from that site.
                if ($e['elsewhere'] && ! in_array($kind, ['hotspot', 'served'], true)) {
                    $kind = 'other_site';
                }
                $key = "{$site}|{$e['mac']}";
                // When this device was last seen doing something that alerts, whichever
                // row ends up shown: an old worse record must not hide a current one.
                if (in_array($kind, ['hotspot', 'served'], true) && $e['last_seen_at'] !== null
                    && (! isset($alertSeen[$key]) || $e['last_seen_at']->gt($alertSeen[$key]))) {
                    $alertSeen[$key] = $e['last_seen_at'];
                }
                // One row per device: the worst finding, and within a finding the newest sighting.
                if (isset($rows[$key])) {
                    $cmp = self::ORDER[$rows[$key]['kind']] <=> self::ORDER[$kind];
                    if ($cmp < 0 || ($cmp === 0 && $rows[$key]['last_seen_at'] >= $e['last_seen_at']?->toIso8601String())) {
                        continue;
                    }
                }
                $rows[$key] = [
                    'site_id' => (int) $site, 'mac' => $e['mac'], 'ip' => $e['ip'],
                    'site_ip' => $ownOf[$e['mac']] ?? null,
                    'kind' => $kind,
                    'range' => $range !== null ? self::SHARING[$range][2] : null,
                    'devices_in_range' => $range !== null ? count($inRange[$range]) : null,
                    'private_address' => EndpointWatch::isPrivateAddress($e['mac']),
                    'first_seen_at' => $e['first_seen_at']?->toIso8601String(),
                    'last_seen_at' => $e['last_seen_at']?->toIso8601String(),
                ];
            }
        }

        foreach ($rows as $key => $row) {
            $rows[$key]['alert_seen_at'] = isset($alertSeen[$key]) ? $alertSeen[$key]->toIso8601String() : null;
        }
        // A device no site switch has learned is not on the LAN as far as Nodus can
        // see: typically the carrier's modem, heard on a gateway port that is not
        // labelled as WAN. Sharing findings stay either way.
        // Missing switch data is not proof of anything, so these are kept too, marked.
        $rows = array_map(function ($r) use (&$leftOut) {
            if ($r['kind'] === 'other_site') {
                $leftOut['other_site']++;
            } elseif ($r['device_id'] === null && ! in_array($r['kind'], ['hotspot', 'served'], true)) {
                $leftOut['not_on_switch']++;
                $r['kind'] = 'unlearned';
            }

            return $r;
        }, $this->withPorts(array_values($rows)));
        usort($rows, fn ($a, $b) => [self::ORDER[$a['kind']], $b['last_seen_at']] <=> [self::ORDER[$b['kind']], $a['last_seen_at']]);

        return [
            'rows' => $rows, 'sites_not_judged' => $notJudged,
            'left_out' => $leftOut,
        ];
    }

    /** Index into SHARING of the range holding this address, or null. */
    private static function sharingRange(int|false $long): ?int
    {
        foreach (self::SHARING as $i => [$network, $prefix]) {
            $mask = -1 << (32 - $prefix);
            if ($long !== false && ($long & $mask) === ip2long($network)) {
                return $i;
            }
        }

        return null;
    }

    /** Where each device is plugged in, from the switch tables: maker, switch, port, VLAN. */
    private function withPorts(array $rows): array
    {
        $where = [];
        foreach (array_chunk(array_values(array_unique(array_column($rows, 'mac'))), 500) as $chunk) {
            DB::table('mac_addresses')
                ->join('devices', 'devices.id', '=', 'mac_addresses.device_id')
                ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'mac_addresses.device_interface_id')
                ->whereIn('mac_addresses.mac', $chunk)
                ->orderByDesc('mac_addresses.last_seen_at')
                ->get(['mac_addresses.mac', 'mac_addresses.vlan', 'mac_addresses.oui_vendor', 'devices.id as device_id',
                    'devices.site_id', 'devices.name as device_name', 'device_interfaces.if_name as interface_name'])
                ->each(function ($m) use (&$where) {
                    $where["{$m->site_id}|{$m->mac}"] ??= $m;
                });
        }

        return array_map(function ($r) use ($where) {
            $m = $where["{$r['site_id']}|{$r['mac']}"] ?? null;

            return $r + [
                'vendor' => $m?->oui_vendor, 'device_id' => $m?->device_id, 'device_name' => $m?->device_name,
                'interface_name' => $m?->interface_name, 'vlan' => $m?->vlan,
            ];
        }, $rows);
    }
}
