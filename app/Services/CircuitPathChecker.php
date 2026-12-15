<?php

namespace App\Services;

use App\Models\Circuit;
use App\Models\CircuitPathMetric;
use App\Models\Device;
use App\Support\SshSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Does each SD-WAN circuit pass traffic? Asked of the site's Silver Peak: ping out the
 * circuit's own WAN port (SC181, 2026-12-14 — the carrier gateway answered while the
 * line passed nothing). One SSH session per appliance pings all of its WANs; the
 * `circuits:paths` loop runs appliances in parallel and the circuit sweep reads the
 * verdicts from the cache, so SSH never sits inside the one-minute sweep.
 *
 * Verdict per circuit: 'up' (a reply), 'down' (a measured no-reply), 'unknown' (could
 * not ask — SSH failed, output unreadable). Unknown is never down.
 *
 * Every circuit with a wanN port at a Silver Peak site is measured, and its loss and
 * latency kept in circuit_path_metrics for graphs and anomalies. Only circuits set to
 * monitor_via=sdwan take their up/down from the verdict; for the rest it is an
 * observation, so a fault past the carrier's gateway still shows somewhere.
 */
class CircuitPathChecker
{
    public const KEY = 'circuit-path:';

    /** How long a verdict is trusted by the circuit sweep. */
    public const FRESH_SECONDS = 300;

    /** @param  callable(Device, list<string>): array<string, string>  $ssh  command => output */
    public function __construct(private $ssh) {}

    public static function forProduction(): self
    {
        return new self(fn (Device $d, array $commands): array => SshSession::run($d, $commands));
    }

    /**
     * Circuits measured this way, by the appliance that measures them (the site's
     * first EdgeConnect, as CircuitMonitor::probe picks it). Any monitored circuit with
     * a plain wanN port, whatever its monitor_via.
     *
     * @return array<int, Collection<int, Circuit>> edge id => circuits
     */
    public static function circuitsByEdge(): array
    {
        $circuits = Circuit::where('monitoring_enabled', true)
            ->whereNotNull('site_id')->get()
            ->filter(fn (Circuit $c) => preg_match('/^wan\d{1,2}$/', strtolower(trim((string) $c->wan_interface))));
        $edges = Device::where('role', 'edgeconnect')->whereIn('site_id', $circuits->pluck('site_id')->unique())
            ->orderBy('id')->get()->unique('site_id')->keyBy('site_id');

        $out = [];
        foreach ($circuits as $c) {
            if ($edge = $edges->get($c->site_id)) {
                $out[$edge->id] = ($out[$edge->id] ?? collect())->push($c);
            }
        }

        return $out;
    }

    /** Ask one appliance about each of its circuits, in one SSH session, and record the answers. */
    public function checkEdge(Device $edge, Collection $circuits): void
    {
        $commands = [];
        foreach ($circuits as $c) {
            $commands[$c->id] = self::command(strtolower(trim((string) $c->wan_interface)), $c->ping_target ?: '8.8.8.8');
        }
        $commands = array_filter($commands);

        try {
            $outputs = ($this->ssh)($edge, array_values(array_unique($commands)));
        } catch (Throwable $e) {
            Log::info("Circuit path check could not reach device {$edge->id}: ".Str::limit($e->getMessage(), 200));
            $outputs = [];
        }

        foreach ($circuits as $c) {
            $cmd = $commands[$c->id] ?? null;
            $verdict = ['path' => 'unknown', 'rtt' => null];
            $stats = null;
            if ($cmd !== null && array_key_exists($cmd, $outputs)) {
                try {
                    $stats = self::parseStats((string) $outputs[$cmd]);
                    $verdict = ['path' => $stats['rtt'] === null ? 'down' : 'up', 'rtt' => $stats['rtt']];
                } catch (Throwable) {
                    // unreadable output: unknown
                }
            }
            self::record($c->id, $verdict['path'], $verdict['rtt']);
            if ($stats !== null && $stats['loss'] !== null) {
                CircuitPathMetric::create(['circuit_id' => $c->id, 'recorded_at' => now(), 'loss_pct' => $stats['loss'], 'rtt_ms' => $stats['rtt']]);
            }
        }
    }

    /** The CLI command, or null for anything that is not a plain wanN and an IP. */
    public static function command(string $wan, string $target, int $count = 3): ?string
    {
        if (! preg_match('/^wan\d{1,2}\z/', $wan) || ! filter_var($target, FILTER_VALIDATE_IP)) {
            return null;
        }

        // Bounded: EdgeConnect's ping runs until Ctrl-C (SC181, 2026-12-14), so the
        // unbounded form only ever returned its header before the SSH read timed out —
        // every check read "unknown" and a dead WAN stayed up.
        return 'ping -c '.max(1, min(10, $count))." -W 2 -I {$wan} {$target}";
    }

    /**
     * RTT (ms) on any reply, null for a MEASURED no-reply. Throws when the output says
     * neither — an error message must never read as an outage.
     */
    public static function parsePing(string $text): ?float
    {
        return self::parseStats($text)['rtt'];
    }

    /**
     * Loss (%) and RTT (ms; the summary's average, else the first reply's) of one ping
     * run. rtt is null for a measured no-reply; loss is null when the output was cut
     * before its statistics. Throws when the output says neither.
     *
     * @return array{loss: ?float, rtt: ?float}
     */
    public static function parseStats(string $text): array
    {
        $loss = preg_match('/([\d.]+)%\s+packet loss/i', $text, $l) ? (float) $l[1] : null;
        $received = preg_match('/(\d+)\s+(?:packets\s+)?received/i', $text, $m) ? (int) $m[1] : null;
        if ($loss === null && $received !== null && preg_match('/(\d+)\s+packets\s+transmitted/i', $text, $tx) && (int) $tx[1] > 0) {
            $loss = round((1 - $received / (int) $tx[1]) * 100, 2);
        }
        $avg = preg_match('/=\s*[\d.]+\/([\d.]+)\/[\d.]+/', $text, $a) ? (float) $a[1] : null;

        if (preg_match('/bytes from/i', $text)) {
            $first = preg_match('/time[=<]\s*([\d.]+)\s*ms/i', $text, $t) ? (float) $t[1] : 0.0;

            return ['loss' => $loss, 'rtt' => $avg ?? $first];
        }
        if ($received === 0 || ($loss !== null && $loss >= 100)) {
            return ['loss' => 100.0, 'rtt' => null];
        }
        if ($received > 0) {
            return ['loss' => $loss, 'rtt' => $avg ?? 0.0];
        }

        throw new \RuntimeException('Unreadable ping output: '.Str::limit(trim($text), 120));
    }

    public static function record(int $circuitId, string $path, ?float $rtt): void
    {
        Cache::put(self::KEY.$circuitId, ['path' => $path, 'rtt' => $rtt, 'at' => now()->getTimestamp()], self::FRESH_SECONDS * 2);
    }

    /** @return array{path: string, rtt: ?float, at: int}|null a verdict young enough to use */
    public static function fresh(int $circuitId): ?array
    {
        $v = Cache::get(self::KEY.$circuitId);

        return is_array($v) && ($v['at'] ?? 0) >= now()->getTimestamp() - self::FRESH_SECONDS ? $v : null;
    }

    /**
     * After a cycle: if most WANs that answered say "down" at once while their
     * appliances answered SSH, distrust the cycle (15 September: a host-side fault
     * read as 232 dead circuits). Those verdicts become unknown, so nothing flips.
     *
     * @param  list<int>  $circuitIds  circuits checked this cycle
     */
    public static function guardStorm(array $circuitIds, int $since): bool
    {
        $down = [];
        $measured = 0;
        foreach ($circuitIds as $id) {
            $v = Cache::get(self::KEY.$id);
            if (! is_array($v) || ($v['at'] ?? 0) < $since || $v['path'] === 'unknown') {
                continue;
            }
            $measured++;
            if ($v['path'] === 'down') {
                $down[] = $id;
            }
        }
        if ($measured < 10 || count($down) * 2 <= $measured) {
            return false;
        }

        Log::warning('Circuit path check: '.count($down)." of {$measured} WANs read dead in one cycle — not trusted, treated as unmeasured.");
        foreach ($down as $id) {
            self::record($id, 'unknown', null);
        }
        // Their graph points from this cycle are the same untrusted reading.
        CircuitPathMetric::whereIn('circuit_id', $down)->where('recorded_at', '>=', \Illuminate\Support\Carbon::createFromTimestamp($since))
            ->where('loss_pct', '>=', 100)->delete();

        return true;
    }
}
