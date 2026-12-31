<?php

namespace App\Services;

use App\Jobs\ProbeCircuitPath;
use App\Jobs\RunCircuitLossTest;
use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\CircuitLossTest;
use App\Models\CircuitMetricHistory;
use App\Models\Device;
use App\Models\DeviceNextHop;
use App\Support\TunnelAlarm;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class CircuitMonitor
{
    /**
     * Polls the loss-frequency window looks back over — about twenty minutes at the
     * 60s cadence. Wider than the five-poll median on purpose: frequency only means
     * something over enough samples for "occasional" to stay occasional.
     */
    private const LOSS_WINDOW_POLLS = 20;

    /**
     * Above this share of recent polls losing packets, a circuit is degraded however
     * small each loss is. #037's DIA sat at 47% for a day and read as healthy.
     */
    public const LOSSY_POLLS_DEGRADED_PCT = 25;

    /** While an episode lasts, re-trace the path this often. */
    private const PROBE_INTERVAL_MINUTES = 15;

    /**
     * Whether a loss crossing captures the path at all. Off by default so no test that
     * crosses the loss line shells out; the production command turns it on.
     */
    public bool $capturePaths = false;

    /**
     * Whether a loss episode is put to the site's appliance for confirmation (see
     * confirmLoss). Off by default so no test opens SSH; the production command turns it on.
     */
    public bool $autoConfirmLoss = false;

    /** While an episode stays unconfirmed, ask the appliance again this often. */
    private const CONFIRM_RETRY_MINUTES = 30;

    /**
     * With more circuits than this entering a loss episode inside the retry window, ask
     * no appliance: that is something shared (15 September: 232 at once, all ours), not
     * one circuit to prove. Counted on episodes that just began, not on all of them: a
     * fleet carries a couple of dozen long-running episodes on any day, and counting
     * those switched confirmation off for good (22 on PROD, 2026-12-14).
     */
    private const CONFIRM_MAX_EPISODES = 10;

    private int $confirmsThisSweep = 0;

    /**
     * Tests hand in a prober with a fake runner and it runs INLINE, so the assertion
     * can read the row straight after check(). Production leaves this null and the
     * capture is dispatched to the queue instead — never run inside the sweep. See
     * App\Jobs\ProbeCircuitPath for what happened when it was.
     */
    public ?CircuitPathProber $prober = null;

    /**
     * @param  callable(string): (array{loss:int, rtt:?float}|null)  $pinger  Sends
     *                                                                        several ICMP probes and returns loss % (0–100) + best RTT, or null on
     *                                                                        total failure (treated as 100% loss).
     * @param  (callable(Device, string, string): ?float)|null  $sdwanPinger  Sources a
     *                                                                        ping FROM the Silver Peak out a WAN (device, wanIf, target) → RTT|null,
     *                                                                        for DHCP circuits behind ISP NAT that can't be ICMP'd directly.
     * @param  (callable(list<string>): array<string, array{loss:int, rtt:?float}|null>)|null  $batchPinger
     *                                                                                                       Pings MANY monitored IPs concurrently and returns ip => result. When
     *                                                                                                       provided, a full sweep measures every direct-ICMP circuit in parallel
     *                                                                                                       (seconds) instead of one-at-a-time (minutes). Falls back to $pinger.
     */
    public function __construct(private $pinger, private $sdwanPinger = null, private $batchPinger = null) {}

    /** WAN path checks (SSH to the appliance) one sweep may start; see wanPathDead(). */
    public const PATH_CHECKS_PER_SWEEP = 6;

    /** How long one path check's answer stands, so a circuit is asked at most every ~3 min. */
    private const PATH_CHECK_TTL = 170;

    private ?int $pathChecksLeft = null;

    /**
     * @param  (callable(): void)|null  $onProgress  Called after each circuit so a
     *                                               long sweep can emit a liveness heartbeat and not be mistaken for a
     *                                               hung loop (see RunsPollLoop::beat).
     */
    public function checkAll(?callable $onProgress = null): void
    {
        // Skip circuits taken out of monitoring (planned disconnect / maintenance)
        // so they don't ping or raise a false "circuit down".
        $circuits = Circuit::where('monitoring_enabled', true)->get();
        $this->pathChecksLeft = self::PATH_CHECKS_PER_SWEEP;

        // Measure every circuit's gateway loss/rtt in ONE parallel batch, so a
        // 240-circuit fleet is swept in seconds rather than minutes and no circuit
        // late in the ordering waits out the whole sweep. SD-WAN circuits are in it
        // too (their loss/latency graph); their up/down comes from the SSH-sourced
        // WAN ping, run one at a time inside probe().
        $measured = [];
        if ($this->batchPinger) {
            $ips = $circuits
                ->filter(fn (Circuit $c) => $this->isBatchable($c))
                ->pluck('monitored_ip')
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($ips) {
                $measured = ($this->batchPinger)($ips);
            }
        }

        $unmeasured = 0;
        $circuits->each(function (Circuit $circuit) use ($measured, $onProgress, &$unmeasured) {
            try {
                $result = $this->measure($circuit, $measured);

                // No measurement, no verdict — the circuit keeps its last reading and
                // its alarm state, and is flagged so the UI can say so.
                if ($result === null) {
                    $circuit->update(['last_checked_at' => now(), 'last_measured_ok' => false]);
                    $unmeasured++;
                } else {
                    $circuit->last_measured_ok = true;
                    $this->applyResult($circuit, $result);
                }
            } catch (Throwable $e) {
                Log::error("Circuit monitor failed for circuit {$circuit->id}: {$e->getMessage()}");
            }

            // Beat AFTER the circuit is done — a healthy sweep keeps the heartbeat
            // fresh; a single circuit stalling past its own timeout still lets it
            // go stale so the supervisor can restart the poller.
            if ($onProgress) {
                $onProgress();
            }
        });

        // A sweep that measured nothing is a broken collector, not a broken fleet.
        // Say so loudly — the failure that hid for hours produced no log line at all.
        if ($unmeasured > 0) {
            Log::warning("Circuit monitor: {$unmeasured} of {$circuits->count()} circuits could not be measured this sweep.");
        }
    }

    /** A circuit measured by direct ICMP (so it can go in the parallel batch). */
    private function isBatchable(Circuit $circuit): bool
    {
        // SD-WAN circuits too: their gateway ping is what feeds the loss/latency graph.
        return filled($circuit->monitored_ip);
    }

    /** Loss/rtt for one circuit: from the parallel batch if it was in it, else a probe. */
    /**
     * This circuit's reading from the batch, or null when it was never measured.
     *
     * The batch yields null for an address whose ping could not be RUN — the process
     * would not launch, or it hung and was killed. That is unmeasured. Converting it
     * to 'loss => 100' reported the circuit down, and on 15 September it took the
     * fleet with it: every launch failed, no ICMP left the host at all (proved with
     * tcpdump: not one echo request during a 70-second window), and 232 of 255
     * circuits reported down while a manual ping to the same addresses returned 0%.
     *
     * check() already refused to grade an unmeasured circuit. The sweep does not call
     * check() — it calls this — so the guard has to live here too, which is why fixing
     * only the other path changed nothing.
     */
    private function measure(Circuit $circuit, array $measured): ?array
    {
        $ip = $circuit->monitored_ip;

        return $this->probe($circuit, fn (): ?array => ! filled($ip) ? null
            : (array_key_exists($ip, $measured) ? $measured[$ip] : ($this->pinger)($ip)));
    }

    public function check(Circuit $circuit): void
    {
        $ip = $circuit->monitored_ip;
        $result = $this->probe($circuit, fn (): ?array => filled($ip) ? ($this->pinger)($ip) : null);

        // No measurement, no verdict. The circuit keeps its last reading and its alarm
        // state; the appliance's own SNMP alarms still catch a real outage, and device
        // monitoring still covers reachability. Silence here is the honest answer.
        if ($result === null) {
            $circuit->update(['last_checked_at' => now(), 'last_measured_ok' => false]);

            return;
        }

        $circuit->last_measured_ok = true;
        $this->applyResult($circuit, $result);
    }

    /** Record a measured result and drive the alarm lifecycle for one circuit. */
    private function applyResult(Circuit $circuit, array $result): void
    {
        ['loss' => $loss, 'rtt' => $responseMs] = $result;
        // 'none' = ICMP-only circuit. For an SD-WAN circuit the ping sourced out its WAN
        // decides up/down ('up'/'down'), or holds the last verdict when it could not
        // run ('unknown'); the gateway ping only feeds the loss/latency graph.
        $path = $result['path'] ?? 'none';
        $isUp = match ($path) {
            'up' => true,
            'down' => false,
            'unknown' => $circuit->status === 'up',
            default => $loss < 100,       // any reply at all = still passing traffic
        };

        // SD-WAN authority: OUR direct ICMP to a public ISP gateway is unreliable from
        // the collector's vantage (routing / ICMP filtering) — it false-DOWNed #113 while
        // the appliance's own next-hop showed wan0 reachable and the site had internet.
        // The appliance is the ground truth for its WAN, so a Nodus timeout is overridden
        // when the appliance reports that circuit's next-hop reachable.
        //
        // BUT the next-hop table is the SLOW SSH sweep (minutes stale), and a modem can
        // die while the appliance still ARPs its gateway "reachable" — #209 Winter Haven:
        // the cable modem dropped, the appliance raised LIVE SNMP gw:<ip> + wan0 link-down
        // alarms, yet the stale next-hop row still read reachable, so this override masked
        // a real outage (circuit stayed 'up', 0 alerts, topology green). SNMP is the
        // authoritative WAN signal and outranks the SSH table: only trust the next-hop when
        // the appliance is NOT itself declaring this circuit's WAN down (no live gw:/wanN/
        // IP-SLA alarm). #113 had none of those (gateway genuinely passing traffic), so it
        // still overrides correctly.
        if ($path === 'none' && ! $isUp && ! $this->applianceWanDown($circuit) && $this->applianceNextHopUp($circuit)) {
            $isUp = true;
            $loss = 0;
            $responseMs = null; // the appliance confirms traffic; we have no RTT of our own
        }

        // FALSE-HEALTHY GUARD (SNMP WAN authority outranks our ICMP): a fiber/DIA
        // circuit whose ISP routes upstream has NO gateway configured at the site, so
        // its monitored IP is ALWAYS ICMP-reachable — our ping reads "up" even during a
        // real ISP outage. When the appliance itself declares this circuit's WAN not
        // passing traffic (IP-SLA-down / wanN link-down / gateway-unreachable — the live
        // SNMP-authoritative signal), the circuit is DOWN regardless of a successful
        // ping. Without this, the false "up" propagated to the ISP down-count, the
        // dashboard, the sites list and topology — every surface reads circuits.status.
        // Only fires when the circuit has a WAN/gateway to attribute the alarm to, so a
        // plain non-SD-WAN circuit is untouched and stays purely ping-driven.
        if ($isUp && $this->applianceWanDown($circuit)) {
            $isUp = false;
            $loss = 100;
            $responseMs = null;
        }

        // FALSE-HEALTHY GUARD, NO-WITNESS CASE: silence is not health. BOTH guards
        // above ask the appliance a question, and a DEAD appliance answers neither —
        // it raises no WAN alarm, so applianceWanDown() reports "no evidence" and a
        // successful ping sails straight through. That is how #086 Lake Nona drew a
        // green wan1 while the whole site was dark: the Lumen fiber gateway is routed
        // upstream by the carrier, so it answers our ICMP from the ISP's side whether
        // or not the site has service.
        //
        // An unreachable appliance confirms NOTHING — including that its circuits are
        // up. With no appliance left to speak for the site, a collector ping proves
        // only that the ISP's router is alive, never that traffic reaches the site.
        // Absence of a signal must never be read as a good signal.
        if ($isUp && $this->siteHasNoReachableAppliance($circuit)) {
            $isUp = false;
            $loss = 100;
            $responseMs = null;
        }

        // FALSE-HEALTHY GUARD, DEAD-PATH CASE (SC181 Wilmington, 2026-12-14): the cable
        // modem and Spectrum's gateway both answered, the appliance raised no WAN, gw or
        // IP-SLA alarm, wan0 link stayed up, and yet nothing passed beyond the gateway —
        // wan0's inbound traffic fell from ~50 kbps to ~2 kbps and the appliance raised
        // "Many tunnels to remote sites are down". Our ping hits the carrier's side of
        // the gateway, so it proves the carrier's router is alive, not the site's path.
        //
        // When the site's appliance reports tunnels down, ask it the real question: ping
        // out of THIS circuit's WAN port. A measured no-reply is down. A check that could
        // not run (SSH failed, output unreadable) changes nothing — unmeasured is never down.
        if ($isUp && $this->wanPathDead($circuit)) {
            $isUp = false;
            $loss = 100;
            $responseMs = null;
        }

        if (! $isUp) {
            $loss = 100;
            $responseMs = null;
        }

        $wasUp = $circuit->status === 'up';

        $circuit->update([
            'status' => $isUp ? 'up' : 'down',
            'last_loss_pct' => $loss,
            'last_checked_at' => now(),
        ]);

        // One history point per cycle; a null response time is a timeout, which
        // the Response Time graph renders as a gap rather than a zero. loss_pct
        // records the brownout trend even while the circuit is still "up".
        CircuitMetricHistory::create([
            'circuit_id' => $circuit->id,
            'recorded_at' => now(),
            'response_time_ms' => $responseMs,
            'loss_pct' => $loss,
        ]);

        // Sustained loss (median of the recent polls, now including this one) — a
        // single dropped probe is a transient spike that recovers next cycle, so it
        // never moves the median off 0. Only loss that persists reads as degraded.
        $frequency = $this->lossFrequency($circuit);
        $circuit->update([
            'sustained_loss_pct' => $this->sustainedLoss($circuit),
            // How OFTEN, alongside how much. The median above cannot describe a circuit
            // that is intermittently fine and broken — see lossFrequency().
            ...$frequency,
        ]);

        $this->trackLossEpisode($circuit, $frequency['loss_polls_pct']);

        if ($wasUp && ! $isUp) {
            // Flap damping: if this circuit's last alert ended only moments ago, this
            // is a flap, not a fresh outage — e.g. a marginal WAN whose appliance
            // next-hop toggles reachable/unreachable across the 300s SSH sweeps, making
            // the appliance-next-hop override flip up/down and open+close every cycle.
            // Reopen that recent alert (same ticket, no new "CRITICAL DOWN" notification)
            // instead of spawning a fresh ticket + notification storm for one outage.
            $recent = $circuit->alerts()
                ->whereNotNull('ended_at')
                ->where('ended_at', '>=', now()->subMinutes(5))
                ->latest('ended_at')
                ->first();

            if ($recent) {
                $recent->update(['ended_at' => null, 'detected_loss_pct' => $loss]);
            } else {
                CircuitAlert::create([
                    'circuit_id' => $circuit->id,
                    'started_at' => now(),
                    // Reason: a brownout of partial loss just before the outage means
                    // packet loss took it down; an abrupt jump to 100% is a hard down
                    // (link/carrier). Distinguishes "flapping/lossy" from "cable cut".
                    'cause' => $this->classifyCause($circuit),
                    'detected_loss_pct' => $loss,
                ]);
            }
        }

        // Recovery is level-triggered, not edge-triggered: whenever the circuit is
        // currently passing traffic, close EVERY open alert — not only on the exact
        // down→up poll. An alert opened out-of-band (a seeded/imported legacy alarm
        // with a null cause, or one whose down-status write was later overwritten)
        // never satisfies `! $wasUp`, so an edge-only close left it hanging as a
        // false "circuit down" on the dashboard forever even though every poll read
        // 0% loss. #024 Boca (ticket 35049308) did exactly that for over a day.
        if ($isUp) {
            $circuit->alerts()
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);
        }
    }

    /**
     * Does the site's SD-WAN appliance report THIS circuit's WAN next-hop reachable?
     * That is the appliance's own view of its uplink (from `show system nexthops`) — the
     * authoritative signal when our direct gateway ping disagrees. Matched by the
     * circuit's wan_interface (wan0/wan1) or the gateway IP the next-hop table lists.
     */
    private function applianceNextHopUp(Circuit $circuit): bool
    {
        if ($circuit->site_id === null) {
            return false;
        }
        // Only trust a next-hop from an appliance that is ITSELF reachable. An
        // unreachable appliance (device-unreachable alarm) can't be polled, so its
        // next-hop table is frozen at its last-known-good state — trusting that stale
        // "reachable" held a genuinely-down circuit UP when the whole site was dead
        // (#165: appliance + switch both unreachable, collector lost the gateway ping,
        // yet the circuit read up in topology). A dead box confirms nothing.
        $edgeIds = Device::where('site_id', $circuit->site_id)->where('role', 'edgeconnect')
            ->with(['alarms' => fn ($q) => $q->live()])
            ->get()
            ->reject(fn (Device $e) => $e->isDown())
            ->pluck('id');
        if ($edgeIds->isEmpty()) {
            return false;
        }

        $wan = strtolower(trim((string) $circuit->wan_interface));
        $gw = strtolower(trim((string) ($circuit->gateway_ip ?: $circuit->monitored_ip)));

        return DeviceNextHop::whereIn('device_id', $edgeIds)
            ->where('status', '!=', 'down')
            ->get(['interface', 'ip_address'])
            ->contains(function ($nh) use ($wan, $gw) {
                $iface = strtolower(trim((string) $nh->interface));
                $ip = strtolower(trim((string) $nh->ip_address));

                return ($wan !== '' && $iface === $wan) || ($gw !== '' && $ip === $gw);
            });
    }

    /**
     * Is the site's SD-WAN appliance ITSELF declaring this circuit's WAN down right now?
     * Its live SNMP alarms are the authoritative WAN signal (90s loop) and outrank the
     * slow SSH next-hop table: a gw:<gateway> next-hop-unreachable alarm, a wanN link-down
     * alarm, or an IP-SLA-down alarm on that WAN all mean the circuit is NOT passing
     * traffic — even if a stale next-hop row still ARPs the gateway "reachable". Matched to
     * this circuit by its wan_interface (wan0/wan1) or gateway IP. When true, the
     * appliance-next-hop override is suppressed so the circuit is correctly marked down.
     */
    /**
     * Has the appliance just failed to pass traffic out of this circuit's WAN?
     *
     * Only asked under suspicion — the site's appliance has a live tunnel-down alarm —
     * because each answer costs an SSH session. Bounded per sweep and cached per
     * circuit, so a fleet-wide tunnel storm cannot stall the sweep. Never asked for a
     * circuit already measured this way (monitor_via=sdwan).
     */
    /**
     * The appliance's "DNS resolution failed for at least one of the IPSLA targets"
     * alarm. It names a WAN port, but it says one target NAME did not resolve: the
     * monitor still pings its other targets and has not gone down. It is not
     * evidence that the WAN stopped passing traffic.
     */
    public static function isIpSlaDnsNotice(string $alarmId): bool
    {
        return (bool) preg_match('/^ec:\d+:dns resolution failed\b/i', $alarmId);
    }

    private function wanPathDead(Circuit $circuit): bool
    {
        $wan = strtolower(trim((string) $circuit->wan_interface));
        if (! $this->sdwanPinger || $circuit->monitor_via === 'sdwan' || $circuit->site_id === null
            || ! preg_match('/^wan\d{1,2}$/', $wan)) {
            return false;
        }

        $edges = Device::where('site_id', $circuit->site_id)
            ->where('role', 'edgeconnect')
            ->with(['alarms' => fn ($q) => $q->live()])
            ->get();
        $suspect = $edges->contains(fn (Device $e) => $e->alarms->contains(
            fn ($a) => TunnelAlarm::isTunnel((string) $a->alarm_id) && ! TunnelAlarm::isQuality($a->description)
        ));
        if (! $suspect) {
            return false;
        }

        $key = "circuit-wanpath:{$circuit->id}";
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached === 'dead';
        }
        if ($this->pathChecksLeft !== null) {
            if ($this->pathChecksLeft <= 0) {
                return false;   // budget spent; asked on a later sweep
            }
            $this->pathChecksLeft--;
        }

        try {
            $rtt = ($this->sdwanPinger)($edges->first(), $wan, $circuit->ping_target ?: '8.8.8.8');
            $verdict = $rtt === null ? 'dead' : 'ok';
        } catch (Throwable $e) {
            Log::info("WAN path check could not run for circuit {$circuit->id}: {$e->getMessage()}");
            $verdict = 'unknown';
        }
        Cache::put($key, $verdict, self::PATH_CHECK_TTL);

        return $verdict === 'dead';
    }

    private function applianceWanDown(Circuit $circuit): bool
    {
        if ($circuit->site_id === null) {
            return false;
        }
        $edges = Device::where('site_id', $circuit->site_id)
            ->where('role', 'edgeconnect')
            // Live on the APPLIANCE, not merely un-cleared by a person: an analyst's
            // clear of a WAN alarm the box still reports must not turn the circuit up.
            ->with(['alarms' => fn ($q) => $q->live()])
            ->get();
        if ($edges->isEmpty()) {
            return false;
        }

        $wan = strtolower(trim((string) $circuit->wan_interface));                        // wan0
        $gw = strtolower(trim((string) ($circuit->gateway_ip ?: $circuit->monitored_ip)));

        return $edges->contains(fn (Device $e) => $e->alarms->contains(function ($a) use ($wan, $gw) {
            $id = strtolower((string) $a->alarm_id);
            if (self::isIpSlaDnsNotice($id)) {
                return false;
            }

            // Next-hop unreachable for this circuit's gateway (ec:<t>:gw:<ip>).
            if ($gw !== '' && str_contains($id, ':gw:'.$gw)) {
                return true;
            }
            // WAN link-down (ec:<t>:wanN) or IP-SLA-down ("…on Port wanN…") on this WAN.
            if ($wan !== '' && (str_contains($id, ':'.$wan) || str_contains($id, 'port '.$wan))) {
                return true;
            }

            return false;
        }));
    }

    /**
     * Has this circuit's site lost EVERY appliance that could speak for it?
     *
     * The two guards above both need the appliance alive to answer: one reads its
     * next-hop table, the other its live SNMP alarms. When every appliance at the
     * site carries a device-unreachable alarm there is no witness left, so nothing
     * can corroborate a successful collector ping — and on an upstream-routed
     * fiber/DIA gateway that ping succeeds from the carrier's side regardless of
     * whether the site has service.
     *
     * A site with NO appliance at all is a different thing entirely: a plain ICMP
     * circuit has only ever had its own ping, and must stay purely ping-driven or
     * every appliance-less circuit in the fleet would false-DOWN.
     */
    private function siteHasNoReachableAppliance(Circuit $circuit): bool
    {
        if ($circuit->site_id === null) {
            return false;
        }

        $edges = Device::where('site_id', $circuit->site_id)
            ->where('role', 'edgeconnect')
            ->with(['alarms' => fn ($q) => $q->live()])
            ->get();

        if ($edges->isEmpty()) {
            return false;
        }

        return $edges->every(fn (Device $e) => $e->isDown());
    }

    /**
     * Median loss over the last few polls. The median (not the average) rejects a
     * lone spike: [0,0,0,0,20] → 0, while genuinely lossy [0,20,20,20,40] → 20.
     */
    /**
     * How often this circuit has been losing packets, and how bad it gets.
     *
     * The median of five polls answers "how bad is this usually", and a flapping
     * circuit has no usually. #037's DIA lost packets on 96 of 206 polls in a day, up
     * to 90% at a time, and the median stayed 0 the whole way — fewer than three polls
     * in any five were lossy, so the middle value never moved. The app called it up
     * with no loss while half of every probe set was dropping.
     *
     * A wider window than the median's, so a genuinely occasional drop still reads as
     * occasional: twenty polls is roughly twenty minutes at the 60s cadence.
     *
     * @return array{loss_polls_pct: int, loss_peak_pct: int}
     */
    private function lossFrequency(Circuit $circuit): array
    {
        $recent = $circuit->metricHistory()
            ->latest('recorded_at')
            ->take(self::LOSS_WINDOW_POLLS)
            ->pluck('loss_pct')
            ->filter(fn ($l) => $l !== null)
            ->map(fn ($l) => (int) $l);

        if ($recent->isEmpty()) {
            return ['loss_polls_pct' => 0, 'loss_peak_pct' => 0];
        }

        $lossy = $recent->filter(fn (int $l) => $l > 0)->count();

        return [
            'loss_polls_pct' => (int) round($lossy / $recent->count() * 100),
            'loss_peak_pct' => (int) $recent->max(),
        ];
    }

    /**
     * Mark when a loss episode starts and ends, and capture the path while it is on.
     *
     * "Since when?" is the carrier's first question and there was no answer — the
     * history held it, nothing read it. degraded_since is written at the CROSSING, not
     * reconstructed later, so it is a record of when the poller saw it begin.
     *
     * The path probe runs at the same moment for the same reason: a trace taken while
     * the loss is happening names the hop; one taken after the carrier fixed it proves
     * nothing. Re-captured every PROBE_INTERVAL_MINUTES while the episode lasts, so a
     * path that changes mid-episode is seen changing — but never so often that the
     * poller spends its cycle tracing instead of polling.
     */
    private function trackLossEpisode(Circuit $circuit, int $lossPollsPct): void
    {
        $degraded = $lossPollsPct >= self::LOSSY_POLLS_DEGRADED_PCT;

        if ($degraded && $circuit->degraded_since === null) {
            $circuit->update(['degraded_since' => now()]);
            $this->captureAutoPath($circuit);
            $this->confirmLoss($circuit);
        } elseif ($degraded) {
            $this->confirmLoss($circuit);
            $last = $circuit->pathProbes()->where('trigger', 'auto')->value('ran_at');
            // Carbon 3's diff is SIGNED: now()->diffInMinutes($past) is negative, so the
            // naive comparison never fired and a circuit degraded for days kept its
            // first trace forever — exactly the stale evidence the feature exists to
            // avoid. Diff forward from the earlier instant.
            if ($last === null || $last->diffInMinutes(now()) >= self::PROBE_INTERVAL_MINUTES) {
                $this->captureAutoPath($circuit);
            }
        } elseif (! $degraded && $circuit->degraded_since !== null) {
            $circuit->update(['degraded_since' => null]);
        }
    }

    /**
     * Path probes in flight this sweep. A fleet-wide event must not become a fleet-wide
     * trace: on 15 September 233 circuits crossed into loss at once and each dispatched
     * an mtr, whose combined load pushed the sweep's own pings past their timeout — and
     * a timed-out ping then read as a down circuit, degrading more circuits still. The
     * diagnostic fed the fault it was diagnosing.
     */
    private int $probesThisSweep = 0;

    /**
     * Beyond this many auto-probes in one sweep, stop. If a third of the fleet just went
     * lossy, the answer is not in a traceroute — it is something shared, and the carrier
     * correlation already names it without spending the collector on it.
     */
    private const MAX_AUTO_PROBES_PER_SWEEP = 8;

    /** Called at the top of each sweep so the cap is per-sweep, not per-process. */
    public function beginSweep(): void
    {
        $this->probesThisSweep = 0;
        $this->confirmsThisSweep = 0;
    }

    /**
     * Ask the site's appliance whether the loss is on the circuit.
     *
     * This poller pings the carrier's gateway from the NOC, across whatever carriers lie
     * between; loss there is not loss on the circuit. The appliance pings out the
     * circuit's own WAN port with another WAN as the control, and only its answer makes
     * the episode something to act on.
     *
     * Production gear, so tightly bounded: one automatic test at a time fleet-wide, one
     * started per sweep, one per circuit per CONFIRM_RETRY_MINUTES, none during a
     * fleet-wide event, and none once the circuit's loss is confirmed.
     */
    private function confirmLoss(Circuit $circuit): void
    {
        if (! $this->autoConfirmLoss || $this->confirmsThisSweep >= 1
            || ! in_array($circuit->loss_standing, ['pending', 'refuted', 'local'], true)) {
            return;
        }
        try {
            CircuitLossTest::expireStale();
            if (CircuitLossTest::where('status', 'running')->exists()
                || CircuitLossTest::where('circuit_id', $circuit->id)->where('created_at', '>=', now()->subMinutes(self::CONFIRM_RETRY_MINUTES))->exists()
                || Circuit::where('degraded_since', '>=', now()->subMinutes(self::CONFIRM_RETRY_MINUTES))->where('status', 'up')->count() > self::CONFIRM_MAX_EPISODES) {
                return;
            }
            $this->confirmsThisSweep++;
            $test = CircuitLossTest::create([
                'circuit_id' => $circuit->id, 'status' => 'running', 'rounds_total' => CircuitLossTester::ROUNDS,
                'requested_by_name' => 'Nodus (automatic)', 'started_at' => now(),
            ]);
            RunCircuitLossTest::dispatch($test->id);
        } catch (Throwable $e) {
            // Confirmation is context; it must never fail the poll.
            Log::warning("Loss confirmation could not start for circuit {$circuit->id}: {$e->getMessage()}");
        }
    }

    private function captureAutoPath(Circuit $circuit): void
    {
        if (! $this->capturePaths) {
            return;
        }

        if ($this->probesThisSweep >= self::MAX_AUTO_PROBES_PER_SWEEP) {
            return;
        }
        $this->probesThisSweep++;

        if ($this->prober === null) {
            // The sweep dispatches and moves on. The seconds the trace takes are the
            // worker's, not the poll loop's.
            ProbeCircuitPath::dispatch($circuit->id, 'auto');

            return;
        }

        // A trace that fails must never fail the poll. The circuit's own reading is
        // the thing that matters; the path is context.
        try {
            $this->prober->probe($circuit, 'auto');
        } catch (Throwable $e) {
            Log::warning("Path probe failed for circuit {$circuit->id}: {$e->getMessage()}");
        }
    }

    private function sustainedLoss(Circuit $circuit): int
    {
        $recent = $circuit->metricHistory()
            ->latest('recorded_at')
            ->take(5)
            ->pluck('loss_pct')
            ->filter(fn ($l) => $l !== null)
            ->map(fn ($l) => (int) $l)
            ->sort()
            ->values();

        if ($recent->isEmpty()) {
            return 0;
        }

        $mid = intdiv($recent->count(), 2);

        return $recent->count() % 2
            ? (int) $recent[$mid]
            : (int) round(($recent[$mid - 1] + $recent[$mid]) / 2);
    }

    /**
     * Was this outage a hard down or the tail of a packet-loss brownout? Look at
     * the cycles just BEFORE this one (the point recording 100% is already saved):
     * any recent partial loss (1–99%) means loss was building → 'packet_loss';
     * otherwise the circuit dropped straight from clean to dead → 'hard_down'.
     */
    private function classifyCause(Circuit $circuit): string
    {
        $recent = $circuit->metricHistory()
            ->latest('recorded_at')
            ->skip(1)->take(3)          // skip the just-saved 100% point
            ->pluck('loss_pct');

        $brownout = $recent->contains(fn ($l) => $l !== null && $l > 0 && $l < 100);

        return $brownout ? 'packet_loss' : 'hard_down';
    }

    /**
     * Reachability probe for a circuit.
     *
     * ICMP circuits: the gateway ping is the whole answer.
     *
     * SD-WAN circuits ("sdwan"): the Silver Peak pings out the circuit's own WAN, and
     * THAT decides up/down — it is the only proof the line passes traffic. The gateway
     * on the carrier's side answers whether or not the site has service (SC181,
     * 2026-12-14), and the usable IP sits behind the Silver Peak. The gateway ping still
     * runs every sweep, for packet loss and latency on the graph.
     *
     * @param  callable(): (array{loss:int, rtt:?float}|null)  $gateway
     * @return array{loss:int, rtt:?float, path?:string}|null
     */
    private function probe(Circuit $circuit, callable $gateway): ?array
    {
        // A pinger that returns null did not MEASURE 100% loss — it failed to complete:
        // the process would not launch, or it hung and was killed at its timeout. Those
        // are unmeasured, and unmeasured must read as neither healthy nor broken.
        //
        // Converting that to 'loss => 100' reported the circuit down, and on 15 September
        // it took the whole fleet with it: queued path probes loaded the host, pings began
        // exceeding their 15s timeout, and every killed ping became a down circuit — 232
        // of 255 at once, across every carrier, while all 304 devices stayed reachable and
        // not one appliance raised a WAN alarm. A genuinely dead circuit still returns a
        // real reading (ping itself prints '100% packet loss'), so nothing is lost by
        // refusing to invent one.
        if ($circuit->monitor_via !== 'sdwan' || ! $this->sdwanPinger) {
            return $gateway();
        }

        $edge = Device::where('site_id', $circuit->site_id)
            ->where('role', 'edgeconnect')
            ->first();

        // Misconfigured (no Silver Peak or no WAN chosen) — fall back to ICMP so
        // the circuit is still watched rather than silently unmonitored.
        if (! $edge || ! $circuit->wan_interface) {
            return $gateway();
        }

        // The verdict circuits:paths recorded (appliances asked in parallel), when it is
        // fresh. Otherwise ask inline — bounded per sweep, so a stopped path loop with a
        // whole fleet on SD-WAN cannot turn the sweep into 250 SSH sessions in a row; a
        // circuit past the budget holds its state this sweep.
        $pathRtt = null;
        if ($cached = CircuitPathChecker::fresh($circuit->id)) {
            ['path' => $path, 'rtt' => $pathRtt] = $cached;
        } elseif ($this->pathChecksLeft !== null && $this->pathChecksLeft <= 0) {
            $path = 'unknown';
        } else {
            if ($this->pathChecksLeft !== null) {
                $this->pathChecksLeft--;
            }
            // The pinger returns null only for a MEASURED no-reply; it throws when it
            // could not ask (SSH down, unreadable output). Not asking is unmeasured.
            try {
                $pathRtt = ($this->sdwanPinger)($edge, $circuit->wan_interface, $circuit->ping_target ?: '8.8.8.8');
                $path = $pathRtt === null ? 'down' : 'up';
            } catch (Throwable $e) {
                Log::info("SD-WAN ping could not run for circuit {$circuit->id}: {$e->getMessage()}");
                $path = 'unknown';
            }
        }

        $gw = $gateway();
        if ($gw === null) {
            // No gateway reading: the path answer alone, or nothing at all.
            return $path === 'unknown' ? null : ['loss' => $path === 'up' ? 0 : 100, 'rtt' => $pathRtt, 'path' => $path];
        }
        // The path passes traffic but the gateway ignores our ICMP (DHCP behind NAT):
        // that is a filtered gateway, not loss on the line.
        if ($path === 'up' && $gw['loss'] >= 100) {
            return ['loss' => 0, 'rtt' => $pathRtt, 'path' => $path];
        }

        return ['loss' => $gw['loss'], 'rtt' => $gw['rtt'], 'path' => $path];
    }
}
