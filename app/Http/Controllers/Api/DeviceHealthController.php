<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceHealthController extends Controller
{
    /** CPU/memory/temperature trend for a device over a time range. */
    public function history(Request $request, Device $device): JsonResponse
    {
        $hours = match ($request->query('range')) {
            '1h' => 1,
            '24h' => 24,
            '7d' => 168,
            default => 6,
        };

        $rows = $device->healthHistory()
            ->where('recorded_at', '>=', now()->subHours($hours))
            ->orderBy('recorded_at')
            ->get(['recorded_at', 'cpu_pct', 'mem_pct', 'temperature_c']);

        return response()->json($rows);
    }

    /**
     * Power over Ethernet as the switch last reported it: each power group's budget
     * and draw, and every port that is powered, faulted or switched off. Ports that
     * are only looking for a device are counted, not listed.
     */
    public function poe(Device $device): JsonResponse
    {
        $groups = \App\Models\DevicePoeGroup::where('device_id', $device->id)->orderBy('group_index')->get();
        $ports = \App\Models\DevicePoePort::where('device_id', $device->id)->orderBy('group_index')->orderBy('port_index')->get();

        return response()->json([
            'polled_at' => $groups->max('polled_at'),
            'groups' => $groups->map(fn ($g) => [
                'group' => $g->group_index,
                'power_w' => $g->power_w,
                'consumption_w' => $g->consumption_w,
                'status' => [1 => 'on', 2 => 'off', 3 => 'faulty'][$g->oper_status] ?? null,
                'delivering_ports' => $g->delivering_ports,
                'last_delivering_ports' => $g->last_delivering_ports,
                'last_delivering_at' => $g->last_delivering_at,
            ])->values(),
            'counts' => $ports->countBy(fn ($p) => \App\Services\PoeWatch::DETECTION[$p->detection] ?? 'unknown'),
            'ports' => $ports->filter(fn ($p) => $p->detection === 3)->map(fn ($p) => [
                'name' => $p->interface_name ?? "group {$p->group_index} port {$p->port_index}",
                'class' => $p->power_class,
            ])->values(),
            // What needs a person, in plain words (see PoeFindings).
            'findings' => (new \App\Services\PoeFindings)->fleet($device->id)[0]['findings'] ?? [],
        ]);
    }

    /** Read this one switch again now, then answer with the fresh state. Read-only toward the switch. */
    public function poeRefresh(Device $device, \App\Services\PoeWatch $watch): JsonResponse
    {
        abort_unless($device->vendor === 'juniper' && $device->role === 'switch' && $device->snmp_version, 422, 'PoE is read from Juniper switches only.');
        $before = \App\Models\DevicePoeGroup::where('device_id', $device->id)->max('polled_at');
        $watch->pollDevice($device);
        $after = \App\Models\DevicePoeGroup::where('device_id', $device->id)->max('polled_at');
        abort_if($after === null || $after === $before, 504, 'The switch did not answer. The last reading is still shown.');

        return $this->poe($device);
    }

    /** Every switch with a PoE finding, worst first. Feeds the dashboard and the Devices page. */
    public function poeIssues(): JsonResponse
    {
        $fleet = (new \App\Services\PoeFindings)->fleet();

        return response()->json(['counts' => \App\Services\PoeFindings::counts($fleet), 'devices' => $fleet]);
    }
}
