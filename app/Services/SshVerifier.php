<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DevicePollHealth;
use App\Models\NextHopAlert;
use App\Models\Tunnel;
use App\Models\TunnelAlert;
use App\Models\TunnelMetricHistory;
use App\Support\SshError;
use App\Support\SshSession;
use Illuminate\Support\Facades\Log;
use Throwable;

class SshVerifier
{
    private const COMMAND_TUNNELS = 'show tunnel';

    /** A tunnel missing from the appliance's output this long is gone (decommissioned). */
    private const PRUNE_AFTER_MINUTES = 30;

    /**
     * @param  callable(Device, array<int, string>): array<string, string>  $executor
     *                                                                                 Returns a command => raw output map for one SSH session.
     */
    public function __construct(private $executor) {}

    public static function forProduction(): self
    {
        // Network devices need an interactive shell (see SshSession), not the
        // SSH exec channel.
        return new self(fn (Device $device, array $commands): array => SshSession::run($device, $commands));
    }

    public function verifyAll(): void
    {
        Device::where('role', 'edgeconnect')
            // Reachable via a shared SSH credential, or via inline credentials.
            ->where(function ($query) {
                $query->whereNotNull('ssh_credential_id')
                    ->orWhere(fn ($q) => $q->whereNotNull('ssh_username')->whereNotNull('ssh_credential'));
            })
            ->with('sshCredential')
            ->get()
            ->each(function (Device $device) {
                try {
                    // Health is recorded inside verify() itself, not here — see there.
                    $this->verify($device);
                } catch (Throwable $e) {
                    Log::error("EdgeConnect verify failed for device {$device->id}: ".SshError::safe($e->getMessage()));
                }
            });
    }

    /**
     * Verify one appliance, recording whether SSH could reach it.
     *
     * The health recording lives HERE rather than in verifyAll(), because
     * verifyAll() is not the path production runs: `edgeconnect:verify` fans the
     * fleet out through a bounded pool of `edgeconnect:verify-device` workers, and
     * each of those calls this method directly. Instrumenting the loop wrapper
     * recorded nothing at all on production while 113 of 133 devices were polling
     * perfectly well — the orchestration simply never went through it. Putting it
     * on the single method every caller shares is what makes it impossible to
     * bypass by changing how the sweep is driven.
     */
    public function verify(Device $device): void
    {
        try {
            $this->runVerify($device);
        } catch (Throwable $e) {
            PollHealthMonitor::failure($device, DevicePollHealth::TRANSPORT_SSH, SshError::safe($e->getMessage()));

            // Rethrown so every existing caller's logging and error handling is
            // unchanged — this adds a record, it does not swallow a failure.
            throw $e;
        }

        PollHealthMonitor::success($device, DevicePollHealth::TRANSPORT_SSH);
    }

    private function runVerify(Device $device): void
    {
        $commands = [self::COMMAND_TUNNELS];

        if ($device->next_hop_ip) {
            // Bounded — EdgeConnect's ping never stops on its own (see CircuitPathChecker::command).
            $commands[] = "ping -c 3 -W 2 {$device->next_hop_ip}";
        }

        $output = ($this->executor)($device, $commands);

        // EdgeConnect alarms are owned by EdgeConnectAlarmPoller (SNMP). SSH
        // verify is a connectivity + tunnel/next-hop check only, so it never
        // writes DeviceAlarm rows — avoiding duplicate alarms for one fault.
        $this->syncTunnels($device, $output[self::COMMAND_TUNNELS] ?? '');

        if ($device->next_hop_ip) {
            $this->checkNextHop($device, $output["ping -c 3 -W 2 {$device->next_hop_ip}"] ?? '');
        }
    }

    private function syncTunnels(Device $device, string $output): void
    {
        [$parsed, $underlays] = array_values($this->parseTunnels($output));
        $seen = [];

        // Loss the appliance measured on real traffic, per circuit. The ICMP figure
        // beside it is a ping at the carrier's policed gateway and describes their
        // rate limiter, not the wire.
        try {
            (new CircuitTransportLoss)->record($device, $underlays);
        } catch (Throwable $e) {
            Log::error("Transport-loss record failed for device {$device->id}: ".SshError::safe($e->getMessage()));
        }

        $this->syncPaths($device, $underlays);

        foreach ($parsed as $tunnelName => $data) {
            $seen[] = $tunnelName;
            $tunnel = Tunnel::firstOrNew([
                'device_id' => $device->id,
                'tunnel_name' => $tunnelName,
            ]);

            // A tunnel FIRST SEEN down (e.g. a peer already removed from the
            // orchestrator when we started polling) is not a fresh fault — treat a
            // new tunnel as already in its current state, so only a real up->down
            // flap opens an alert. The alert auto-closes when the tunnel comes back
            // up (below).
            $wasUp = $tunnel->exists ? $tunnel->status === 'up' : ($data['status'] === 'up');
            $inDelta = $tunnel->exists ? max(0, $data['in_discards'] - $tunnel->in_discards) : 0;
            $outDelta = $tunnel->exists ? max(0, $data['out_discards'] - $tunnel->out_discards) : 0;

            $tunnel->fill([
                'peer' => $data['peer'] ?? null,
                'hub' => $data['hub'] ?? null,
                'status' => $data['status'],
                'in_discards' => $data['in_discards'],
                'out_discards' => $data['out_discards'],
                'in_discards_delta' => $inDelta,
                'out_discards_delta' => $outDelta,
                'last_checked_at' => now(),
            ])->save();

            TunnelMetricHistory::create([
                'tunnel_id' => $tunnel->id,
                'recorded_at' => now(),
                'status' => $data['status'],
                'in_discards_delta' => $inDelta,
                'out_discards_delta' => $outDelta,
            ]);

            if ($wasUp && $data['status'] === 'down') {
                TunnelAlert::create([
                    'tunnel_id' => $tunnel->id,
                    'started_at' => now(),
                ]);
            }

            if (! $wasUp && $data['status'] === 'up') {
                $tunnel->alerts()
                    ->whereNull('ended_at')
                    ->latest('started_at')
                    ->first()
                    ?->update(['ended_at' => now()]);
            }
        }

        // A tunnel that vanished from the appliance output no longer exists — the
        // peer was removed from the orchestrator (e.g. an SD-WAN appliance
        // decommissioned). It is gone, not down: delete it so it drops out of the
        // tunnel inventory, the per-hub panel, and the topology instead of lingering
        // as an un-clearable ghost. Cascade removes its alerts + metric history.
        // Only when the walk actually returned tunnels, so a transient SSH miss
        // doesn't wipe the whole inventory.
        //
        // Not on ONE reply's say-so. The SSH read returns whatever arrived by its
        // deadline, so a reply still streaming gets cut, and everything after the cut
        // looked decommissioned — deleting live tunnels and cascading away their open
        // alerts and outage history. A tunnel goes only once it has been missing for
        // PRUNE_AFTER_MINUTES of polls; one truncated reply leaves it untouched.
        if ($parsed !== []) {
            $cutoff = now()->subMinutes(self::PRUNE_AFTER_MINUTES);
            Tunnel::where('device_id', $device->id)
                ->whereNotIn('tunnel_name', $seen)
                ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', $cutoff))
                ->delete();
        }
    }

    private function checkNextHop(Device $device, string $output): void
    {
        $reachable = $this->isNextHopReachable($output);

        if ($reachable === null) {
            return;
        }

        $openAlert = NextHopAlert::where('device_id', $device->id)
            ->whereNull('ended_at')
            ->latest('started_at')
            ->first();

        if (! $reachable && ! $openAlert) {
            NextHopAlert::create([
                'device_id' => $device->id,
                'gateway_ip' => $device->next_hop_ip ?: null,
                'started_at' => now(),
            ]);
        }

        if ($reachable && $openAlert) {
            $openAlert->update(['ended_at' => now()]);
        }
    }

    private function isNextHopReachable(string $output): ?bool
    {
        if (preg_match('/(\d+)%\s*packet loss/', $output, $matches)) {
            return (int) $matches[1] < 100;
        }

        return null;
    }

    /**
     * Parse Silver Peak `show tunnel` output — multi-line blocks, one per tunnel:
     *
     *   Tunnel to_HUB-A-PRI_DefaultOverlay(bondedTunnel_20) state
     *     Admin:               up
     *     Oper:                Up - Active
     *
     * We track only the BONDED overlay tunnels (the per-hub logical tunnels);
     * passthrough and the per-circuit underlay tunnels are noise. The name encodes
     * the peer (to_<peer>_<class>); the hub is the peer with its -PRI/-SEC suffix
     * dropped, so HUB-A-PRI and HUB-A-SEC roll up to one HUB-A hub.
     *
     * @return array{tunnels: array<string, array<string, mixed>>, underlays: array<string, array<string, mixed>>}
     */
    /**
     * Keep the per-WAN tunnels as the appliance reported them. Only a tunnel whose
     * block stated its state is stored: one cut off mid-reply says nothing.
     *
     * @param  array<string, array<string, mixed>>  $underlays
     */
    private function syncPaths(Device $device, array $underlays): void
    {
        $now = now();
        $seen = [];
        foreach ($underlays as $name => $u) {
            if (! in_array($u['status'] ?? null, ['up', 'down'], true) || strlen((string) $name) > 191) {
                continue;
            }
            $seen[] = (string) $name;
            \App\Models\TunnelPath::updateOrCreate(
                ['device_id' => $device->id, 'name' => (string) $name],
                ['peer' => preg_match('/^to_(.+)_[^_]+$/', (string) $name, $m) ? $m[1] : null, 'local_ip' => $u['local_ip'] ?? null, 'status' => $u['status'], 'last_checked_at' => $now],
            );
        }
        if ($seen !== []) {
            \App\Models\TunnelPath::where('device_id', $device->id)->whereNotIn('name', $seen)
                ->where('last_checked_at', '<', $now->copy()->subMinutes(self::PRUNE_AFTER_MINUTES))->delete();
        }
    }

    private function parseTunnels(string $output): array
    {
        $tunnels = [];
        $underlays = [];
        $current = null;
        $underlay = null;
        $inWan = false;

        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^\s*Tunnel\s+(.+?)\((\w+)_\d+\)\s+state\s*$/', $line, $m)) {
                $current = null;
                $underlay = null;

                // UNDERLAY tunnels (plain `tunnel_N`) are the ones pinned to a single
                // WAN circuit — their Local IP is the appliance's own address on it.
                // They were skipped as noise, which is why the only loss figure the
                // app had was an ICMP ping at the carrier's policed gateway. Their
                // packet counters are the real thing: measured on the traffic that
                // actually crosses the circuit, by the box carrying it.
                if ($m[2] === 'tunnel') {
                    $underlay = trim($m[1]);
                    $inWan = false;
                    $underlays[$underlay] = ['local_ip' => null, 'rx_pkts' => 0, 'lost_pkts' => 0, 'status' => null];

                    continue;
                }

                if ($m[2] !== 'bondedTunnel') {
                    continue;
                }
                $name = trim($m[1]);
                $peer = null;
                $hub = null;
                if (preg_match('/^to_(.+)_[^_]+$/', $name, $pm)) {
                    $peer = $pm[1];
                    $hub = preg_replace('/-(PRI|SEC|PRIMARY|SECONDARY)$/i', '', $peer);
                }
                $current = $name;
                // No assumed state: a block cut off after its header (a reply truncated
                // at the SSH read deadline) must not read as "up" and close a real
                // outage. Blocks that never report Oper/Admin are dropped below.
                $tunnels[$name] = ['status' => null, 'peer' => $peer, 'hub' => $hub, 'in_discards' => 0, 'out_discards' => 0];

                continue;
            }

            if ($underlay !== null) {
                if (preg_match('/^\s*Local IP address:\s*(\S+)/i', $line, $lm)) {
                    $underlays[$underlay]['local_ip'] = $lm[1];
                } elseif (preg_match('/^\s*Oper:\s*(.+?)\s*$/', $line, $om)) {
                    $underlays[$underlay]['status'] = preg_match('/^up/i', trim($om[1])) ? 'up' : 'down';
                } elseif (preg_match('/^\s*Admin:\s*down/i', $line)) {
                    $underlays[$underlay]['status'] = 'down';
                } elseif (preg_match('/^\s*(LAN|WAN) Rx Bytes:/i', $line, $side)) {
                    // Each tunnel reports a LAN block then a WAN block, both using the
                    // label "Rx Pkts". The WAN figure is what crossed the circuit; the
                    // LAN figure is what the appliance handed to the local network,
                    // and on this appliance they differ by 96,000 packets. Track which
                    // block we are inside rather than taking the first match.
                    $inWan = strtoupper($side[1]) === 'WAN';
                } elseif ($inWan && preg_match('/^\s*Rx Pkts:\s*(\d+)/i', $line, $rp)) {
                    $underlays[$underlay]['rx_pkts'] = (int) $rp[1];
                } elseif (preg_match('/Rx Lost Pkts:\s*(\d+)/i', $line, $ulp)) {
                    $underlays[$underlay]['lost_pkts'] = (int) $ulp[1];
                }

                continue;
            }

            if ($current !== null) {
                if (preg_match('/^\s*Oper:\s*(.+?)\s*$/', $line, $om)) {
                    $tunnels[$current]['status'] = preg_match('/^up/i', trim($om[1])) ? 'up' : 'down';
                } elseif (preg_match('/^\s*Admin:\s*down/i', $line)) {
                    $tunnels[$current]['status'] = 'down';
                } elseif (preg_match('/Rx Lost Pkts:\s*(\d+)/i', $line, $lp)) {
                    // The WAN "Rx Lost Pkts" is the tunnel's real loss counter.
                    $tunnels[$current]['in_discards'] = (int) $lp[1];
                }

                continue;
            }

            // Legacy single-line row "name up 0 0" (kept for back-compat + discard
            // tracking on appliances that emit the terse format).
            if (preg_match('/^(\S+)\s+(up|down)\s+(\d+)\s+(\d+)$/i', trim($line), $lm)) {
                $tunnels[$lm[1]] = ['status' => strtolower($lm[2]), 'peer' => null, 'hub' => null, 'in_discards' => (int) $lm[3], 'out_discards' => (int) $lm[4]];
            }
        }

        // A bonded block that never said Oper/Admin (cut-off reply) tells us nothing.
        $tunnels = array_filter($tunnels, fn (array $t) => $t['status'] !== null);

        return ['tunnels' => $tunnels, 'underlays' => $underlays];
    }
}
