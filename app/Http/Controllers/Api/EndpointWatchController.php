<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProbeSiteEndpoints;
use App\Models\EndpointAlert;
use App\Models\EndpointProbe;
use App\Models\EndpointVerdict;
use App\Models\Site;
use App\Services\EndpointProber;
use App\Services\EndpointWatch;
use App\Services\ForeignAddresses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Endpoints on the network that nobody has said are ours; see EndpointWatch. */
class EndpointWatchController extends Controller
{
    /** Statuses a person has to act on. */
    private const OPEN = ['unauthorized', 'new', 'unreviewed'];

    public function index(Request $request, EndpointWatch $watch): JsonResponse
    {
        $siteId = $request->integer('site_id') ?: null;
        $show = $request->query('show', 'open');

        $survey = $watch->survey($siteId);
        $rows = array_values(array_filter($survey['rows'], fn ($r) => match ($show) {
            'all' => true,
            'open' => in_array($r['status'], self::OPEN, true),
            default => $r['status'] === $show,
        }));

        // Flagged devices stay in sight while they are silent or unplugged.
        $rows = array_map(fn ($r) => $r + ['connected' => true], $rows);
        $silent = $watch->silentUnauthorized($siteId, $survey['rows']);
        foreach ($silent as $r) {
            $survey['sites'][$r['site_id']] ??= ['site_id' => $r['site_id'], 'unauthorized' => 0, 'new' => 0, 'unreviewed' => 0, 'private' => 0, 'guest' => 0, 'known' => 0, 'baselined_at' => null];
            $survey['sites'][$r['site_id']]['unauthorized']++;
        }
        if (in_array($show, ['open', 'all', 'unauthorized'], true)) {
            $rows = [...$silent, ...$rows];
        }

        $names = Site::query()->whereIn('id', array_keys($survey['sites']))->get(['id', 'name', 'site_number'])->keyBy('id');
        $sites = array_values(array_map(fn ($s) => $s + [
            'name' => $names->get($s['site_id'])?->name,
            'site_number' => $names->get($s['site_id'])?->site_number,
        ], $survey['sites']));

        $totals = ['unauthorized' => 0, 'new' => 0, 'unreviewed' => 0, 'private' => 0, 'guest' => 0, 'known' => 0];
        foreach ($sites as $s) {
            foreach ($totals as $k => $_) {
                $totals[$k] += $s[$k];
            }
        }

        $capped = count($rows) > EndpointWatch::CAP;
        $rows = $watch->withAddresses(array_slice($rows, 0, EndpointWatch::CAP));
        $probes = [];
        foreach (array_chunk(array_column($rows, 'mac'), 500) as $chunk) {
            foreach (EndpointProbe::whereIn('mac', $chunk)->get() as $p) {
                $probes["{$p->site_id}|{$p->mac}"] = [
                    'ip' => $p->ip, 'alive' => $p->alive, 'rtt_ms' => $p->rtt_ms, 'hostname' => $p->hostname,
                    'open_ports' => $p->open_ports ?? [], 'guess' => EndpointProber::guess($p->open_ports ?? []),
                    'probed_at' => $p->probed_at->toIso8601String(),
                ];
            }
        }
        $rows = array_map(fn ($r) => $r + [
            'site_name' => $names->get($r['site_id'])?->name,
            'probe' => $probes["{$r['site_id']}|{$r['mac']}"] ?? null,
        ], $rows);

        return response()->json([
            'totals' => $totals,
            'sites' => $sites,
            'sites_baselined' => count(array_filter($sites, fn ($s) => $s['baselined_at'] !== null)),
            'capped' => $capped,
            // Whether Nodus is sending anything itself, said plainly on the page.
            'probing' => [
                'probe' => (bool) config('endpoints.probe.enabled'),
                'sweep' => (bool) config('endpoints.sweep.enabled'),
                'last_sweep' => EndpointProber::lastSweep(),
            ],
            'data' => $rows,
        ]);
    }

    /**
     * Load a list of devices that are ours from an inventory somebody else keeps (the
     * wireless controller's access points, the phone system's handsets). Each becomes
     * a "known" verdict that holds everywhere, exactly as if a person had judged it.
     * An address already marked unauthorized is left alone and reported back.
     */
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entries' => ['required', 'array', 'min:1', 'max:2000'],
            'entries.*.mac' => ['required', 'string', 'regex:/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/'],
            'entries.*.label' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $imported = 0;
        $skipped = [];
        $private = [];
        foreach ($data['entries'] as $e) {
            $mac = strtoupper($e['mac']);
            // A made-up address is something anybody can invent, so it is never
            // accepted from a list. A person can still judge one by hand.
            if (EndpointWatch::isPrivateAddress($mac)) {
                $private[] = $mac;

                continue;
            }
            // Check and write under one lock, so a verdict of unauthorized given while
            // the import runs is never overwritten.
            $written = DB::transaction(function () use ($mac, $e, $data, $request) {
                $row = EndpointVerdict::where('mac', $mac)->where('scope_site_id', EndpointVerdict::EVERYWHERE)->lockForUpdate()->first();
                if ($row?->verdict === EndpointVerdict::UNAUTHORIZED) {
                    return false;
                }
                $row ??= new EndpointVerdict(['mac' => $mac, 'scope_site_id' => EndpointVerdict::EVERYWHERE]);
                $row->fill([
                    'verdict' => EndpointVerdict::KNOWN,
                    'label' => $e['label'] ?? null,
                    'note' => $data['note'] ?? null,
                    'user_id' => $request->user()?->id,
                ])->save();

                return true;
            });
            $written ? $imported++ : $skipped[] = $mac;
        }

        return response()->json(['imported' => $imported, 'skipped_unauthorized' => $skipped, 'skipped_private' => $private]);
    }

    /** Endpoints holding an address from a network that is not their site's; see ForeignAddresses. */
    public function foreign(Request $request, ForeignAddresses $foreign): JsonResponse
    {
        $found = $foreign->find($request->integer('site_id') ?: null);
        $ids = array_unique(array_merge(array_column($found['rows'], 'site_id'), $found['sites_not_judged']));
        $names = Site::whereIn('id', $ids)->pluck('name', 'id');

        return response()->json([
            'data' => array_map(fn ($r) => $r + ['site_name' => $names[$r['site_id']] ?? null], array_slice($found['rows'], 0, EndpointWatch::CAP)),
            'sites_not_judged' => array_values(array_map(fn ($id) => $names[$id] ?? "site {$id}", $found['sites_not_judged'])),
            'left_out' => $found['left_out'],
        ]);
    }

    /** Open alerts: unauthorized endpoints on the network, and arrivals since a baseline. */
    public function alerts(): JsonResponse
    {
        $open = EndpointAlert::whereNull('resolved_at');
        $rows = (clone $open)->orderByRaw("case kind when 'hotspot' then 0 when 'unauthorized' then 1 else 2 end")
            ->orderByDesc('opened_at')->limit(50)->get();
        $names = Site::whereIn('id', $rows->pluck('site_id')->unique())->pluck('name', 'id');

        return response()->json([
            'unauthorized' => (clone $open)->where('kind', 'unauthorized')->count(),
            'new' => (clone $open)->where('kind', 'new')->count(),
            'hotspot' => (clone $open)->where('kind', 'hotspot')->count(),
            'data' => $rows->map(fn (EndpointAlert $a) => [
                'id' => $a->id, 'site_id' => $a->site_id, 'site_name' => $names[$a->site_id] ?? null,
                'mac' => $a->mac, 'kind' => $a->kind, 'vendor' => $a->vendor, 'ip' => $a->ip,
                'device_name' => $a->device_name, 'interface_name' => $a->interface_name, 'vlan' => $a->vlan,
                'opened_at' => $a->opened_at->toIso8601String(),
            ])->all(),
        ]);
    }

    /** Probe one site's unjudged endpoints now. An operator's explicit act, so it runs even when the loop's probing is off. */
    public function probe(Request $request): JsonResponse
    {
        $data = $request->validate(['site_id' => ['required', 'integer', 'exists:sites,id']]);
        ProbeSiteEndpoints::dispatch($data['site_id']);

        return response()->json(['queued' => true, 'limit' => ProbeSiteEndpoints::LIMIT], 202);
    }

    /** Accept what the operator has reviewed on a site, so that later arrivals stand out. */
    public function baseline(Request $request, EndpointWatch $watch): JsonResponse
    {
        $data = $request->validate([
            'site_id' => ['required', 'integer', 'exists:sites,id'],
            // The addresses on the list the operator reviewed. Nothing outside it is
            // accepted, so an endpoint they were never shown cannot slip in.
            'macs' => ['present', 'array', 'max:'.EndpointWatch::CAP],
            'macs.*' => ['string', 'regex:/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/'],
            'accept_new' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'accepted' => $watch->baseline(
                $data['site_id'],
                $request->user()?->id,
                $data['macs'],
                (bool) ($data['accept_new'] ?? false),
            ),
        ]);
    }

    /** Judge one or more endpoints, or take a judgement back. */
    public function verdict(Request $request): JsonResponse
    {
        $data = $request->validate([
            'macs' => ['required', 'array', 'min:1', 'max:1000'],
            'macs.*' => ['string', 'regex:/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/'],
            'verdict' => ['required', Rule::in([EndpointVerdict::KNOWN, EndpointVerdict::UNAUTHORIZED, 'clear'])],
            'label' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $macs = array_map('strtoupper', $data['macs']);

        if ($data['verdict'] === 'clear') {
            // Taking a judgement back removes every acceptance of the address,
            // including a baseline's, so it is judged again wherever it appears.
            EndpointVerdict::query()->whereIn('mac', $macs)->delete();
        } else {
            foreach ($macs as $mac) {
                // A person judging one endpoint: the verdict holds at every site.
                EndpointVerdict::updateOrCreate(['mac' => $mac, 'scope_site_id' => EndpointVerdict::EVERYWHERE], [
                    'verdict' => $data['verdict'],
                    'label' => $data['label'] ?? null,
                    'note' => $data['note'] ?? null,
                    'user_id' => $request->user()?->id,
                ]);
            }
        }

        return response()->json(['updated' => count($macs)]);
    }
}
