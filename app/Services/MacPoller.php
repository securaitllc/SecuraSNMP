<?php

namespace App\Services;

use App\Models\ArpEntry;
use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\DevicePollHealth;
use App\Models\HeaderlessPacketSighting;
use App\Models\MacAddress;
use App\Support\MacOui;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Learns the switch MAC forwarding database over SNMP (standard Q-BRIDGE MIB, so
 * any vendor that answers) and upserts one row per (device, mac, vlan) with
 * OUI-resolved vendor + last_seen. A port that later goes down keeps its last
 * learned MACs here until the retention prune drops them — that's how a down port
 * still shows "what was connected".
 *
 * That history is only safe to keep because every row also records when the MAC
 * STOPPED appearing. A successful poll that does not list a MAC is positive evidence
 * it has left the forwarding table, so those rows are stamped absent_since. Without
 * it, "what was connected months ago" and "what is connected now" are the same row,
 * and readers downstream (IPAM) present one as the other.
 *
 * Injectable walker (callable(Device,string):string returning raw snmpwalk stdout)
 * so the parse is unit-testable with a fake walk.
 */
class MacPoller
{
    // dot1qTpFdbPort: index = <vlan>.<mac 6 octets>, value = bridge port number.
    private const OID_FDB_PORT = '.1.3.6.1.2.1.17.7.1.2.2.1.2';

    // dot1dBasePortIfIndex: index = <bridge port>, value = ifIndex.
    private const OID_PORT_IFIDX = '.1.3.6.1.2.1.17.1.4.1.2';

    // Two Juniper VLAN lookups, both keyed by the internal VLAN index:
    //   older EX  → jnxExVlanTag  (index → 802.1Q tag number), fdbId = index
    //   ELS/Mist  → jnxL2ald name (index → VLAN name),         fdbId = index << 16
    private const OID_VLAN_TAG = '.1.3.6.1.4.1.2636.3.40.1.5.1.5.1.5';

    private const OID_VLAN_NAME = '.1.3.6.1.4.1.2636.3.48.1.3.1.1.2';

    /** @param  callable(Device, string): string  $walker */
    public function __construct(private $walker) {}

    /** Poll one device; returns the number of MAC rows upserted. */
    public function poll(Device $device, ?Carbon $now = null): int
    {
        $now = $now ?? now();

        $fdb = self::parseFdb(($this->walker)($device, self::OID_FDB_PORT));
        // An address shaped like header bytes is noise unless something owns it: a
        // device that set such an address still has to answer ARP to use the network,
        // and a phantom never does. So one the site's gateway holds is kept and judged.
        $shaped = array_values(array_unique(array_column(array_filter($fdb, fn ($e) => self::isHeaderlessIp((string) $e['mac'])), 'mac')));
        $owned = $shaped === [] ? [] : array_flip(array_map('strtoupper', ArpEntry::whereIn('mac', $shaped)
            ->where('site_id', $device->site_id)->where('last_seen_at', '>=', $now->copy()->subDay())->pluck('mac')->all()));
        $noise = fn (array $e) => self::isHeaderlessIp((string) $e['mac']) && ! isset($owned[strtoupper((string) $e['mac'])]);
        $headerless = array_values(array_filter($fdb, $noise));
        // Not devices: see isHeaderlessIp(). Dropped before the sanity guard below on
        // purpose: the switch really learned them, so a burst of them is not a corrupt
        // read and must not make the guard throw away the real addresses with it.
        $fdb = array_values(array_filter($fdb, fn ($e) => ! $noise($e)));
        if ($fdb === []) {
            return 0; // no bridge table, or nothing real in it: learn nothing, mark nothing gone
        }

        // Batch-sanity guard: a corrupt/truncated SNMP FDB read parses into a flood of
        // impossible MACs (e.g. thousands of 00:00:xx). Those then persist for the whole
        // 90-day retention because upsert keys on the (device, mac) pair, so a later GOOD
        // poll — which produces DIFFERENT (correct) macs — can never overwrite them. Reject
        // an implausible batch outright, keeping the last-good rows, rather than poison it.
        //
        // One port must not be able to veto the rest, though: a sender on a single port
        // can fill the table with such addresses on purpose. So when the read fails,
        // the ports that fail by themselves are set aside first. If what is left reads
        // as a real table, it is kept and only those ports are skipped this poll.
        $skipped = []; // bridge ports whose entries were set aside
        if (! self::plausibleBatch($fdb)) {
            $byPort = [];
            foreach ($fdb as $e) {
                $byPort[$e['port']][] = $e;
            }
            // Worst port first, judged again on what is left after each one, until the
            // rest reads as a real table. No minimum per port: a sender who stays just
            // under one would veto the whole read.
            $ports = count($byPort);
            $rest = $fdb;
            while (! self::settled($rest) && $byPort !== []) {
                $suspects = array_filter(array_map(fn (array $entries) => self::suspectCount($entries, $rest), $byPort));
                if ($suspects === []) {
                    break;
                }
                arsort($suspects);
                $port = array_key_first($suspects);
                $skipped[] = $port;
                unset($byPort[$port]);
                $rest = $byPort === [] ? [] : array_merge(...array_values($byPort));
            }
            // Most of the switch set aside is not a switch read: reject it whole.
            if (count($skipped) > $ports / 2) {
                $rest = [];
            }
            if ($skipped === [] || $rest === [] || ! self::settled($rest)) {
                // Said on the device's poll health too: nothing on this switch was judged.
                PollHealthMonitor::failure($device, DevicePollHealth::MAC_TABLE, 'MAC table: whole read rejected, addresses looked forged or corrupt; nothing was stored this poll');
                Log::warning("MAC poll for {$device->name} rejected — corrupt FDB read (implausible MAC distribution)", [
                    'device_id' => $device->id,
                    'count' => count($fdb),
                ]);

                return 0;
            }
            Log::warning("MAC poll for {$device->name}: implausible addresses on bridge port(s) ".implode(', ', $skipped).' set aside, rest of the table kept', [
                'device_id' => $device->id,
                'set_aside' => count($fdb) - count($rest),
            ]);
            $fdb = $rest;
        }

        // A table far larger than any real switch holds is not stored whole: every
        // address costs several queries and a row kept for the retention window. The
        // same addresses are kept on every poll, so the rest do not flap in and out.
        $cap = max(1, (int) config('monitoring.mac_max_entries_per_poll', 20000));
        $capped = count($fdb) > $cap;
        if (! $capped && Cache::has("mac_cap_since:{$device->id}")) {
            // One short read must not reset the mark a flood is measured from: it is
            // dropped only after the table has stayed under the cap for a full day.
            $under = Cache::rememberForever("mac_cap_under:{$device->id}", fn () => $now->toDateTimeString());
            if ($now->copy()->subDay()->toDateTimeString() >= $under) {
                Cache::forget("mac_cap_since:{$device->id}");
                Cache::forget("mac_cap_under:{$device->id}");
            }
        }
        if ($capped) {
            Cache::forget("mac_cap_under:{$device->id}");
            // Addresses on record from before the table first went over the cap are kept
            // first, so a flood cannot push real devices out, and rows the flood itself
            // created earn no place. The rest take turns by port: one port cannot use
            // up what is left.
            $since = Cache::rememberForever("mac_cap_since:{$device->id}", fn () => $now->toDateTimeString());
            $known = array_flip(array_map('strtoupper', MacAddress::where('device_id', $device->id)->where('first_seen_at', '<', $since)->pluck('mac')->all()));
            usort($fdb, fn ($x, $y) => [$x['vlan'], $x['mac']] <=> [$y['vlan'], $y['mac']]);
            $turn = [];
            $rank = function (array $e) use ($known, &$turn) {
                if (isset($known[strtoupper((string) $e['mac'])])) {
                    return [0, 0];
                }

                return [1, $turn[$e['port']] = ($turn[$e['port']] ?? 0) + 1];
            };
            $ranked = array_map(fn (array $e) => [$rank($e), $e], $fdb);
            usort($ranked, fn ($x, $y) => [$x[0], $x[1]['vlan'], $x[1]['mac']] <=> [$y[0], $y[1]['vlan'], $y[1]['mac']]);
            $fdb = array_column($ranked, 1);
            Log::warning("MAC poll for {$device->name}: forwarding table has ".count($fdb)." entries, only the first {$cap} are stored", [
                'device_id' => $device->id,
                'count' => count($fdb),
                'cap' => $cap,
            ]);
            $fdb = array_slice($fdb, 0, $cap);
        }

        $portToIf = self::parsePortIfIndex(($this->walker)($device, self::OID_PORT_IFIDX));
        // Juniper VLAN lookups (both empty on non-Juniper gear, where fdbId IS the VLAN).
        $vlanTags = self::parseVlanTags(($this->walker)($device, self::OID_VLAN_TAG));
        $vlanNames = self::parseVlanNames(($this->walker)($device, self::OID_VLAN_NAME));
        $ifByIndex = DeviceInterface::where('device_id', $device->id)->pluck('id', 'if_index');

        // Where an entry was learned: [ifIndex, VLAN label].
        $where = function (array $e) use ($portToIf, $vlanNames, $vlanTags): array {
            // dot1qTpFdbPort is a bridge port on most gear (map via dot1dBasePortIfIndex),
            // but Juniper returns the ifIndex directly — so fall back to the raw value.
            $ifIndex = $portToIf[$e['port']] ?? $e['port'];
            // ELS/Mist encode the VLAN index in the high bits (index<<16); older EX
            // uses it plain. Resolve a label: name (best), else tag, else the index.
            $idx = $e['vlan'] >= 65536 ? ($e['vlan'] >> 16) : $e['vlan'];

            return [(int) $ifIndex, $vlanNames[$idx] ?? (isset($vlanTags[$idx]) ? (string) $vlanTags[$idx] : (string) $idx)];
        };

        // The headerless packets are not stored as addresses, but the port that saw them
        // is the only lead to their source, so that is kept: one row per port, VLAN and
        // packet kind, counting how many were in the table at each poll.
        $seen = [];
        foreach ($headerless as $e) {
            [$ifIndex, $vlan] = $where($e);
            $key = $ifIndex.'|'.$vlan.'|'.strtoupper(substr((string) $e['mac'], 0, 11));
            $seen[$key] = ($seen[$key] ?? 0) + 1;
        }
        foreach ($seen as $key => $n) {
            [$ifIndex, $vlan, $signature] = explode('|', $key);
            $sighting = HeaderlessPacketSighting::firstOrNew([
                'device_id' => $device->id, 'if_index' => (int) $ifIndex, 'vlan' => $vlan, 'signature' => $signature,
            ]);
            $sighting->first_seen_at ??= $now;
            $sighting->device_interface_id = $ifByIndex[(int) $ifIndex] ?? null;
            $sighting->addresses = (int) $sighting->addresses + $n;
            $sighting->polls = (int) $sighting->polls + 1;
            $sighting->last_seen_at = $now;
            $sighting->save();
        }

        // One row per (device, mac), so when a walk returns an address on several VLANs
        // the last one written is the one kept. Guest VLANs are written first: an
        // address that is also on a corporate VLAN must never be recorded as guest-only,
        // because guest-only addresses are not judged (see EndpointWatch).
        // The personal-devices Wi-Fi is judged more than guest and less than a company
        // VLAN, so it is written between them: the strictest VLAN an address is on wins.
        $guest = config('endpoints.ignore_vlans', []);
        $personal = config('endpoints.personal_vlans', []);
        $rank = function (array $e) use ($where, $guest, $personal): int {
            $vlan = strtolower($where($e)[1]);

            return in_array($vlan, $guest, true) ? 0 : (in_array($vlan, $personal, true) ? 1 : 2);
        };
        usort($fdb, fn ($x, $y) => $rank($x) <=> $rank($y));

        $count = 0;
        foreach ($fdb as $e) {
            $mac = MacOui::normalize($e['mac']);
            if ($mac === null) {
                continue;
            }
            [$ifIndex, $vlan] = $where($e);

            // Identity is (device, mac) — NOT (device, mac, vlan). Keying on the VLAN
            // label meant that whenever a MAC's decoded label changed over time (a raw
            // index like "262144" → wrong name → correct name, or a poll where the
            // jnxL2ald name walk dropped and we fell back to the index), a NEW row was
            // born and the old one lingered until the 90-day prune — so the device page
            // showed the same MAC two or three times. One row per (device, mac); update
            // its VLAN/port in place, and collapse any historical forks each time it is
            // re-seen so the table self-heals within a poll cycle.
            $row = MacAddress::firstOrNew(['device_id' => $device->id, 'mac' => $mac]);
            if (! $row->exists) {
                $row->first_seen_at = $now;
            }
            // Remove any other rows for this MAC first, so updating this row's VLAN can
            // never collide with a stale fork on the (device, mac, vlan) unique index.
            MacAddress::where('device_id', $device->id)
                ->where('mac', $mac)
                ->when($row->exists, fn ($q) => $q->where('id', '!=', $row->id))
                ->delete();
            $row->vlan = $vlan;
            $row->device_interface_id = $ifByIndex[$ifIndex] ?? null;
            $row->oui_vendor = MacOui::vendor($mac);
            $row->last_seen_at = $now;
            // Seen in this walk, so it is present again — clears an earlier absence.
            $row->absent_since = null;
            $row->save();
            $count++;
        }

        // Everything this device knew that the walk did NOT return has left the
        // forwarding table. Recorded, not deleted: an operator still needs to see what
        // used to be on a port, and a later poll that finds it again clears the mark.
        // A short walk is possible, so this is a soft mark that self-heals — never a
        // delete. Only reached once plausibleBatch() has accepted the read.
        // What sat on a port set aside above was not read this poll, so it is not judged gone.
        $unread = array_values(array_filter(array_map(fn ($port) => $ifByIndex[(int) ($portToIf[$port] ?? $port)] ?? null, $skipped)));
        // The log is not where an operator looks: the ports set aside go on the device's
        // poll health, and a poll that sets none aside takes them off again.
        self::flagSetAside($device, array_map(fn ($port) => (int) ($portToIf[$port] ?? $port), $skipped),
            $capped ? "MAC table: more than {$cap} addresses, only {$cap} stored; new devices may be missing" : null);
        // A table cut at the cap was not read whole, so nothing is judged gone from it.
        if ($capped) {
            return $count;
        }
        MacAddress::where('device_id', $device->id)
            ->where('last_seen_at', '<', $now)
            ->whereNull('absent_since')
            ->when($unread, fn ($q) => $q->where(fn ($w) => $w->whereNull('device_interface_id')->orWhereNotIn('device_interface_id', $unread)))
            ->update(['absent_since' => $now]);

        return $count;
    }

    /**
     * Parse dot1qTpFdbPort. The OID index is <vlan>.<6 mac octets> (7 numeric
     * components) and the value is the bridge port. Robust to numeric or MIB-named
     * OID prefixes — we take the last 7 dot-components of the index.
     *
     * @return list<array{vlan:int,mac:string,port:int}>
     */
    /**
     * Is a parsed FDB batch plausibly a real switch's MAC table, or a corrupt SNMP read?
     *
     * A real table is OUI-diverse (phones, PCs, APs, printers). A corrupt/shifted walk
     * floods near-identical or reserved MACs. Two signals, both near-zero on a healthy poll:
     *   - non-VRRP 00:00:* MACs (an OUI no modern endpoint uses; 00:00:5E is legit VRRP)
     *   - one 5-octet prefix dominating (real gear never shares 5 octets en masse — the
     *     last serial byte always varies per device)
     * Small batches are never blocked — too little signal, and a tiny switch is normal.
     *
     * @param  list<array{vlan:int,mac:string,port:int}>  $fdb
     */
    /**
     * How many of a port's entries carry the marks plausibleBatch() rejects a read
     * for: a reserved 00:00 address, or the 5-octet prefix that dominates the read.
     *
     * @param  list<array{vlan:int,mac:string,port:int}>  $entries
     * @param  list<array{vlan:int,mac:string,port:int}>  $all
     */
    private static function suspectCount(array $entries, array $all): int
    {
        $prefix5 = array_count_values(array_map(fn ($e) => substr(strtoupper((string) $e['mac']), 0, 14), $all));
        arsort($prefix5);
        // A shared prefix means nothing in a handful of addresses: one address is
        // always 100% of itself. Below the size plausibleBatch() judges, only the
        // reserved mark counts.
        $top = count($all) >= 20 && reset($prefix5) / count($all) > 0.40 ? array_key_first($prefix5) : null;

        return count(array_filter($entries, function ($e) use ($top) {
            $mac = strtoupper((string) $e['mac']);

            return (str_starts_with($mac, '00:00:') && ! str_starts_with($mac, '00:00:5E')) || substr($mac, 0, 14) === $top;
        }));
    }

    /**
     * A remainder is settled when it passes the ratio checks and, where it is too
     * small for those to mean anything, holds no suspect address at all.
     *
     * @param  list<array{vlan:int,mac:string,port:int}>  $rest
     */
    private static function settled(array $rest): bool
    {
        return self::plausibleBatch($rest) && (count($rest) >= 20 || self::suspectCount($rest, $rest) === 0);
    }

    public static function plausibleBatch(array $fdb): bool
    {
        $n = count($fdb);
        if ($n < 20) {
            return true;
        }

        $reserved = 0;
        $prefix5 = [];
        foreach ($fdb as $e) {
            $mac = strtoupper((string) $e['mac']);
            if (str_starts_with($mac, '00:00:') && ! str_starts_with($mac, '00:00:5E')) {
                $reserved++;
            }
            $p = substr($mac, 0, 14); // first 5 octets "AA:BB:CC:DD:EE"
            $prefix5[$p] = ($prefix5[$p] ?? 0) + 1;
        }

        return $reserved / $n <= 0.30 && max($prefix5) / $n <= 0.40;
    }

    /**
     * True when a "MAC" is really six bytes out of an IPv4 header.
     *
     * Something on the LAN puts IP packets on the wire with no Ethernet header. A switch
     * reads the first 12 bytes as addresses anyway, so the source it learns is header
     * bytes 6-11: fragment flags (00:00, or 40:00 for don't-fragment), the TTL, the
     * protocol and the checksum. The checksum differs per packet, so every packet
     * teaches every switch in the VLAN a new address that no device owns. Measured at
     * HQ: 00:00:40:11 (TTL 64, UDP), 00:00:80:11 and 00:00:7F:11 (TTL 128/127, UDP),
     * 40:00:40:06 (TTL 64, TCP), thousands of them, each seen once.
     *
     * TTL is 64, 128 or 255 less up to seven router hops; protocol is ICMP, TCP or UDP.
     */
    public static function isHeaderlessIp(string $mac): bool
    {
        return preg_match('/^(00|40):00:(3[9A-F]|40|7[9A-F]|80|F[9A-F]|FF):(01|06|11):/', strtoupper($mac)) === 1;
    }

    public static function parseFdb(string $out): array
    {
        $rows = [];
        foreach (explode("\n", $out) as $line) {
            if (! preg_match('/^(\S+?)\s*=\s*(?:\w+:\s*)?(\d+)\s*$/', trim($line), $m)) {
                continue;
            }
            $port = (int) $m[2];
            if ($port <= 0) {
                continue; // 0 = not learned on a port
            }
            $parts = array_values(array_filter(explode('.', $m[1]), fn ($p) => $p !== ''));
            if (count($parts) < 7) {
                continue;
            }
            $idx = array_slice($parts, -7);
            if (count(array_filter($idx, 'ctype_digit')) !== 7) {
                continue;
            }
            $mac = strtoupper(implode(':', array_map(fn ($o) => sprintf('%02x', (int) $o), array_slice($idx, 1, 6))));
            $rows[] = ['vlan' => (int) $idx[0], 'mac' => $mac, 'port' => $port];
        }

        return $rows;
    }

    /** @return array<int,int> bridgePort => ifIndex */
    public static function parsePortIfIndex(string $out): array
    {
        $map = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/\.(\d+)\s*=\s*(?:\w+:\s*)?(\d+)\s*$/', trim($line), $m)) {
                $map[(int) $m[1]] = (int) $m[2];
            }
        }

        return $map;
    }

    /** jnxExVlanTag: @return array<int,int> vlanIndex => 802.1Q tag (tag 0 skipped). */
    public static function parseVlanTags(string $out): array
    {
        $map = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/\.(\d+)\s*=\s*(?:\w+32?:\s*)?(\d+)\s*$/', trim($line), $m) && (int) $m[2] > 0) {
                $map[(int) $m[1]] = (int) $m[2];
            }
        }

        return $map;
    }

    /** jnxL2ald VLAN name column: @return array<int,string> vlanIndex => name. */
    public static function parseVlanNames(string $out): array
    {
        $map = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/\.(\d+)\s*=\s*(?:STRING:\s*)?"?([^"\r]+?)"?\s*$/', trim($line), $m)) {
                $name = trim($m[2]);
                if ($name !== '' && ! str_contains($name, 'No Such')) {
                    $map[(int) $m[1]] = $name;
                }
            }
        }

        return $map;
    }

    /**
     * Record which ports were set aside this poll, or clear the record when none were.
     *
     * @param  list<int>  $ifIndexes
     */
    private static function flagSetAside(Device $device, array $ifIndexes, ?string $cut = null): void
    {
        if ($ifIndexes === [] && $cut !== null) {
            PollHealthMonitor::failure($device, DevicePollHealth::MAC_TABLE, $cut);

            return;
        }
        if ($ifIndexes === []) {
            DevicePollHealth::where('device_id', $device->id)->where('transport', DevicePollHealth::MAC_TABLE)
                ->whereNotNull('last_error')
                ->update(['last_error' => null, 'consecutive_failures' => 0, 'last_success_at' => now()]);

            return;
        }
        $names = DeviceInterface::where('device_id', $device->id)->whereIn('if_index', $ifIndexes)->pluck('if_name', 'if_index');
        $ports = implode(', ', array_map(fn ($i) => $names[$i] ?? "ifIndex {$i}", $ifIndexes));
        PollHealthMonitor::failure($device, DevicePollHealth::MAC_TABLE, "MAC table: port(s) {$ports} set aside, entries looked forged or corrupt");
    }
}
