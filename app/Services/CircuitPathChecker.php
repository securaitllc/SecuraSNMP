<?php

namespace App\Services;

use App\Models\Circuit;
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
     * first EdgeConnect, as CircuitMonitor::probe picks it).
     *
     * @return array<int, Collection<int, Circuit>> edge id => circuits
     */
    public static function circuitsByEdge(): array
    {
        $circuits = Circuit::where('monitoring_enabled', true)->where('monitor_via', 'sdwan')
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
            if ($cmd !== null && array_key_exists($cmd, $outputs)) {
                try {
                    $rtt = self::parsePing((string) $outputs[$cmd]);
                    $verdict = ['path' => $rtt === null ? 'down' : 'up', 'rtt' => $rtt];
                } catch (Throwable) {
                    // unreadable output: unknown
                }
            }
            self::record($c->id, $verdict['path'], $verdict['rtt']);
        }
    }

    /** The CLI command, or null for anything that is not a plain wanN and an IP. */
    public static function command(string $wan, string $target): ?string
    {
        if (! preg_match('/^wan\d{1,2}$/', $wan) || ! filter_var($target, FILTER_VALIDATE_IP)) {
            return null;
        }

        // Bounded: EdgeConnect's ping runs until Ctrl-C (SC181, 2026-12-14), so the
        // unbounded form only ever returned its header before the SSH read timed out —
        // every check read "unknown" and a dead WAN stayed up.
        return "ping -c 3 -W 2 -I {$wan} {$target}";
    }

    /**
     * RTT (ms) on any reply, null for a MEASURED no-reply. Throws when the output says
     * neither — an error message must never read as an outage.
     */
    public static function parsePing(string $text): ?float
    {
        if (preg_match('/bytes from/i', $text)) {
            return preg_match('/time[=<]\s*([\d.]+)\s*ms/i', $text, $t) ? (float) $t[1] : 0.0;
        }
        $received = preg_match('/(\d+)\s+(?:packets\s+)?received/i', $text, $m) ? (int) $m[1] : null;
        if ($received === 0 || preg_match('/\b100(?:\.0+)?%\s+packet loss/i', $text)) {
            return null;
        }
        if ($received > 0) {
            return 0.0;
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

        return true;
    }
}
