<?php

namespace App\Services;

use App\Models\ArpEntry;
use App\Models\EndpointProbe;
use App\Models\InterfaceAddress;
use App\Support\NetworkInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The active half of the endpoint watch: Nodus sends packets instead of only reading
 * what the switches learned.
 *
 *  - identify(): asks each unjudged endpoint what it is. One ping, one reverse-DNS
 *    lookup and a connect to a short fixed list of TCP ports. It is a hint for the
 *    person judging it ("answers on 9100: a printer"), never a verdict.
 *  - sweep(): pings every address of the LAN ranges a site is seen using, so that a
 *    device that never talks off its subnet lands in the gateway ARP table and the
 *    next ARP poll gives it an address.
 *
 * Targets come from ARP tables, which the network controls. So only private IPv4
 * addresses inside a LAN subnet configured on the site's own devices are ever probed,
 * the port list is fixed, and nothing is sent beyond a TCP handshake: no payload, no
 * login, no banner read. A site whose subnets Nodus does not know is not probed.
 *
 * Transports are injected so the logic is testable without a network.
 */
class EndpointProber
{
    /** ssh, telnet, web, web, Windows file sharing, remote desktop, raw printing. */
    public const PORTS = [22, 23, 80, 443, 445, 3389, 9100];

    private const SWEEP_CACHE = 'endpoints:last_sweep';

    /** @var array<int, list<array{0:int,1:int}>>|null site id => [network, mask] of its LAN subnets */
    private ?array $lan = null;

    /**
     * @param  callable(list<string>, int): array<string, float>  $ping  addresses, concurrency => rtt in ms for those that answered
     * @param  callable(string): ?string  $reverseDns
     * @param  callable(string, int): bool  $portOpen
     */
    public function __construct(private $ping, private $reverseDns, private $portOpen, private EndpointWatch $watch) {}

    public static function forProduction(): self
    {
        return new self(
            self::pingMany(...),
            function (string $ip): ?string {
                $p = new Process(['dig', '+short', '+time=2', '+tries=1', '-x', $ip]);
                $p->setTimeout(5);
                try {
                    $p->run();
                } catch (Throwable) {
                    return null;
                }
                $name = rtrim(trim(strtok($p->getOutput(), "\n") ?: ''), '.');

                return preg_match('/^[A-Za-z0-9._-]{1,253}$/', $name) ? $name : null;
            },
            function (string $ip, int $port): bool {
                $s = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $error, 0.7);
                if ($s === false) {
                    return false;
                }
                fclose($s);

                return true;
            },
            app(EndpointWatch::class),
        );
    }

    /**
     * Probe the open endpoints that have an address and were not probed recently.
     *
     * @return int how many were probed
     */
    public function identify(?int $siteId = null, ?int $limit = null, ?callable $beat = null, ?CarbonInterface $now = null): int
    {
        $now ??= now();
        $limit ??= (int) config('endpoints.probe.per_pass', 40);
        $recheck = $now->copy()->subHours((int) config('endpoints.probe.recheck_hours', 24));

        $open = array_filter(
            $this->watch->survey($siteId, $now)['rows'],
            fn ($r) => in_array($r['status'], ['unauthorized', 'new', 'unreviewed'], true),
        );
        $probed = 0;
        foreach ($this->watch->withAddresses(array_values($open)) as $r) {
            if ($probed >= $limit) {
                break;
            }
            if (! Ipam::isPrivate($r['ip']) || ! $this->onSiteLan((int) $r['site_id'], $r['ip'])) {
                continue;
            }
            $last = EndpointProbe::where('site_id', $r['site_id'])->where('mac', $r['mac'])->first();
            if ($last && $last->ip === $r['ip'] && $last->probed_at->gt($recheck)) {
                continue;
            }

            $rtt = ($this->ping)([$r['ip']], 1)[$r['ip']] ?? null;
            EndpointProbe::updateOrCreate(['site_id' => $r['site_id'], 'mac' => $r['mac']], [
                'ip' => $r['ip'],
                'alive' => $rtt !== null,
                'rtt_ms' => $rtt,
                'hostname' => ($this->reverseDns)($r['ip']),
                'open_ports' => array_values(array_filter(self::PORTS, fn ($port) => ($this->portOpen)($r['ip'], $port))),
                'probed_at' => $now,
            ]);
            $probed++;
            if ($beat) {
                $beat();
            }
        }

        return $probed;
    }

    /**
     * Ping every address of each site's LAN ranges.
     *
     * @return array{ranges:int, addresses:int, answered:int, at:string}
     */
    public function sweep(?callable $beat = null, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $perSite = (int) config('endpoints.sweep.ranges_per_site', 8);
        $concurrency = max(1, (int) config('endpoints.sweep.concurrency', 24));

        $ranges = 0;
        $addresses = 0;
        $answered = 0;
        foreach ($this->lanRanges($perSite, $now) as $prefix) {
            $ips = array_map(fn ($host) => "{$prefix}.{$host}", range(1, 254));
            $answered += count(($this->ping)($ips, $concurrency));
            $addresses += count($ips);
            $ranges++;
            if ($beat) {
                $beat();
            }
        }

        $result = ['ranges' => $ranges, 'addresses' => $addresses, 'answered' => $answered, 'at' => $now->toIso8601String()];
        Cache::forever(self::SWEEP_CACHE, $result);

        return $result;
    }

    /** @return array{ranges:int, addresses:int, answered:int, at:string}|null */
    public static function lastSweep(): ?array
    {
        return Cache::get(self::SWEEP_CACHE);
    }

    /** What the open ports suggest the endpoint is. A hint, in plain words. */
    public static function guess(array $ports): ?string
    {
        $has = fn (int $p) => in_array($p, $ports, true);

        return match (true) {
            $has(9100) => 'answers like a printer',
            $has(3389), $has(445) => 'answers like a Windows computer',
            $has(22) && ! $has(80) && ! $has(443) => 'answers on SSH: a server or network device',
            $has(23) => 'answers on Telnet: older network gear',
            $has(80), $has(443) => 'has a web interface',
            $has(22) => 'answers on SSH',
            default => null,
        };
    }

    /**
     * The /24s each site is seen using, as "a.b.c" prefixes: where its gateways hold
     * fresh ARP entries for private addresses of the site's own LAN subnets, learned on
     * a LAN port. The busiest few per site.
     *
     * @return list<string>
     */
    private function lanRanges(int $perSite, CarbonInterface $now): array
    {
        $count = [];
        ArpEntry::query()->whereNotNull('site_id')
            ->where('last_seen_at', '>=', $now->copy()->subDay())
            ->select(['id', 'site_id', 'ip', 'interface'])->orderBy('id')
            ->chunk(5000, function ($entries) use (&$count) {
                foreach ($entries as $a) {
                    if (Ipam::isPrivate($a->ip) && ! Ipam::isWanInterface($a->interface) && $this->onSiteLan((int) $a->site_id, $a->ip)) {
                        $prefix = substr($a->ip, 0, strrpos($a->ip, '.'));
                        $count[$a->site_id][$prefix] = ($count[$a->site_id][$prefix] ?? 0) + 1;
                    }
                }
            });

        $out = [];
        foreach ($count as $prefixes) {
            arsort($prefixes);
            foreach (array_slice(array_keys($prefixes), 0, $perSite) as $prefix) {
                $out[$prefix] = true; // one sweep per range, even if two sites show it
            }
        }

        return array_keys($out);
    }

    /** Is the address inside a LAN subnet configured on one of the site's own devices? */
    private function onSiteLan(int $siteId, string $ip): bool
    {
        if ($this->lan === null) {
            $this->lan = [];
            InterfaceAddress::query()
                ->join('devices', 'devices.id', '=', 'interface_addresses.device_id')
                ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'interface_addresses.device_interface_id')
                ->whereNotNull('devices.site_id')
                ->whereBetween('interface_addresses.prefix_len', [8, 30])
                ->get(['devices.site_id', 'interface_addresses.ip', 'interface_addresses.prefix_len', 'device_interfaces.if_name'])
                ->each(function ($i) {
                    // A carrier hand-off or a control interface is not the site's LAN.
                    if (Ipam::isWanInterface($i->if_name) || NetworkInterface::isControlPlane($i->if_name)) {
                        return;
                    }
                    if (($long = ip2long($i->ip)) !== false) {
                        $mask = -1 << (32 - (int) $i->prefix_len);
                        $this->lan[(int) $i->site_id][] = [$long & $mask, $mask];
                    }
                });
        }
        $long = ip2long($ip);
        foreach ($this->lan[$siteId] ?? [] as [$network, $mask]) {
            if ($long !== false && ($long & $mask) === $network) {
                return true;
            }
        }

        return false;
    }

    /**
     * One ping per address, at most $concurrency at a time.
     *
     * @param  list<string>  $ips
     * @return array<string, float> rtt in ms for the addresses that answered
     */
    public static function pingMany(array $ips, int $concurrency): array
    {
        $answered = [];
        $running = [];
        $queue = array_values(array_filter($ips, fn ($ip) => Ipam::isPrivate($ip)));

        while ($queue || $running) {
            while ($queue && count($running) < $concurrency) {
                $ip = array_shift($queue);
                $p = new Process(['ping', '-n', '-c', '1', '-W', '1', $ip]);
                $p->setTimeout(4);
                try {
                    $p->start();
                    $running[$ip] = $p;
                } catch (Throwable) {
                    // could not spawn: this address is simply not probed this pass
                }
            }
            foreach ($running as $ip => $p) {
                try {
                    $p->checkTimeout();
                } catch (Throwable) {
                    unset($running[$ip]);

                    continue;
                }
                if (! $p->isRunning()) {
                    if ($p->getExitCode() === 0 && preg_match('/time[=<]([\d.]+) ?ms/', $p->getOutput(), $m)) {
                        $answered[$ip] = (float) $m[1];
                    }
                    unset($running[$ip]);
                }
            }
            if ($running) {
                usleep(20000);
            }
        }

        return $answered;
    }
}
