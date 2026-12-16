<?php

namespace App\Services;

use App\Models\Circuit;
use App\Models\CircuitLossTest;
use App\Models\Device;
use App\Support\SshSession;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * A loss test a carrier cannot wave away.
 *
 * The regular check sends three pings a pass: enough for up or down, far too few to
 * prove "15% loss". And when Lumen is shown loss measured from our collector it answers
 * "probably ICMP filtered on your side" (445452025, 2026-12-14). So this pings from the
 * site's own SD-WAN appliance, out the circuit's own WAN port:
 *
 *   circuit WAN  -> the carrier's gateway   (is the first hop already losing?)
 *   circuit WAN  -> an internet address     (is the path through the carrier losing?)
 *   another WAN  -> the same address        (the control: same appliance, same minute)
 *
 * Loss on the circuit's WAN with none on the control is not a filter on our side: both
 * leave the same appliance under the same policy.
 *
 * Bounded on purpose: ROUNDS sessions of COUNT pings each, the exact command the
 * regular check already runs on every appliance, so one test is a few minutes of light
 * ICMP and never an open-ended ping on a production device.
 */
class CircuitLossTester
{
    public const ROUNDS = 10;

    public const COUNT = 5;

    /** @param  callable(Device, list<string>): array<string, string>  $ssh  command => output */
    public function __construct(private $ssh) {}

    public static function forProduction(): self
    {
        return new self(fn (Device $d, array $commands): array => SshSession::run($d, $commands));
    }

    /**
     * What will be pinged, from which appliance.
     *
     * @return array{edge: Device, legs: list<array{key: string, label: string, wan: string, target: string, command: string}>}
     *
     * @throws RuntimeException in plain words when this circuit cannot be tested this way
     */
    public static function plan(Circuit $circuit): array
    {
        $wan = strtolower(trim((string) $circuit->wan_interface));
        if (! preg_match('/^wan\d{1,2}\z/', $wan)) {
            throw new RuntimeException('This circuit has no SD-WAN WAN port set (wan0, wan1, ...), so it cannot be tested from the appliance.');
        }
        $edge = $circuit->site_id
            ? Device::where('role', 'edgeconnect')->where('site_id', $circuit->site_id)->orderBy('id')->first()
            : null;
        if (! $edge) {
            throw new RuntimeException('This site has no SD-WAN appliance in Nodus to run the test from.');
        }

        // The far target must be neutral. Some circuits ping their own gateway as their
        // target (#049, 2026-12-14): then "through the carrier" and the control from the
        // other WAN both pinged the suspect's own router, both lost half, and the verdict
        // blamed our side. A gateway that drops pings says nothing about the path.
        $own = array_filter([$circuit->gateway_ip, $circuit->monitored_ip]);
        $internet = filter_var($circuit->ping_target, FILTER_VALIDATE_IP) && ! in_array($circuit->ping_target, $own, true)
            ? $circuit->ping_target : '8.8.8.8';
        $isp = $circuit->isp_name ?: 'carrier';
        $legs = [];
        if (filter_var($circuit->gateway_ip, FILTER_VALIDATE_IP) && $circuit->gateway_ip !== $internet) {
            $legs[] = ['key' => 'gateway', 'label' => "{$wan} to {$circuit->gateway_ip} ({$isp} gateway)", 'wan' => $wan, 'target' => $circuit->gateway_ip];
        }
        $legs[] = ['key' => 'internet', 'label' => "{$wan} to {$internet} (through {$isp})", 'wan' => $wan, 'target' => $internet];

        // The control: another working WAN on the same appliance.
        $other = Circuit::where('site_id', $circuit->site_id)->where('id', '!=', $circuit->id)
            ->where('monitoring_enabled', true)->where('status', 'up')->orderBy('id')->get()
            ->first(fn (Circuit $c) => preg_match('/^wan\d{1,2}\z/', strtolower(trim((string) $c->wan_interface)))
                && strtolower(trim((string) $c->wan_interface)) !== $wan);
        if ($other) {
            $w = strtolower(trim((string) $other->wan_interface));
            $legs[] = ['key' => 'control', 'label' => "Control, not this circuit: {$w} (".($other->isp_name ?: 'other circuit').") to {$internet}", 'wan' => $w, 'target' => $internet];
        }

        foreach ($legs as &$leg) {
            $leg['command'] = (string) CircuitPathChecker::command($leg['wan'], $leg['target'], self::COUNT);
        }

        return ['edge' => $edge, 'legs' => $legs];
    }

    public function run(CircuitLossTest $test): void
    {
        $circuit = $test->circuit;
        try {
            $plan = self::plan($circuit);
        } catch (Throwable $e) {
            $test->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 300), 'finished_at' => now()]);

            return;
        }
        $edge = $plan['edge'];
        $legs = array_map(fn ($l) => $l + ['sent' => 0, 'received' => 0, 'unread' => 0, 'rtt_sum' => 0.0, 'rtt_ms' => null, 'loss_pct' => null], $plan['legs']);
        $test->update(['device_id' => $edge->id, 'device_name' => $edge->name, 'rounds_total' => self::ROUNDS, 'results' => $legs]);

        $failedInARow = 0;
        $lastError = null;
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            try {
                $out = ($this->ssh)($edge, array_column($legs, 'command'));
                $failedInARow = 0;
            } catch (Throwable $e) {
                $out = [];
                $lastError = $e->getMessage();
                $failedInARow++;
            }
            foreach ($legs as &$leg) {
                $text = (string) ($out[$leg['command']] ?? '');
                if (preg_match('/(\d+)\s+packets\s+transmitted,\s*(\d+)\s+(?:packets\s+)?received/i', $text, $m) && (int) $m[1] > 0) {
                    $leg['sent'] += (int) $m[1];
                    $leg['received'] += min((int) $m[1], (int) $m[2]);
                    if ((int) $m[2] > 0 && preg_match('/=\s*[\d.]+\/([\d.]+)\/[\d.]+/', $text, $a)) {
                        $leg['rtt_sum'] += (float) $a[1] * (int) $m[2];
                    }
                } else {
                    // Not an answer either way: never counted as loss.
                    $leg['unread']++;
                }
                $leg['loss_pct'] = $leg['sent'] > 0 ? round((1 - $leg['received'] / $leg['sent']) * 100, 1) : null;
                $leg['rtt_ms'] = $leg['received'] > 0 && $leg['rtt_sum'] > 0 ? round($leg['rtt_sum'] / $leg['received'], 1) : null;
            }
            unset($leg);
            $test->update(['rounds_done' => $round, 'results' => $legs]);
            // The appliance is not answering SSH: stop asking.
            if ($failedInARow >= 3) {
                break;
            }
        }

        $measured = array_sum(array_column($legs, 'sent')) > 0;
        $test->update([
            'status' => $measured ? 'done' : 'failed',
            'error' => $measured ? null : Str::limit('The appliance gave no readable ping result'.($lastError ? ': '.$lastError : '.'), 300),
            'finished_at' => now(),
        ]);
        $this->record($test->fresh('circuit'));
    }

    /**
     * Keep the conclusion on the circuit: it decides whether loss seen from the NOC is
     * called the circuit's own. Within one loss episode a finding of loss stands: the
     * loss is intermittent, and a clean test twenty minutes later does not unsay it.
     */
    private function record(CircuitLossTest $test): void
    {
        $verdict = self::verdict($test);
        $circuit = $test->circuit;
        if (! $verdict || ! $circuit) {
            return;
        }
        $found = in_array($circuit->loss_verdict, ['carrier', 'local', 'unconfirmed'], true)
            && $circuit->degraded_since !== null && $circuit->loss_verdict_at !== null
            && $circuit->loss_verdict_at >= $circuit->degraded_since;
        if ($found && in_array($verdict['code'], ['clean', 'gateway_only'], true)) {
            return;
        }
        $circuit->update(['loss_verdict' => $verdict['code'], 'loss_verdict_at' => now()]);
    }

    /** The latest test that measured loss on the circuit: the one to quote to a carrier. */
    public static function evidence(Circuit $circuit): ?CircuitLossTest
    {
        return CircuitLossTest::with('circuit')->where('circuit_id', $circuit->id)->where('status', 'done')
            ->when($circuit->degraded_since, fn ($q) => $q->where('created_at', '>=', $circuit->degraded_since))
            ->latest('id')->limit(10)->get()
            ->first(fn (CircuitLossTest $t) => in_array(self::verdict($t)['code'] ?? null, ['carrier', 'unconfirmed'], true));
    }

    /** The latest finished test on the circuit, if one ran in the last day: whatever it found. */
    public static function recent(Circuit $circuit): ?CircuitLossTest
    {
        return CircuitLossTest::with('circuit')->where('circuit_id', $circuit->id)->where('status', 'done')
            ->where('created_at', '>=', now()->subDay())->latest('id')->get()
            ->first(fn (CircuitLossTest $t) => self::summary($t) !== '');
    }

    /** Lost packets below this share are noise: one lost ping in fifty is 2%. */
    private const LOSSY_PCT = 4.0;

    /**
     * What the numbers mean and whose move it is. The control decides it: it left the
     * same appliance, under the same policy, in the same minutes.
     *
     *   carrier       loss through the circuit, none on the control: the carrier's to fix
     *   local         loss on both: ours to rule out first; nothing goes to the carrier
     *   unconfirmed   loss through the circuit, no second WAN to compare with
     *   gateway_only  only the gateway's own replies were lost; traffic through it was not
     *   clean         no loss while the test ran
     *
     * @return array{code: string, text: string, send: bool}|null null until measured
     */
    public static function verdict(CircuitLossTest $test): ?array
    {
        $legs = collect($test->results ?? [])->filter(fn ($l) => ($l['sent'] ?? 0) > 0)->keyBy('key');
        $main = $legs->get('internet');
        if (! $main || $test->status !== 'done') {
            return null;
        }
        $lossy = fn (?array $l) => $l !== null && (float) $l['loss_pct'] >= self::LOSSY_PCT;
        $isp = $test->circuit?->isp_name ?: 'the carrier';
        $control = $legs->get('control');

        // Both lossy, and the control at least half as bad: shared. A control that lost a
        // little while the circuit lost most of its packets is still the circuit's fault.
        if ($lossy($main) && $lossy($control) && (float) $control['loss_pct'] * 2 >= (float) $main['loss_pct']) {
            return ['code' => 'local', 'send' => false, 'text' => 'Both WANs lost packets at the same time. That points at our side: the appliance, the site LAN or power, or the test address. Rule that out first. Do not send this to '.$isp.'.'];
        }
        if ($lossy($main) && $control) {
            $other = (float) $control['loss_pct'] > 0 ? "lost only {$control['loss_pct']}% against {$main['loss_pct']}% here" : 'lost nothing';

            // Fiber is handed to our CPE at layer 2 and routed upstream. A cable modem is
            // the carrier's own router at the premises: layer 3 ends at the site.
            $where = match ($test->circuit?->circuit_type) {
                'fiber' => "{$isp} hands this circuit to our CPE at layer 2 and routes upstream of it, so the loss is in {$isp}'s network or its local carrier's.",
                'cable' => "{$isp}'s modem at the site is the gateway for this circuit, so the loss is in that modem, the cable line into the building, or {$isp}'s network behind it.",
                default => "The loss is in {$isp}'s network.",
            };

            return ['code' => 'carrier', 'send' => true, 'text' => "Loss is on this circuit. The other WAN left the same appliance at the same time and {$other}, so it is not our equipment or an ICMP filter on our side. {$where} {$isp} needs to investigate."];
        }
        if ($lossy($main)) {
            return ['code' => 'unconfirmed', 'send' => true, 'text' => "Loss on this circuit, but this site has no second working WAN to compare with. Check the appliance and the site first; if they are sound, this is evidence for {$isp}."];
        }
        if ($lossy($legs->get('gateway'))) {
            return ['code' => 'gateway_only', 'send' => false, 'text' => "Only the gateway's own replies were lost; traffic passing through it lost nothing. A router answers pings to itself at low priority. This is not a fault and not evidence for {$isp}."];
        }

        return ['code' => 'clean', 'send' => false, 'text' => "No loss on this circuit while the test ran. Loss shown elsewhere in Nodus for this circuit is measured from the NOC, which reaches {$isp}'s gateway across a different carrier, so it is not proof against {$isp}. Run this test again while the loss is happening before contacting {$isp}."];
    }

    /** The result in words a carrier can be sent. Empty until something was measured. */
    public static function summary(CircuitLossTest $test): string
    {
        $legs = collect($test->results ?? [])->filter(fn ($l) => ($l['sent'] ?? 0) > 0);
        if ($legs->isEmpty()) {
            return '';
        }
        $tz = config('app.display_timezone', 'America/New_York');
        $when = $test->started_at?->copy()->timezone($tz)->format('Y-m-d H:i').($test->finished_at ? '-'.$test->finished_at->copy()->timezone($tz)->format('H:i T') : '');
        $lines = ['Loss test from our SD-WAN appliance'.($test->device_name ? " ({$test->device_name})" : '').", {$when}.",
            'ICMP sent by the appliance itself, out the WAN port named on each line:'];
        foreach ($legs as $l) {
            $lines[] = "- {$l['label']}: {$l['sent']} sent, {$l['received']} received, {$l['loss_pct']}% loss"
                .($l['rtt_ms'] !== null ? ", average {$l['rtt_ms']} ms" : '');
        }
        if (($v = self::verdict($test)) && $v['code'] === 'carrier') {
            $lines[] = $v['text'];
        }

        return implode("\n", $lines);
    }
}
