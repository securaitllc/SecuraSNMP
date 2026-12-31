<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceMember;
use App\Models\DevicePoeGroup;
use App\Models\DevicePoePort;

/**
 * Watches Power over Ethernet on a switch, to catch the fault that kills PoE
 * controllers: a port that has power fed INTO it (an injector cabled backwards, or
 * another PoE switch on the far end).
 *
 * Two read-only sources, each for what it is good at:
 *   - `show chassis alarms` over SSH. The switch itself raises "PoE voltage injection
 *     in Interface ge-0/0/0" and names the port. That is the same finding the PoE
 *     controller reports for the port, in the switch's own words.
 *   - POWER-ETHERNET-MIB (RFC 3621) over SNMP: the power budget, the draw, and the
 *     state of every port. From these comes the second alarm, a controller that
 *     powered devices and now powers none.
 *
 * Nothing here changes a switch. No port is disabled and no PoE setting is touched.
 *
 * The usual rules hold. A read that failed is not a clean answer, so it clears
 * nothing. An alarm a person cleared by hand stays cleared while the fault persists.
 */
class PoeWatch
{
    public const COMMAND = 'show chassis alarms';

    private const OID_SYS_UPTIME = '.1.3.6.1.2.1.1.3.0';

    // pethMainPseTable, indexed by power group.
    private const OID_GROUP_POWER = '.1.3.6.1.2.1.105.1.3.1.1.2';        // watts available

    private const OID_GROUP_STATUS = '.1.3.6.1.2.1.105.1.3.1.1.3';       // on(1) off(2) faulty(3)

    private const OID_GROUP_CONSUMPTION = '.1.3.6.1.2.1.105.1.3.1.1.4';  // watts drawn

    // pethPsePortTable, indexed by group.port.
    private const OID_PORT_ADMIN = '.1.3.6.1.2.1.105.1.1.1.3';           // true(1) false(2)

    private const OID_PORT_DETECTION = '.1.3.6.1.2.1.105.1.1.1.6';       // see DETECTION

    private const OID_PORT_CLASS = '.1.3.6.1.2.1.105.1.1.1.10';          // class0(1) .. class4(5)

    public const DETECTION = [1 => 'disabled', 2 => 'searching', 3 => 'delivering', 4 => 'fault', 5 => 'test', 6 => 'other fault'];

    private const DELIVERING = 3;

    private const FAULTY = 3;

    /** A group must have powered at least this many ports for their loss to be a fault. */
    private const MIN_PORTS = 2;

    /** Polls in a row with nothing powered before the controller is called dead. */
    private const IDLE_POLLS = 2;

    private const PREFIX_ALARM = 'poe:alarm:';

    private const PREFIX_DEAD = 'poe:dead:';

    /**
     * @param  callable(Device, string): string  $walker  Raw `snmpwalk -On` stdout for an OID.
     * @param  callable(Device, array): array<string, string>  $executor  SSH commands => output.
     */
    public function __construct(private $walker, private $executor) {}

    public static function forProduction(): self
    {
        $walker = function (Device $device, string $oid): string {
            $command = $device->snmp_version === 'v3'
                ? ['snmpwalk', '-v3', '-t', '3', '-r', '2', '-u', (string) $device->snmp_v3_username,
                    '-l', 'authPriv', '-a', 'SHA', '-A', (string) $device->snmp_v3_auth_key,
                    '-x', 'AES', '-X', (string) $device->snmp_v3_priv_key, $device->ip_address, $oid]
                : ['snmpwalk', '-v2c', '-t', '3', '-r', '2', '-c', (string) $device->snmp_community, $device->ip_address, $oid];
            $process = new \Symfony\Component\Process\Process($command);
            $process->setTimeout(30);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : '';
        };

        return new self($walker, fn (Device $device, array $commands): array => \App\Support\SshSession::run($device, $commands));
    }

    /** One switch, both reads. A failed read is logged and changes nothing. */
    public function pollDevice(Device $device): void
    {
        try {
            $this->pollSnmp($device);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("PoE SNMP read failed for device {$device->id}: ".\App\Support\ProcessError::safe($e->getMessage()));
        }
        try {
            if ($device->effectiveSshCredential()) {
                $this->pollChassisAlarms($device);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("PoE alarm read failed for device {$device->id}: ".\App\Support\SshError::safe($e->getMessage()));
        }
    }

    /** The budget, the draw and every port's state; raises the dead-controller alarm. */
    public function pollSnmp(Device $device): void
    {
        // No answer at all is a failed poll: change nothing.
        if (trim(($this->walker)($device, self::OID_SYS_UPTIME)) === '') {
            return;
        }
        $detection = self::table(($this->walker)($device, self::OID_PORT_DETECTION));
        $status = self::table(($this->walker)($device, self::OID_GROUP_STATUS));
        if ($detection === [] && $status === []) {
            return; // not a PoE switch, or it does not answer this table
        }
        $admin = self::table(($this->walker)($device, self::OID_PORT_ADMIN));
        $class = self::table(($this->walker)($device, self::OID_PORT_CLASS));
        $power = self::table(($this->walker)($device, self::OID_GROUP_POWER));
        $consumption = self::table(($this->walker)($device, self::OID_GROUP_CONSUMPTION));
        $now = now();

        $ports = [];
        foreach ($detection as $key => $value) {
            [$group, $port] = array_pad(array_map('intval', explode('.', $key)), 2, 0);
            $ports[$group][$port] = (int) $value;
        }
        $names = $this->portNames($device, $ports);

        $rows = [];
        foreach ($ports as $group => $list) {
            foreach ($list as $port => $state) {
                $key = "{$group}.{$port}";
                $rows[] = [
                    'device_id' => $device->id, 'group_index' => $group, 'port_index' => $port,
                    'interface_name' => $names[$key] ?? null,
                    'admin_enabled' => isset($admin[$key]) ? (int) $admin[$key] === 1 : null,
                    'detection' => $state >= 1 && $state <= 6 ? $state : null,
                    // class0(1)..class4(5) on the wire; stored as the class number.
                    'power_class' => isset($class[$key]) && (int) $class[$key] >= 1 && (int) $class[$key] <= 5 ? (int) $class[$key] - 1 : null,
                    'polled_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, 300) as $chunk) {
            DevicePoePort::upsert($chunk, ['device_id', 'group_index', 'port_index'], ['interface_name', 'admin_enabled', 'detection', 'power_class', 'polled_at']);
        }
        if ($rows !== []) {
            DevicePoePort::where('device_id', $device->id)->where('polled_at', '<', $now)->delete();
        }

        $wanted = [];
        foreach (array_unique(array_merge(array_keys($ports), array_map('intval', array_keys($status)))) as $group) {
            // A group the switch lists with no ports and no status is not a PoE supply.
            if (! isset($ports[$group]) && self::number($status[(string) $group] ?? null) === null) {
                continue;
            }
            $delivering = count(array_filter($ports[$group] ?? [], fn ($s) => $s === self::DELIVERING));
            // Ports in a PoE fault state. The state alone does not say a device wants
            // power: printers and UPS cards read this way too (see PoeFindings).
            $refused = count(array_filter($ports[$group] ?? [], fn ($s) => $s === 6));
            $row = DevicePoeGroup::firstOrNew(['device_id' => $device->id, 'group_index' => $group]);
            $row->fill([
                'power_w' => self::number($power[(string) $group] ?? null),
                'consumption_w' => self::number($consumption[(string) $group] ?? null),
                'oper_status' => self::number($status[(string) $group] ?? null),
                'delivering_ports' => $delivering,
                'polled_at' => $now,
            ]);
            if ($delivering > 0) {
                $row->fill(['last_delivering_ports' => $delivering, 'last_delivering_at' => $now, 'idle_polls' => 0]);
            } else {
                $row->idle_polls = (int) $row->idle_polls + 1;
            }
            $row->save();

            $faulty = $row->oper_status === self::FAULTY;
            // It powered devices and now powers none, twice running. One empty poll
            // can be a reboot; a draw above zero means something is still fed.
            $idle = $delivering === 0 && (int) $row->consumption_w === 0 && $row->idle_polls >= self::IDLE_POLLS;
            $stopped = $idle && $row->last_delivering_ports >= self::MIN_PORTS;
            // Seen dead from the first poll, with no history to compare against. Fault
            // states alone are not enough (a switch with two printers and nothing to
            // power would read the same), so LLDP must also name access points or
            // phones on this switch: devices that should be drawing power from it.
            $needing = $idle && $refused >= self::MIN_PORTS
                ? \App\Models\LldpNeighbor::where('device_id', $device->id)->whereIn('neighbor_type', ['ap', 'phone'])
                    ->where('last_seen_at', '>=', $now->copy()->subDays(30))->distinct()->count('local_port')
                : 0;
            $starved = $needing >= self::MIN_PORTS;
            if ($faulty || $stopped || $starved) {
                $budget = $row->power_w !== null ? " of {$row->power_w} W" : '';
                $was = $row->last_delivering_ports >= self::MIN_PORTS ? " It was powering {$row->last_delivering_ports} ports." : '';
                $was .= $starved ? " {$needing} access points or phones are known on this switch and none is powered by it. {$refused} ports report a PoE fault state." : '';
                $member = count($ports) > 1 || count($status) > 1 ? ' (member '.self::fpc($group, array_keys($ports + $status)).')' : '';
                $wanted[self::PREFIX_DEAD.$group] = [
                    'PoE is not delivering power'.$member.': 0 W'.$budget.' and no port is powered.'.$was
                    .($faulty ? ' The switch reports its PoE controller as faulty.' : '')
                    .' Look for a PoE injector or a second PoE switch feeding a port, then plan a replacement if a cold boot does not bring it back.',
                    'critical',
                ];
            }
        }
        $this->reconcile($device, self::PREFIX_DEAD, $wanted);
    }

    /** Every PoE alarm the switch itself is raising, each as one alarm naming its port. */
    public function pollChassisAlarms(Device $device): void
    {
        $output = (string) (($this->executor)($device, [self::COMMAND])[self::COMMAND] ?? '');
        // Only an answer that is recognisably the alarm list may clear anything.
        if (! preg_match('/alarms? currently active/i', $output)) {
            return;
        }

        $wanted = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            // "2026-12-28 08:37:34 EST  Minor  PoE voltage injection in Interface ge-0/0/0"
            if (! preg_match('/\b(Major|Minor)\s+(.*\bPoE\b.*)$/i', trim($line), $m)) {
                continue;
            }
            $text = mb_substr(trim(preg_replace('/[^\x20-\x7E]+/', ' ', $m[2]) ?? ''), 0, 200);
            if ($text === '') {
                continue;
            }
            $port = preg_match('#\b((?:ge|mge|xe|et)-\d+/\d+/\d+)\b#', $text, $p) ? $p[1] : null;
            if (stripos($text, 'voltage injection') !== false) {
                $wanted[self::PREFIX_ALARM.'inject:'.($port ?? 'unknown')] = [
                    'The switch itself reports power being fed INTO '.($port ?? 'a port').' (its alarm: PoE voltage injection). Something on that cable is a power source: a PoE injector, or another PoE switch. Unplug it. Left in place it can destroy the PoE controller, and then no port on this switch gets power.',
                    'critical',
                ];

                continue;
            }
            $wanted[self::PREFIX_ALARM.substr(sha1(strtolower($text)), 0, 12)] = [
                'Switch PoE alarm: '.$text, strcasecmp($m[1], 'Major') === 0 ? 'critical' : 'warning',
            ];
        }
        $this->reconcile($device, self::PREFIX_ALARM, $wanted);
    }

    /**
     * Port index to interface name. The table counts groups and ports from 0 or
     * from 1 depending on the build, so the numbering is read off the answer: a 0
     * anywhere means it counts from 0. A lone group that cannot be told apart is
     * taken as the switch's only member.
     *
     * @param  array<int, array<int, int>>  $ports
     * @return array<string, string> "group.port" => interface name
     */
    private function portNames(Device $device, array $ports): array
    {
        if ($ports === []) {
            return [];
        }
        $portBase = min(array_map(fn ($list) => min(array_keys($list)), $ports)) === 0 ? 0 : 1;
        $known = $device->interfaces()->where('if_name', 'like', '%-%/0/%')->pluck('if_name')->flip();
        $out = [];
        foreach ($ports as $group => $list) {
            $fpc = self::fpc($group, array_keys($ports), $device);
            foreach (array_keys($list) as $port) {
                $n = $port - $portBase;
                foreach (['ge', 'mge', 'xe'] as $kind) {
                    if (isset($known["{$kind}-{$fpc}/0/{$n}"])) {
                        $out["{$group}.{$port}"] = "{$kind}-{$fpc}/0/{$n}";

                        continue 2;
                    }
                }
            }
        }

        return $out;
    }

    /** @param  list<int>  $groups */
    private static function fpc(int $group, array $groups, ?Device $device = null): int
    {
        if (in_array(0, $groups, true)) {
            return $group;
        }
        if (count(array_unique($groups)) === 1 && $device !== null) {
            $members = DeviceMember::where('device_id', $device->id)->whereNull('absent_since')->pluck('member_id');

            return $members->count() === 1 ? (int) $members->first() : max(0, $group - 1);
        }

        return max(0, $group - 1);
    }

    /** @param  array<string, array{0: string, 1: string}>  $wanted  alarm id => [description, severity] */
    private function reconcile(Device $device, string $prefix, array $wanted): void
    {
        foreach ($wanted as $id => [$description, $severity]) {
            $alarm = DeviceAlarm::firstOrNew(['device_id' => $device->id, 'alarm_id' => $id]);
            $alarm->description = $description;
            $alarm->severity = $severity;
            if (! $alarm->exists) {
                $alarm->first_seen_at = now();
                $alarm->cleared_at = null;
            } elseif ($alarm->cleared_at !== null && ! $alarm->active_on_device) {
                // Cleared and the switch had stopped reporting it: a real recurrence.
                $alarm->ticket_number = DeviceAlarm::generateTicketNumber();
                $alarm->first_seen_at = now();
                $alarm->cleared_at = null;
                $alarm->cleared_by = null;
                $alarm->clear_note = null;
                $alarm->cleared_manually = false;
                $alarm->acknowledged_at = null;
                $alarm->acknowledged_by = null;
                $alarm->ack_note = null;
            }
            $alarm->active_on_device = true;
            $alarm->save();
        }

        $gone = fn () => DeviceAlarm::where('device_id', $device->id)
            ->where('alarm_id', 'like', $prefix.'%')
            ->when($wanted !== [], fn ($q) => $q->whereNotIn('alarm_id', array_keys($wanted)));
        $gone()->whereNull('cleared_at')->get()->each(function (DeviceAlarm $alarm) {
            $alarm->cleared_at = now();
            $alarm->active_on_device = false;
            $alarm->save();
        });
        $gone()->whereNotNull('cleared_at')->update(['active_on_device' => false]);
    }

    /**
     * A walk of a table column, keyed by the whole index after the column number
     * ("1" for a group, "1.5" for group 1 port 5).
     *
     * @return array<string, string>
     */
    private static function table(string $output): array
    {
        $out = [];
        foreach (explode("\n", $output) as $line) {
            if (! preg_match('/(?:^|[.\-])105\.1\.\d+\.1(?:\.1)?\.\d+\.(\d+(?:\.\d+)?)\s*=\s*(?:[A-Za-z0-9-]+:\s*)?(.+)$/', trim($line), $m)) {
                continue;
            }
            $out[$m[1]] = trim($m[2], " \"");
        }

        return $out;
    }

    private static function number(?string $value): ?int
    {
        return $value !== null && preg_match('/^(\d+)/', trim($value), $m) ? (int) $m[1] : null;
    }
}
