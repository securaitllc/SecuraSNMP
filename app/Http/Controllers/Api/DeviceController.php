<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeviceRequest;
use App\Http\Resources\DeviceResource;
use App\Models\Device;
use App\Services\HealthPoller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\Process\Process;

class DeviceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $devices = Device::query()
            ->withReachability()
            ->with('sshCredential:id,name')
            ->when($request->query('site_id'), fn ($query, $siteId) => $query->where('site_id', $siteId))
            ->when($request->query('vendor'), fn ($query, $vendor) => $query->where('vendor', $vendor))
            ->when($request->query('role'), fn ($query, $role) => $query->where('role', $role))
            ->orderBy('name')
            ->get();

        return DeviceResource::collection($devices)->response();
    }

    public function store(DeviceRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['model'] = $data['model'] ?? 'Unknown'; // ICMP-only hosts rarely have one
        $device = Device::create($data);

        return (new DeviceResource($device))->response()->setStatusCode(201);
    }

    public function show(Device $device): JsonResponse
    {
        $device->load('sshCredential:id,name', 'health', 'sensors', 'members', 'pollHealth');

        return (new DeviceResource($device))->response();
    }

    public function update(DeviceRequest $request, Device $device): JsonResponse
    {
        $data = $request->validated();
        unset($data['clear_ssh_host_key']);
        $data['model'] = $data['model'] ?? 'Unknown';

        // Stored device secrets are write-only for every role, admins included, and
        // are entered for one address. Moving the device must not carry them to the
        // new one, or an admin could point a device at a host they control and read
        // the community / SSH password off the wire. Re-enter them with the move.
        $moved = isset($data['ip_address']) && $data['ip_address'] !== $device->ip_address;
        if ($moved) {
            if ($request->boolean('clear_ssh_host_key')) {
                abort(422, 'Change the address and clear the SSH host key in separate steps.');
            }
            foreach (['snmp_community', 'snmp_v3_auth_key', 'snmp_v3_priv_key', 'ssh_credential'] as $secret) {
                if (blank($data[$secret] ?? null)) {
                    $data[$secret] = null;
                }
            }
        }

        $device->update($data);

        // Dropping the pin makes the next SSH contact trust whatever key it is shown
        // and send the password to it, so only a super admin may do it.
        if ($request->boolean('clear_ssh_host_key')) {
            abort_unless($request->user()->isSuperAdmin(), 403, 'Only a super admin can clear a pinned SSH host key.');
            $device->forceFill(['ssh_host_key' => null])->saveQuietly();
        }

        return (new DeviceResource($device))->response();
    }

    public function destroy(Device $device): JsonResponse
    {
        $device->delete();

        return response()->json(null, 204);
    }

    /**
     * One ICMP probe RIGHT NOW — drives the live ICMP graph on the device page. Kept
     * deliberately lightweight (single `ping -c 1`, hard 4s cap) and separate from the
     * heavier looking-glass ping tool, so the page can poll it every couple of seconds.
     */
    public function ping(Device $device): JsonResponse
    {
        if (! $device->ip_address) {
            return response()->json(['rtt_ms' => null, 'reachable' => false, 'at' => now()->toIso8601String()]);
        }

        $process = new Process(['ping', '-c', '1', '-W', '2', $device->ip_address]);
        $process->setTimeout(4);
        $process->run();

        $rtt = null;
        if ($process->isSuccessful() && preg_match('/time[=<]\s*([\d.]+)\s*ms/i', $process->getOutput(), $m)) {
            $rtt = round((float) $m[1], 1);
        }

        return response()->json(['rtt_ms' => $rtt, 'reachable' => $rtt !== null, 'at' => now()->toIso8601String()]);
    }

    /**
     * Live CPU/memory read for the device page's live health graph. A quick ICMP check
     * gates it: an unreachable device returns null instantly (no slow SNMP timeouts),
     * so the live graph shows the gap the moment the device goes dark. No DB write.
     */
    public function healthLive(Device $device): JsonResponse
    {
        $reachable = false;
        if ($device->ip_address) {
            $ping = new Process(['ping', '-c', '1', '-W', '1', $device->ip_address]);
            $ping->setTimeout(3);
            $ping->run();
            $reachable = $ping->isSuccessful();
        }

        if (! $reachable || (! $device->snmp_community && ! $device->snmp_v3_username)) {
            return response()->json(['cpu_pct' => null, 'mem_pct' => null, 'reachable' => $reachable, 'at' => now()->toIso8601String()]);
        }

        try {
            $r = (new HealthPoller(fn (Device $d, string $oid): string => $this->snmpWalk($d, $oid)))->probeCpuMem($device);
        } catch (\Throwable) {
            $r = ['cpu' => null, 'mem' => null];
        }

        return response()->json(['cpu_pct' => $r['cpu'], 'mem_pct' => $r['mem'], 'reachable' => true, 'at' => now()->toIso8601String()]);
    }

    /** Bounded snmpwalk (-t 2 -r 1, hard 6s kill) for the live health probe. */
    private function snmpWalk(Device $device, string $oid): string
    {
        if ($device->snmp_version === 'v3') {
            $cmd = ['snmpwalk', '-On', '-t', '2', '-r', '1', '-v3', '-u', (string) $device->snmp_v3_username,
                '-l', 'authPriv', '-a', 'SHA', '-A', (string) $device->snmp_v3_auth_key,
                '-x', 'AES', '-X', (string) $device->snmp_v3_priv_key, $device->ip_address, $oid];
        } else {
            $cmd = ['snmpwalk', '-On', '-t', '2', '-r', '1', '-v2c', '-c', (string) $device->snmp_community, $device->ip_address, $oid];
        }

        $process = new Process($cmd);
        $process->setTimeout(6);
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : '';
    }
}
