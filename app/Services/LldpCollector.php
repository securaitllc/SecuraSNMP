<?php

namespace App\Services;

use App\Models\Device;
use App\Models\LldpNeighbor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Discovers physical adjacencies over LLDP-MIB (SNMP), so the topology can draw
 * the REAL link between the Silver Peak and the switch (and switch↔switch)
 * instead of inferring it by co-location. A switch reports the Silver Peak as a
 * neighbor and vice-versa; we resolve each neighbor back to a monitored device
 * by its advertised system name.
 *
 * The walker MUST be run with numeric output (snmpwalk -On) so the row index is
 * deterministic to parse regardless of which MIBs are installed on the host.
 */
class LldpCollector
{
    // LLDP-MIB (iso.std 1.0.8802...).
    private const OID_LOC_PORT_ID = '.1.0.8802.1.1.2.1.3.7.1.3';   // lldpLocPortId, index = local port num
    private const OID_LOC_PORT_DESC = '.1.0.8802.1.1.2.1.3.7.1.4'; // lldpLocPortDesc = interface name (ge-0/0/x)
    private const OID_REM_SYSNAME = '.1.0.8802.1.1.2.1.4.1.1.9';   // lldpRemSysName
    private const OID_REM_PORT_ID = '.1.0.8802.1.1.2.1.4.1.1.7';   // lldpRemPortId
    private const OID_REM_PORT_DESC = '.1.0.8802.1.1.2.1.4.1.1.8'; // lldpRemPortDesc
    private const OID_REM_SYSDESC = '.1.0.8802.1.1.2.1.4.1.1.10';  // lldpRemSysDesc
    private const OID_REM_CHASSIS = '.1.0.8802.1.1.2.1.4.1.1.5';   // lldpRemChassisId
    private const OID_REM_CHASSIS_SUBTYPE = '.1.0.8802.1.1.2.1.4.1.1.4'; // lldpRemChassisIdSubtype — says how to read the id above
    private const OID_REM_CAP = '.1.0.8802.1.1.2.1.4.1.1.12';      // lldpRemSysCapEnabled
    private const OID_REM_MANADDR = '.1.0.8802.1.1.2.1.4.2.1.3';   // lldpRemManAddrIfId (index carries the advertised mgmt IP)
    private const OID_IFNAME = '.1.3.6.1.2.1.31.1.1.1.1';          // IF-MIB ifName (ifIndex => ge-0/0/x)
    private const OID_BASE_PORT_IFINDEX = '.1.3.6.1.2.1.17.1.4.1.2'; // dot1dBasePortIfIndex (bridgePort => ifIndex)
    private const OID_STP_PORT_STATE = '.1.3.6.1.2.1.17.2.15.1.3';   // dot1dStpPortState (bridgePort => state)

    /** How long a disconnected endpoint stays on record before being pruned. */
    private const RETAIN_ABSENT_DAYS = 90;

    /**
     * @param  callable(Device, string): string  $walker  Raw `snmpwalk -On` stdout for an OID.
     */
    public function __construct(private $walker)
    {
    }

    /**
     * @param  (callable(Device):void)|null  $onProgress  called after each device so the poll
     *         loop can keep its heartbeat fresh through a long sweep. Without it the
     *         supervisor's hang watchdog killed every sweep part-way (PROD, Nov 2026).
     */
    /**
     * Devices the SNMP sweep walks. EdgeConnects are left out: they do not expose the
     * LLDP-MIB, and the SSH sweep reads their neighbours. Walking them anyway cost 13
     * empty walks each, across 131 appliances, every pass.
     */
    public static function snmpTargets(): \Illuminate\Database\Eloquent\Builder
    {
        return self::eligible()->where(fn ($q) => $q->whereNull('role')->orWhere('role', '!=', 'edgeconnect'));
    }

    /** Devices with usable SNMP credentials: the ones an LLDP-MIB walk can reach. */
    public static function eligible(): \Illuminate\Database\Eloquent\Builder
    {
        return Device::whereNotNull('snmp_version')
            ->where(function ($q) {
                $q->where(fn ($v2c) => $v2c->where('snmp_version', 'v2c')->whereNotNull('snmp_community'))
                    ->orWhere(fn ($v3) => $v3->where('snmp_version', 'v3')
                        ->whereNotNull('snmp_v3_username')->whereNotNull('snmp_v3_auth_key')->whereNotNull('snmp_v3_priv_key'));
            });
    }

    public function discoverAll(?callable $onProgress = null): void
    {
        self::eligible()
            ->get()
            ->each(function (Device $device) use ($onProgress) {
                try {
                    $this->discover($device);
                } catch (Throwable $e) {
                    Log::warning("LLDP discovery failed for device {$device->id}: {$e->getMessage()}");
                }
                if ($onProgress) {
                    $onProgress($device);
                }
            });
    }

    public function discover(Device $device): void
    {
        $walk = fn (string $oid): string => ($this->walker)($device, $oid);

        // A successful (even empty) walk means the device answered; only then do we
        // reconcile. A thrown walker (unreachable) aborts before any deletion.
        $sysNames = $this->parse($walk(self::OID_REM_SYSNAME), self::OID_REM_SYSNAME);
        if ($sysNames === []) {
            // No neighbours: the other twelve walks describe nothing. Go straight to
            // reconciling, which stamps every stored neighbour absent.
            $this->reconcile($device, []);

            return;
        }
        $localPorts = $this->parse($walk(self::OID_LOC_PORT_ID), self::OID_LOC_PORT_ID);
        $portIds = $this->parse($walk(self::OID_REM_PORT_ID), self::OID_REM_PORT_ID);
        $portDescs = $this->parse($walk(self::OID_REM_PORT_DESC), self::OID_REM_PORT_DESC);
        $sysDescs = $this->parse($walk(self::OID_REM_SYSDESC), self::OID_REM_SYSDESC);
        $chassisIds = $this->parse($walk(self::OID_REM_CHASSIS), self::OID_REM_CHASSIS);
        // The chassis id is only interpretable alongside its subtype: subtype 4 is a
        // MAC, subtype 5 is an address family byte followed by an address. Guessing
        // from the value's length instead silently mis-reads one class or the other.
        $chassisSubtypes = $this->parse($walk(self::OID_REM_CHASSIS_SUBTYPE), self::OID_REM_CHASSIS_SUBTYPE);
        $caps = $this->parse($walk(self::OID_REM_CAP), self::OID_REM_CAP);
        // IF-MIB ifName gives the real interface name (ge-0/0/5) keyed by ifIndex,
        // which is the LLDP local port number — the authoritative source when the
        // switch advertises a numeric port id or a free-text port description.
        $ifNames = $this->parse($walk(self::OID_IFNAME), self::OID_IFNAME);
        // Management IPs neighbours advertise (phone / AP addresses), keyed by the
        // neighbour's rem-table index (timeMark.localPortNum.remoteIndex).
        $manAddrs = $this->parseManAddr($walk(self::OID_REM_MANADDR), self::OID_REM_MANADDR);
        // Spanning-tree state per local port, resolved ifIndex => state via the
        // bridge-port map (dot1dStpPortState is keyed by bridge port, not ifIndex).
        // Lets the topology flag a link STP has blocked (a redundant path).
        $stpByIfIndex = [];
        $basePortIf = $this->parse($walk(self::OID_BASE_PORT_IFINDEX), self::OID_BASE_PORT_IFINDEX);
        $stpStates = $this->parse($walk(self::OID_STP_PORT_STATE), self::OID_STP_PORT_STATE);
        foreach ($basePortIf as $bridgePort => $ifIndex) {
            if (isset($stpStates[$bridgePort]) && is_numeric($stpStates[$bridgePort])) {
                $stpByIfIndex[$ifIndex] = (int) $stpStates[$bridgePort];
            }
        }

        $seen = [];
        foreach ($sysNames as $index => $remoteSys) {
            // lldpRem index = timeMark.localPortNum.remoteIndex
            $localNum = explode('.', $index)[1] ?? null;
            // The switch PORT the neighbour is on — only the interface name
            // (ge-0/0/5), never the human port description. Real ifName wins; else
            // an interface-looking lldpLocPortId; else the raw port number. The
            // lldpLocPortDesc (a free-text label like "TO WORKSTATIONS") is ignored.
            $localPort = ($localNum !== null ? ($ifNames[$localNum] ?? null) : null)
                ?? $this->preferIfName($localPorts[$localNum] ?? null, null)
                ?? $localNum;
            $remotePort = $this->preferIfName($portDescs[$index] ?? null, $portIds[$index] ?? null);
            $mgmtAddr = $manAddrs[$index] ?? null;
            $stpState = ($localNum !== null) ? ($stpByIfIndex[$localNum] ?? null) : null;
            $sysDesc = $sysDescs[$index] ?? null;
            $capHex = $caps[$index] ?? null;
            $chassisRaw = $chassisIds[$index] ?? null;
            $chassis = $this->decodeChassisId($chassisRaw, $chassisSubtypes[$index] ?? null);
            $identity = $this->parseEndpointIdentity($remoteSys);
            // A neighbour that advertises its address as the chassis id (handsets do)
            // still gives us a usable management address even when it publishes no
            // lldpRemManAddr entry.
            $mgmtAddr = $mgmtAddr ?: $chassis['ip'];

            // Resolved after the address is known, because the address is the most
            // reliable way to tie a neighbour to a device we already monitor.
            $remoteDevice = $this->resolveRemote($remoteSys, $mgmtAddr);

            $attributes = [
                'remote_sysdesc' => $sysDesc,
                'remote_chassis_id' => $chassisRaw,
                'extension' => $identity['extension'],
                'endpoint_model' => $identity['model'],
                'remote_capabilities' => $capHex,
                'remote_mgmt_addr' => $mgmtAddr,
                'stp_state' => $stpState,
                'neighbor_type' => $this->classify($remoteSys, $sysDesc, $capHex, $remoteDevice !== null),
                'remote_device_id' => $remoteDevice?->id,
                'last_seen_at' => now(),
                // Reported again, so it is no longer absent.
                'absent_since' => null,
            ];

            // Only write the MAC when LLDP actually advertised one. A handset
            // advertises its address instead, and its MAC is filled in from the
            // appliance's ARP table — writing null here would wipe that every sweep.
            if ($chassis['mac'] !== null) {
                $attributes['remote_mac'] = $chassis['mac'];
            }

            $neighbor = LldpNeighbor::updateOrCreate(
                [
                    'device_id' => $device->id,
                    'local_port' => $localPort,
                    'remote_sysname' => $remoteSys,
                    'remote_port' => $remotePort,
                ],
                $attributes,
            );
            $seen[] = $neighbor->id;
        }

        $this->reconcile($device, $seen);
    }

    /** @param  list<int>  $seen  neighbour ids reported this pass */
    private function reconcile(Device $device, array $seen): void
    {
        // Neighbors that vanished from this device's table are KEPT, stamped with
        // when they stopped being reported. Deleting them destroyed the answer to
        // "the port is down — what was on it?" at the exact moment it was asked.
        LldpNeighbor::where('device_id', $device->id)
            ->whereNotIn('id', $seen ?: [0])
            ->whereNull('absent_since')
            ->update(['absent_since' => now()]);

        // Bound the growth: a port that has cycled through endpoints for months does
        // not need every one of them. Long-gone rows are past any troubleshooting use.
        LldpNeighbor::where('device_id', $device->id)
            ->whereNotNull('absent_since')
            ->where('absent_since', '<', now()->subDays(self::RETAIN_ABSENT_DAYS))
            ->delete();
    }

    /**
     * Classify an LLDP neighbor (Mist AP, PoE phone, switch, router, endpoint)
     * from its name/description and advertised LLDP capabilities. Heuristics on
     * the text are primary (vendor-portable); the capability bits back them up.
     */
    private function classify(string $sysName, ?string $sysDesc, ?string $capHex, bool $isManaged): string
    {
        $text = strtolower(trim($sysName.' '.($sysDesc ?? '')));

        if (preg_match('/\b(mist|access point|accesspoint|\bap\b|aruba|meraki|wireless)\b/', $text)) {
            return 'ap';
        }
        // Mitel MiNet IP phones advertise as "regDN 500100,MINET_6930"; add minet/regdn
        // and the 69xx model family to the usual VoIP vendor list.
        if (preg_match('/\b(phone|polycom|\bpoly\b|yealink|voip|grandstream|snom|avaya|mitel|minet|regdn|69\d{2})\b/', $text)) {
            return 'phone';
        }
        if (preg_match('/\b(cam|camera|axis|hikvision|dahua|avigilon|nvr)\b/', $text)) {
            return 'camera';
        }

        // Capability bits (lldpRemSysCapEnabled BITS, MSB-first in the first octet):
        // bit3=0x10 wlanAP, bit4=0x08 router, bit5=0x04 telephone, bit2=0x20 bridge.
        $byte = $this->firstHexByte($capHex);
        if ($byte !== null) {
            if ($byte & 0x10) {
                return 'ap';
            }
            if ($byte & 0x04) {
                return 'phone';
            }
            if ($byte & 0x08) {
                return 'router';
            }
            if ($byte & 0x20) {
                return 'switch';
            }
        }

        if ($isManaged || preg_match('/\b(switch|juniper|ex\d|fortigate|silverpeak|edgeconnect|catalyst|nexus)\b/', $text)) {
            return 'switch';
        }

        return 'other';
    }

    /**
     * Pick the value that reads as an interface name (e.g. ge-0/0/5) over a raw
     * ifIndex / port number / MAC. Falls back to the first non-empty value.
     */
    private function preferIfName(?string $a, ?string $b): ?string
    {
        // 1) a clean interface token (ge-0/0/8, wan0 — a name, no spaces),
        // 2) any interface-looking value (e.g. a verbose "wan0 uplink" descr),
        // 3) the first non-empty value.
        foreach ([$a, $b] as $v) {
            if ($v !== null && $v !== '' && $this->looksLikeIfName($v) && ! preg_match('/\s/', trim($v))) {
                return trim($v);
            }
        }
        // A verbose port descr like "ge-0/0/4 TO CORE" or "xe-0/1/3 : uplink":
        // keep only the interface token, drop the human description — the operator
        // wants the port connected to, not its label.
        foreach ([$a, $b] as $v) {
            if ($v !== null && $v !== '' && $this->looksLikeIfName($v)
                && preg_match('#^[A-Za-z]+[\w./:-]*\d#', trim($v), $m)) {
                return rtrim($m[0], '.:-');
            }
        }
        foreach ([$a, $b] as $v) {
            if ($v !== null && $v !== '') {
                return trim($v);
            }
        }

        return null;
    }

    /** An interface name has letters AND digits and is not a MAC address. */
    private function looksLikeIfName(?string $v): bool
    {
        if ($v === null) {
            return false;
        }
        $v = trim($v);
        // MAC (aa:bb:.. / aa bb .. / aa-bb-..) — a valid LLDP port id but not a name.
        if (preg_match('/^([0-9A-Fa-f]{2}[\s:.-]){2,}[0-9A-Fa-f]{2}$/', $v)) {
            return false;
        }

        return (bool) preg_match('/[a-zA-Z]/', $v) && (bool) preg_match('/\d/', $v);
    }

    /** First octet of an LLDP capability value like "00 28" / "0x0028" / "0028". */
    private function firstHexByte(?string $hex): ?int
    {
        if (! $hex) {
            return null;
        }
        if (preg_match('/([0-9A-Fa-f]{2})/', trim($hex), $m)) {
            return hexdec($m[1]);
        }

        return null;
    }

    /**
     * Map a neighbor's advertised system name back to a monitored device.
     */
    /** lldpRemChassisIdSubtype values we can actually interpret. */
    private const CHASSIS_SUBTYPE_MAC = 4;

    private const CHASSIS_SUBTYPE_NETWORK_ADDRESS = 5;

    /** IANA address family for IPv4, the first octet of a networkAddress chassis id. */
    private const IANA_FAMILY_IPV4 = 1;

    /**
     * Decode a chassis id into whichever of MAC / IP it actually carries.
     *
     * The subtype is what makes this unambiguous, and observed hardware genuinely
     * differs. Both of these are real:
     *
     *   subtype 4 (macAddress)     "02 00 5E 10 BE 13"  -> MAC 02:00:5E:10:BE:13
     *   subtype 5 (networkAddress) "01 0A 00 02 3B"     -> family 1 (IPv4), 10.0.2.59
     *
     * Deciding by octet count instead would read that second value as a malformed
     * MAC and lose the address entirely — and it is the class of endpoint whose MAC
     * we most want, so the failure would be silent and total.
     *
     * @return array{mac: ?string, ip: ?string}
     */
    private function decodeChassisId(?string $raw, ?string $subtype): array
    {
        $none = ['mac' => null, 'ip' => null];

        if ($raw === null || trim($raw) === '') {
            return $none;
        }

        // Octets arrive space- or colon-separated depending on the agent.
        $octets = preg_split('/[\s:-]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($octets as $octet) {
            if (! preg_match('/^[0-9A-Fa-f]{1,2}$/', $octet)) {
                return $none;   // not a hex octet string; nothing to decode
            }
        }

        $subtypeId = $this->intFromSnmpValue($subtype);

        // No subtype (agent omitted it) — fall back to shape, which is safe only
        // because the two lengths do not overlap.
        if ($subtypeId === null) {
            $subtypeId = match (count($octets)) {
                6 => self::CHASSIS_SUBTYPE_MAC,
                5 => self::CHASSIS_SUBTYPE_NETWORK_ADDRESS,
                default => null,
            };
        }

        if ($subtypeId === self::CHASSIS_SUBTYPE_MAC && count($octets) === 6) {
            return ['mac' => $this->normaliseMac($octets), 'ip' => null];
        }

        if ($subtypeId === self::CHASSIS_SUBTYPE_NETWORK_ADDRESS && count($octets) === 5) {
            if (hexdec($octets[0]) !== self::IANA_FAMILY_IPV4) {
                return $none;   // IPv6 or something else; not decoded here
            }

            $ip = implode('.', array_map(fn ($o) => (string) hexdec($o), array_slice($octets, 1)));

            return ['mac' => null, 'ip' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null];
        }

        return $none;
    }

    /** @param  array<int, string>  $octets */
    private function normaliseMac(array $octets): string
    {
        return strtoupper(implode(':', array_map(fn ($o) => str_pad($o, 2, '0', STR_PAD_LEFT), $octets)));
    }

    /**
     * SNMP integers arrive either bare ("4") or MIB-resolved ("macAddress(4)"),
     * depending on whether MIBs are loaded on the polling host.
     */
    private function intFromSnmpValue(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (preg_match('/\((\d+)\)\s*$/', trim($value), $m)) {
            return (int) $m[1];
        }

        return preg_match('/^\d+$/', trim($value)) ? (int) trim($value) : null;
    }

    /**
     * Pull the telephony extension and model out of an advertised system name.
     *
     * Mitel handsets identify themselves as "regDN <extension>,MINET_<model>" —
     * regDN being the registered directory number, i.e. the extension a user would
     * actually quote. That is the single most useful fact about the endpoint and it
     * was previously only ever rendered as part of a label.
     *
     * MINET is Mitel's MiNet protocol, so the vendor is implied by the prefix; the
     * model is expanded to "Mitel 6920" for display rather than left as MINET_6920.
     *
     * @return array{extension: ?string, model: ?string}
     */
    private function parseEndpointIdentity(?string $sysName): array
    {
        if ($sysName === null || trim($sysName) === '') {
            return ['extension' => null, 'model' => null];
        }

        if (! preg_match('/\bregDN\s+(\d+)\s*(?:,\s*MINET[_-]?(\w+))?/i', $sysName, $m)) {
            return ['extension' => null, 'model' => null];
        }

        return [
            'extension' => $m[1],
            'model' => isset($m[2]) && $m[2] !== '' ? 'Mitel '.$m[2] : null,
        ];
    }

    private function resolveRemote(string $sysName, ?string $mgmtAddr = null): ?Device
    {
        $name = trim($sysName);
        if ($name === '' && $mgmtAddr === null) {
            return null;
        }

        // LLDP often advertises an FQDN (host.corp.example.com); match the full
        // name, then the short hostname, then a management IP.
        $short = explode('.', $name)[0];

        $exact = Device::whereRaw('LOWER(name) = ?', [strtolower($name)])->first()
            ?? Device::whereRaw('LOWER(name) = ?', [strtolower($short)])->first()
            ?? Device::where('ip_address', $name)->first();

        if ($exact !== null) {
            return $exact;
        }

        // The advertised management address, if we monitor something at it. Stronger
        // evidence than any name comparison.
        if ($mgmtAddr !== null && ($byAddr = Device::where('ip_address', $mgmtAddr)->first()) !== null) {
            return $byAddr;
        }

        // An appliance commonly advertises the bare site name while the device is
        // recorded with a role suffix (AL0001-SC208 vs AL0001-SC208_SDW). Accept that
        // only when exactly ONE device matches — a guess between two is worse than no
        // link, because the link is what an operator clicks through to.
        if ($short !== '') {
            $candidates = Device::where('name', 'like', $short.'_%')
                ->orWhere('name', 'like', $short.'-%')
                ->orWhere('name', 'like', $short.'.%')
                ->limit(2)
                ->get();

            if ($candidates->count() === 1) {
                return $candidates->first();
            }
        }

        return null;
    }

    /**
     * Parse the lldpRemManAddr table. Its OID index encodes the advertised IP:
     * timeMark.localPortNum.remoteIndex.addrSubtype.addrLen.<addr octets>. We
     * return [ "timeMark.localPortNum.remoteIndex" => "a.b.c.d" ] for IPv4, so a
     * neighbour row (keyed by that same 3-part index) can pick up its address.
     *
     * @return array<string, string>
     */
    private function parseManAddr(string $output, string $base): array
    {
        $out = [];
        $pattern = '/^'.preg_quote($base, '/').'\.([\d.]+)\s*=/';
        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if (! preg_match($pattern, $line, $m)) {
                continue;
            }
            $c = explode('.', $m[1]);
            // Need timeMark, localPortNum, remIndex, subtype(1=ipv4), len(4), 4 octets.
            if (count($c) < 9 || (int) $c[3] !== 1 || (int) $c[4] !== 4) {
                continue;
            }
            $out[$c[0].'.'.$c[1].'.'.$c[2]] = implode('.', array_slice($c, 5, 4));
        }

        return $out;
    }

    /**
     * Parse numeric-OID snmpwalk output for one column into [subIndex => value],
     * where subIndex is the dotted index after the column's base OID.
     *
     * @return array<string, string>
     */
    private function parse(string $output, string $base): array
    {
        $values = [];
        $pattern = '/^'.preg_quote($base, '/').'\.([\d.]+)\s*=\s*(?:[\w-]+:\s*)?(.*)$/';

        // Rows, not lines. A neighbour chooses its own name and description; a line
        // feed inside one must not become a row for another port.
        foreach (HealthPoller::walkRows($output) as $line) {
            if (preg_match($pattern, $line, $m)) {
                $value = trim($m[2]);
                if (strlen($value) >= 2 && $value[0] === '"' && $value[-1] === '"') {
                    $value = substr($value, 1, -1);
                }
                $values[$m[1]] = $value;
            }
        }

        return $values;
    }
}
