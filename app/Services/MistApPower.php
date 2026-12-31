<?php

namespace App\Services;

use App\Models\ApPowerReading;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads what each access point reports about its own power from the Juniper Mist
 * cloud: where its power comes from, and what the switch it hears has allocated.
 *
 * It is the second witness for PoE findings. The switch says whether it powers a
 * port; the access point says whether it runs on PoE. An access point on PoE that
 * its switch port is not powering has PoE arriving from something in the cable.
 *
 * Read-only: one GET per page of the org's device statistics. Nothing is written
 * to Mist, and the token is sent to the configured Mist API host only.
 */
class MistApPower
{
    private const PAGE = 1000;

    private const MAX_PAGES = 20;

    public static function configured(): bool
    {
        return (string) config('services.mist.token') !== '' && (string) config('services.mist.org_id') !== '' && self::host() !== null;
    }

    /** The API host, only when it is a Mist one: the token goes nowhere else. */
    private static function host(): ?string
    {
        $host = strtolower(trim((string) config('services.mist.host', 'api.mist.com')));

        return preg_match('/^api\.(?:[a-z0-9]+\.)?mist\.com$/', $host) ? $host : null;
    }

    /** Access points stored, or null when the read failed and nothing was changed. */
    public function refresh(): ?int
    {
        if (! self::configured() || ! preg_match('/^[0-9a-f-]{36}$/i', (string) config('services.mist.org_id'))) {
            return null;
        }
        $url = 'https://'.self::host().'/api/v1/orgs/'.config('services.mist.org_id').'/stats/devices';
        $now = now();
        $rows = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            try {
                $r = Http::timeout(30)->withHeaders(['Authorization' => 'Token '.config('services.mist.token')])->acceptJson()
                    ->withOptions(['allow_redirects' => false])
                    ->get($url, ['type' => 'ap', 'status' => 'connected', 'fields' => '*', 'limit' => self::PAGE, 'page' => $page]);
            } catch (\Throwable $e) {
                Log::warning('Mist AP power read failed: could not reach the Mist API.');

                return null;
            }
            $list = $r->successful() ? $r->json() : null;
            if (! is_array($list) || ! array_is_list($list)) {
                Log::warning('Mist AP power read failed: the Mist API answered '.$r->status().'.');

                return null;
            }
            foreach ($list as $ap) {
                $row = self::row($ap, $now);
                if ($row !== null) {
                    $rows[$row['mac']] = $row;
                }
            }
            if (count($list) < self::PAGE) {
                break;
            }
        }
        foreach (array_chunk(array_values($rows), 200) as $chunk) {
            ApPowerReading::upsert($chunk, ['mac'], ['name', 'power_src', 'power_constrained', 'allocated_mw', 'requested_mw', 'switch_name', 'switch_port', 'read_at']);
        }
        // An access point that is no longer connected has no current reading.
        ApPowerReading::where('read_at', '<', $now)->delete();

        return count($rows);
    }

    /** @return array<string, mixed>|null */
    private static function row(mixed $ap, \Illuminate\Support\Carbon $now): ?array
    {
        if (! is_array($ap) || ! preg_match('/^[0-9a-f]{12}$/i', (string) ($ap['mac'] ?? ''))) {
            return null;
        }
        $lldp = is_array($ap['lldp_stat'] ?? null) ? $ap['lldp_stat'] : [];
        $mw = fn ($v) => is_numeric($v) && $v >= 0 && $v < 1000000 ? (int) round((float) $v) : null;
        $text = fn ($v, int $max) => is_string($v) && $v !== '' ? mb_substr(preg_replace('/[^\x20-\x7E]+/', ' ', $v) ?? '', 0, $max) : null;

        return [
            'mac' => strtoupper(implode(':', str_split((string) $ap['mac'], 2))),
            'name' => $text($ap['name'] ?? null, 255),
            'power_src' => $text($ap['power_src'] ?? null, 40),
            'power_constrained' => is_bool($ap['power_constrained'] ?? null) ? $ap['power_constrained'] : null,
            'allocated_mw' => $mw($lldp['power_allocated'] ?? null),
            'requested_mw' => $mw($lldp['power_requested'] ?? null),
            'switch_name' => $text($lldp['system_name'] ?? null, 255),
            'switch_port' => $text($lldp['port_id'] ?? null, 40),
            'read_at' => $now,
        ];
    }

    /**
     * The reading for the access point LLDP names on one switch port, only when the
     * access point itself reports hearing that same switch and port. Anything less
     * is not a match and adds nothing to a finding.
     */
    public static function forPort(string $apName, string $switchName, string $port, ?int $ifIndex = null, int $freshHours = 6): ?ApPowerReading
    {
        $short = fn (string $n) => strtolower(explode('.', trim($n))[0]);
        $reading = ApPowerReading::where('name', trim($apName))->where('read_at', '>=', now()->subHours($freshHours))->get();
        if ($reading->count() !== 1) {
            return null; // unknown, or two access points share the name
        }
        $r = $reading->first();
        // The access point repeats the switch's LLDP port ID: the port name on some
        // switches, the port's SNMP interface index on others (Juniper EX).
        $heard = strtolower(trim((string) $r->switch_port));
        $samePort = preg_replace('/\.\d+$/', '', $heard) === strtolower($port)
            || ($ifIndex !== null && ctype_digit($heard) && (int) $heard === $ifIndex);

        return $r->switch_name !== null && $short($r->switch_name) === $short($switchName) && $samePort ? $r : null;
    }
}
