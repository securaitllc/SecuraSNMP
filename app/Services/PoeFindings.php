<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceInterface;
use App\Models\DevicePoeGroup;
use App\Models\DevicePoePort;
use App\Models\LldpNeighbor;

/**
 * Says in plain words what the PoE readings mean, per switch.
 *
 * The readings come from PoeWatch. What a port's raw state means was learned from
 * the fleet: a port the switch reports in fault while the link on it is UP has a
 * device that is running without this switch's power. Something else is feeding
 * that cable (an injector, a wall adapter, another PoE switch), and a second power
 * source on a PoE port is what ends in a voltage-injection fault and a dead
 * controller. So those ports are the early warning.
 */
class PoeFindings
{
    /** Worst first. */
    public const ORDER = ['injection' => 0, 'dead' => 1, 'switch_alarm' => 2, 'two_sources' => 3, 'external_power' => 4, 'port_fault' => 5];

    public const TONE = ['injection' => 'error', 'dead' => 'error', 'switch_alarm' => 'warning', 'two_sources' => 'warning', 'external_power' => 'warning', 'port_fault' => 'secondary'];

    private const FAULT_STATES = [4, 6];

    /** PoE readings older than this are not judged: the switch stopped answering. */
    private const FRESH_HOURS = 6;

    /**
     * @return list<array{device_id:int, device_name:string, site_id:?int, site_name:?string, worst:string, tone:string, findings:list<array<string, mixed>>}>
     */
    public function fleet(?int $deviceId = null): array
    {
        $cut = now()->subHours(self::FRESH_HOURS);
        $ports = DevicePoePort::query()
            ->whereIn('detection', self::FAULT_STATES)->where('polled_at', '>=', $cut)
            ->when($deviceId, fn ($q) => $q->where('device_id', $deviceId))
            ->orderBy('group_index')->orderBy('port_index')->get()->groupBy('device_id');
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
        $neighbours = LldpNeighbor::whereIn('device_id', $ids)->whereNull('absent_since')
            ->get(['device_id', 'local_port', 'remote_sysname', 'remote_device_id', 'neighbor_type'])
            ->keyBy(fn ($n) => "{$n->device_id}|{$n->local_port}");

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
                $findings[] = ['kind' => $kind, 'port' => $port, 'neighbour' => null, 'text' => $a->description, 'alarm_id' => $a->id];
            }
            foreach ($ports->get($id, []) as $p) {
                $name = $p->interface_name ?? "group {$p->group_index} port {$p->port_index}";
                $up = ($links["{$id}|{$p->interface_name}"] ?? null) === 'up';
                $n = $neighbours->get("{$id}|{$p->interface_name}");
                $who = $n?->remote_sysname ? trim((string) $n->remote_sysname) : null;
                if ($up && $n && ($n->remote_device_id !== null || $n->neighbor_type === 'switch')) {
                    $findings[] = ['kind' => 'two_sources', 'port' => $name, 'neighbour' => $who, 'text' => "{$name} faces another switch ({$who}) and PoE is on. Two PoE switches on one cable can feed power into each other. Turn PoE off on this port, and on the other end."];
                } elseif ($up) {
                    $findings[] = ['kind' => 'external_power', 'port' => $name, 'neighbour' => $who, 'text' => "{$name}: ".($who ? "{$who} is" : 'a device is').' connected and running, but this switch is not powering it. It gets power from somewhere else: a PoE injector, a wall adapter, or a powered port on the far end. Find out which. An injector on a PoE port is what damages the switch.'];
                } else {
                    $findings[] = ['kind' => 'port_fault', 'port' => $name, 'neighbour' => null, 'text' => "{$name}: the switch found something to power here and then stopped. Nothing is linked on the port now."];
                }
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
