<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArpEntry extends Model
{
    protected $fillable = ['device_id', 'site_id', 'ip', 'mac', 'if_index', 'interface', 'state', 'first_seen_at', 'last_seen_at'];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    /** Addresses seen within this long of a MAC's newest sighting still count as current. */
    private const CURRENT_HOURS = 6;

    /** The most addresses weighed for one MAC at one site. */
    private const MAX_CANDIDATES = 16;

    /**
     * The address each endpoint really uses at each site: "MAC|site id" => ip.
     *
     * A gateway's ARP table can hold more than one address for a MAC, and not all of
     * them are true for this network. A phone that was tethered to a hotspot announces
     * its hotspot address (172.20.10.x) on the way in, the gateway caches it, and it
     * sits there beside the address DHCP actually leased. Taking the newest row then
     * shows whichever the poll happened to write last.
     *
     * Only current addresses compete: those seen within CURRENT_HOURS of the MAC's
     * newest sighting. An address the device held last week never wins, however
     * busy its range. Among the current ones, the one that belongs wins:
     *  1. an address inside a subnet configured on one of the site's own devices;
     *  2. else the address whose /24 holds the most fresh ARP entries at that site (a
     *     real LAN is populated, a stray address stands alone);
     *  3. else the newest.
     *
     * @param  list<string>  $macs
     * @param  list<int>|null  $siteIds  null for every site
     * @return array<string, string>
     */
    public static function addressesFor(array $macs, ?array $siteIds = null): array
    {
        $groups = []; // "mac|site" => [ip => last seen], newest first
        foreach (array_chunk(array_values(array_unique($macs)), 500) as $chunk) {
            self::query()->whereIn('mac', $chunk)->whereNotNull('site_id')
                ->when($siteIds !== null, fn ($q) => $q->whereIn('site_id', $siteIds))
                ->orderByDesc('last_seen_at')->orderByDesc('id')
                ->get(['mac', 'site_id', 'ip', 'last_seen_at'])
                ->each(function ($a) use (&$groups) {
                    $groups["{$a->mac}|{$a->site_id}"][$a->ip] ??= $a->last_seen_at;
                });
        }

        // Drop what is no longer current, then see which MACs are still contested.
        foreach ($groups as $key => $seen) {
            $newest = reset($seen);
            $current = array_filter($seen, fn ($at) => $newest === null || $at === null || $at->gte($newest->copy()->subHours(self::CURRENT_HOURS)));
            $groups[$key] = array_slice(array_keys($current), 0, self::MAX_CANDIDATES);
        }
        $contested = array_filter($groups, fn ($ips) => count($ips) > 1);

        $subnets = [];    // site id => list of [network, mask]
        if ($contested !== []) {
            $sites = array_values(array_unique(array_map(fn ($k) => (int) explode('|', $k)[1], array_keys($contested))));
            InterfaceAddress::query()
                ->join('devices', 'devices.id', '=', 'interface_addresses.device_id')
                ->whereIn('devices.site_id', $sites)
                ->whereNotNull('interface_addresses.prefix_len')
                ->whereBetween('interface_addresses.prefix_len', [8, 30])
                ->get(['devices.site_id', 'interface_addresses.ip', 'interface_addresses.prefix_len'])
                ->each(function ($i) use (&$subnets) {
                    $long = ip2long($i->ip);
                    if ($long !== false) {
                        $mask = -1 << (32 - (int) $i->prefix_len);
                        $subnets[$i->site_id][] = [$long & $mask, $mask];
                    }
                });
        }

        $population = []; // "site|prefix" => fresh ARP entries in that /24, counted once
        $fresh = now()->subDay();
        $populationOf = function (int $site, string $ip) use (&$population, $fresh): int {
            $prefix = substr($ip, 0, (int) strrpos($ip, '.') + 1);

            return $population["{$site}|{$prefix}"] ??= self::where('site_id', $site)
                ->where('ip', 'like', $prefix.'%')->where('last_seen_at', '>=', $fresh)->count();
        };

        $out = [];
        foreach ($groups as $key => $ips) {
            if (count($ips) === 1) {
                $out[$key] = $ips[0];

                continue;
            }
            $site = (int) explode('|', $key)[1];
            $onSubnet = array_values(array_filter($ips, function ($ip) use ($subnets, $site) {
                $long = ip2long($ip);
                foreach ($subnets[$site] ?? [] as [$network, $mask]) {
                    if ($long !== false && ($long & $mask) === $network) {
                        return true;
                    }
                }

                return false;
            }));
            // The subnet test settles it when exactly one candidate passes; the
            // population count is only run when it does not.
            $pool = $onSubnet !== [] ? $onSubnet : $ips;
            $best = $pool[0];
            if (count($pool) > 1) {
                $bestCount = -1;
                foreach ($pool as $ip) { // newest first, so a tie keeps the newer
                    $n = $populationOf($site, $ip);
                    if ($n > $bestCount) {
                        [$best, $bestCount] = [$ip, $n];
                    }
                }
            }
            $out[$key] = $best;
        }

        return $out;
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
