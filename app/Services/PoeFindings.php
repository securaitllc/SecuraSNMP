<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceInterface;
use App\Models\DevicePoeGroup;
use App\Models\DevicePoePort;
use App\Models\LldpNeighbor;

/**
 * Says what the PoE readings show, per switch, and no more than they show.
 *
 * Each finding is one of three grades, and the wording keeps them apart:
 *   - Confirmed by the switch: its own chassis alarm ("PoE voltage injection in
 *     Interface ..."), and its own report that the controller is faulty or idle.
 *   - Measured: an access point or a phone that LLDP names on a port, linked and
 *     running, while the switch is not powering that port. That device is powered
 *     by something else. Whether that is an injector or a power adapter is NOT
 *     known from here, and the text says so.
 *   - Port status only: a port the switch reports in a PoE fault state with no
 *     access point or phone on it. Checked against the fleet on 2026-12-31: about
 *     half of the linked ones were printers, UPS cards and thin clients, which
 *     have their own power. It says nothing about an injector, and nothing about
 *     a device ever having been connected.
 */
class PoeFindings
{
    /** Worst first. */
    public const ORDER = ['injection' => 0, 'dead' => 1, 'switch_alarm' => 2, 'two_sources' => 3, 'external_power' => 4, 'port_fault' => 5];

    public const TONE = ['injection' => 'error', 'dead' => 'error', 'switch_alarm' => 'warning', 'two_sources' => 'warning', 'external_power' => 'warning', 'port_fault' => 'secondary'];

    private const FAULT_STATES = [4, 6];

    /** LLDP neighbour kinds that need power from the cable. */
    private const POWERED_KINDS = ['ap', 'phone'];

    /** PoE readings older than this are not judged: the switch stopped answering. */
    private const FRESH_HOURS = 6;

    /**
     * @return list<array{device_id:int, device_name:string, site_id:?int, site_name:?string, worst:string, tone:string, findings:list<array<string, mixed>>}>
     */
    public function fleet(?int $deviceId = null): array
    {
        $cut = now()->subHours(self::FRESH_HOURS);
        $all = DevicePoePort::query()
            ->where('polled_at', '>=', $cut)
            ->when($deviceId, fn ($q) => $q->where('device_id', $deviceId))
            ->orderBy('group_index')->orderBy('port_index')
            ->get(['device_id', 'group_index', 'port_index', 'interface_name', 'detection', 'admin_enabled'])->groupBy('device_id');
        // Powered devices (access points, phones) and switches LLDP names right now.
        $neighbours = LldpNeighbor::whereIn('device_id', $all->keys())->whereNull('absent_since')
            ->get(['device_id', 'local_port', 'remote_sysname', 'remote_device_id', 'neighbor_type', 'extension'])
            ->keyBy(fn ($n) => "{$n->device_id}|{$n->local_port}");
        // Worth a line: a port in a fault state, or a port that is not powering the
        // access point or phone on it.
        $ports = $all->map(fn ($list, $id) => $list->filter(fn ($p) => in_array($p->detection, self::FAULT_STATES, true)
            || ($p->detection !== 3 && in_array($neighbours->get("{$id}|{$p->interface_name}")?->neighbor_type, self::POWERED_KINDS, true))))
            ->filter(fn ($list) => $list->isNotEmpty());
        $alarms = DeviceAlarm::query()
            ->where('alarm_id', 'like', 'poe:%')->whereNull('cleared_at')
            ->when($deviceId, fn ($q) => $q->where('device_id', $deviceId))
            ->get()->groupBy('device_id');

        $ids = $ports->keys()->merge($alarms->keys())->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $devices = Device::with('site:id,name')->whereIn('id', $ids)->get(['id', 'name', 'site_id'])->keyBy('id');
        $links = DeviceInterface::whereIn('device_id', $ids)->get(['device_id', 'if_name', 'status'])
            ->mapWithKeys(fn ($i) => ["{$i->device_id}|{$i->if_name}" => $i->status]);
        $out = [];
        foreach ($ids as $id) {
            $device = $devices->get($id);
            if (! $device) {
                continue;
            }
            $findings = [];
            foreach ($alarms->get($id, []) as $a) {
                $kind = str_starts_with($a->alarm_id, 'poe:alarm:inject:') ? 'injection' : (str_starts_with($a->alarm_id, 'poe:dead:') ? 'dead' : 'switch_alarm');
                $port = $kind === 'injection' ? substr($a->alarm_id, strlen('poe:alarm:inject:')) : null;
                $findings[] = ['kind' => $kind, 'port' => $port, 'neighbour' => null, 'grade' => 'confirmed', 'text' => $a->description, 'alarm_id' => $a->id];
            }
            // The port table has no interface names of its own: they are worked out
            // from its numbering. That is checked here against the one thing that must
            // hold: a port the switch is powering has a link. When most powered ports
            // read as unlinked, the numbering is off and no port may be named.
            $powered = $all->get($id, collect())->filter(fn ($p) => $p->detection === 3 && $p->interface_name !== null);
            $linked = $powered->filter(fn ($p) => ($links["{$id}|{$p->interface_name}"] ?? null) === 'up')->count();
            $unnamed = $ports->get($id, collect())->contains(fn ($p) => $p->interface_name === null);
            if ($unnamed || ($powered->count() >= 3 && $linked * 2 < $powered->count())) {
                if ($ports->has($id)) {
                    $findings[] = ['kind' => 'port_fault', 'port' => null, 'neighbour' => null, 'grade' => 'status',
                        'text' => 'Some ports report a PoE state worth a look, but their port names could not be checked against link state on this switch, so none is named. Read it on the switch: show poe interface.'];
                }
            } else {
                foreach ($ports->get($id, []) as $p) {
                    $findings[] = self::portFinding($p, ($links["{$id}|{$p->interface_name}"] ?? null) === 'up', $neighbours->get("{$id}|{$p->interface_name}"), $device->name);
                }
            }
            if ($findings === []) {
                continue;
            }
            usort($findings, fn ($a, $b) => self::ORDER[$a['kind']] <=> self::ORDER[$b['kind']]);
            $worst = $findings[0]['kind'];
            $out[] = [
                'device_id' => $device->id, 'device_name' => $device->name,
                'site_id' => $device->site_id, 'site_name' => $device->site?->name,
                'worst' => $worst, 'tone' => self::TONE[$worst], 'findings' => $findings,
            ];
        }
        usort($out, fn ($a, $b) => [self::ORDER[$a['worst']], $a['device_name']] <=> [self::ORDER[$b['worst']], $b['device_name']]);

        return $out;
    }

    /** One port, said at the grade the evidence supports. @return array<string, mixed> */
    private static function portFinding(DevicePoePort $p, bool $up, ?LldpNeighbor $n, string $switch = ''): array
    {
        $name = (string) $p->interface_name;
        $state = $p->admin_enabled === false || $p->detection === 1
            ? 'PoE is turned off on this port'
            : 'port PoE state: '.(PoeWatch::DETECTION[$p->detection] ?? 'unknown');
        $fault = in_array($p->detection, self::FAULT_STATES, true);

        if ($up && $n && in_array($n->neighbor_type, self::POWERED_KINDS, true)) {
            $what = $n->neighbor_type === 'ap' ? 'access point' : 'phone';
            $who = $n->neighbor_type === 'phone' && $n->extension ? "ext {$n->extension}" : trim((string) $n->remote_sysname);
            $other = $n->neighbor_type === 'ap' ? 'a PoE injector or a power adapter' : 'a power adapter or a PoE injector';
            // The access point's own account, when it names this same switch and port.
            $own = $n->neighbor_type === 'ap' && $who ? MistApPower::forPort($who, $switch, $name, DeviceInterface::where('device_id', $p->device_id)->where('if_name', $name)->value('if_index')) : null;
            if ($own && str_starts_with((string) $own->power_src, 'PoE')) {
                $watts = $own->allocated_mw !== null ? ', with '.round($own->allocated_mw / 1000, 1).' W allocated to it by a switch' : '';

                return ['kind' => 'external_power', 'port' => $name, 'neighbour' => $who, 'grade' => 'two_readings',
                    'text' => "{$name}: access point {$who} reports it runs on PoE ({$own->power_src}{$watts}), and this switch reports it is not powering the port ({$state}). Both readings together mean PoE reaches the access point from something in the cable path: a PoE injector. Find it on this cable and remove it."];
            }
            if ($own && stripos((string) $own->power_src, 'DC') === 0) {
                return ['kind' => 'port_fault', 'port' => $name, 'neighbour' => $who, 'grade' => 'two_readings',
                    'text' => "{$name}: access point {$who} reports it runs on a DC power adapter ({$own->power_src}), and this switch is not powering the port ({$state}). That is a power adapter, not a PoE injector."];
            }

            return ['kind' => 'external_power', 'port' => $name, 'neighbour' => $who ?: null, 'grade' => 'measured',
                'text' => "{$name}: {$what}".($who ? " {$who}" : '')." is linked and running here, and this switch is not powering it ({$state}). Something else powers it: {$other}. Which one is not known from here: the switch has raised no injection alarm for this port. Look at the cable."];
        }
        if ($up && $fault && $n && ($n->remote_device_id !== null || $n->neighbor_type === 'switch') && $p->admin_enabled !== false) {
            $who = trim((string) $n->remote_sysname);

            return ['kind' => 'two_sources', 'port' => $name, 'neighbour' => $who ?: null, 'grade' => 'measured',
                'text' => "{$name} faces another switch ({$who}), PoE is turned on here, and the port reports a PoE fault state. If the far end is a PoE port too, two power sources share this cable. Turn PoE off on this port and on the far end."];
        }
        if ($up) {
            return ['kind' => 'port_fault', 'port' => $name, 'neighbour' => null, 'grade' => 'status',
                'text' => "{$name}: a device is linked here and the port reports a PoE fault state. LLDP names no access point or phone on it. Printers, UPS cards and PCs, which have their own power, commonly read this way. This is not a sign of an injector."];
        }

        return ['kind' => 'port_fault', 'port' => $name, 'neighbour' => null, 'grade' => 'status',
            'text' => "{$name}: the switch reports a PoE fault state on this port. Nothing is linked here. The reading does not say a device was ever connected: it is the port's own PoE status."];
    }

    /**
     * @param  list<array<string, mixed>>  $fleet
     * @return array<string, int>
     */
    public static function counts(array $fleet): array
    {
        $has = fn (array $kinds) => count(array_filter($fleet, fn ($d) => array_intersect(array_column($d['findings'], 'kind'), $kinds) !== []));

        return [
            'devices' => count($fleet),
            'critical' => $has(['injection', 'dead']),
            'injection' => $has(['injection']),
            'dead' => $has(['dead']),
            'external' => $has(['two_sources', 'external_power']),
            'polled' => DevicePoeGroup::where('polled_at', '>=', now()->subHours(self::FRESH_HOURS))->distinct()->count('device_id'),
        ];
    }
}
