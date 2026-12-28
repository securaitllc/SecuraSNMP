<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OsintCase;
use App\Models\OsintLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OsintCaseController extends Controller
{
    public function index(): JsonResponse
    {
        $cases = OsintCase::withCount('iocs')->with('owner:id,name')->latest()->get();

        return response()->json(['data' => $cases]);
    }

    /**
     * Reports from the Help Desk still waiting for security. Polled by the app every
     * 30 seconds for the badge, the dashboard banner and the tab title.
     */
    public function reports(): JsonResponse
    {
        $rows = OsintCase::unreadReports()->with('reporter:id,name')->latest()->limit(20)
            ->get(['id', 'case_number', 'title', 'severity', 'reported_by', 'reported_verdict', 'mojo_ticket', 'created_at']);

        return response()->json([
            'count' => OsintCase::unreadReports()->count(),
            'data' => $rows->map(fn (OsintCase $c) => [
                'id' => $c->id,
                'case_number' => $c->case_number,
                'title' => $c->title,
                'severity' => $c->severity,
                'verdict' => $c->reported_verdict,
                'reported_by' => $c->reporter?->name,
                'mojo_ticket' => $c->mojo_ticket,
                'created_at' => $c->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function acknowledge(Request $request, OsintCase $case): JsonResponse
    {
        if (! $case->acknowledged_at) {
            $case->forceFill(['acknowledged_at' => now(), 'acknowledged_by' => $request->user()->id])->save();
        }

        return response()->json(['acknowledged_at' => $case->acknowledged_at->toIso8601String()]);
    }

    public function show(OsintCase $case): JsonResponse
    {
        $case->load(['iocs' => fn ($q) => $q->latest(), 'owner:id,name', 'lookups.actor:id,name', 'reporter:id,name']);

        return response()->json($case);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'severity' => ['required', 'in:low,medium,high,critical'],
            'summary' => ['nullable', 'string', 'max:20000'],
            'mitre' => ['nullable', 'array'],
            'mitre.*' => ['string', 'max:20'],
            'iocs' => ['array'],
            'iocs.*.type' => ['required', 'in:domain,host,ip,url,email,phone,asn,cert,hash'],
            'iocs.*.value' => ['required', 'string', 'max:255'],
            'iocs.*.confidence' => ['nullable', 'in:low,medium,high'],
            'iocs.*.source' => ['nullable', 'string', 'max:60'],
            'iocs.*.note' => ['nullable', 'string', 'max:500'],
            'lookup_ids' => ['nullable', 'array', 'max:100'],
            'lookup_ids.*' => ['integer'],
        ]);

        $case = OsintCase::create([
            'case_number' => OsintCase::nextCaseNumber(),
            'title' => $data['title'],
            'severity' => $data['severity'],
            'status' => 'investigating',
            'summary' => $data['summary'] ?? null,
            'mitre' => $data['mitre'] ?? [],
            'owner_id' => $request->user()->id,
        ]);

        foreach ($data['iocs'] ?? [] as $ioc) {
            $case->iocs()->firstOrCreate(
                ['type' => $ioc['type'], 'value' => $ioc['value']],
                ['confidence' => $ioc['confidence'] ?? 'medium', 'source' => $ioc['source'] ?? null,
                    'context' => empty($ioc['note']) ? null : ['note' => $ioc['note']],
                    'first_seen' => now(), 'added_by' => $request->user()->id],
            );
        }

        $this->claimLookups($request, $case, $data['lookup_ids'] ?? []);

        return response()->json($case->load('iocs'), 201);
    }

    /**
     * Move lookups onto the case, so it shows each one as it looked when it ran.
     * Only the analyst's own lookups, and only ones no case holds yet: an id is not
     * a way to pull someone else's investigation into a case.
     */
    private function claimLookups(Request $request, OsintCase $case, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        OsintLookup::whereIn('id', $ids)
            ->where('actor_id', $request->user()->id)
            ->whereNull('case_id')
            ->update(['case_id' => $case->id]);
    }

    /**
     * Attach indicators to an existing case: one typed by hand, or a whole batch
     * harvested from a lookup.
     *
     * Enriching a case was the gap. Creating one swept up everything the workspace had
     * collected, but afterwards the only way back in was typing indicators one at a
     * time — so a second round of searching produced a SECOND case rather than adding
     * to the first. Both shapes land here, and firstOrCreate means re-running the same
     * lookup adds only what is genuinely new.
     */
    public function addIoc(Request $request, OsintCase $case): JsonResponse
    {
        $rules = [
            'type' => ['required', 'in:domain,host,ip,url,email,phone,asn,cert,hash'],
            'value' => ['required', 'string', 'max:255'],
            'confidence' => ['nullable', 'in:low,medium,high'],
            'source' => ['nullable', 'string', 'max:60'],
        ];

        // A batch from a lookup.
        if ($request->has('iocs')) {
            $data = $request->validate([
                'iocs' => ['required', 'array', 'min:1', 'max:500'],
                'iocs.*.type' => $rules['type'],
                'iocs.*.value' => $rules['value'],
                'iocs.*.confidence' => $rules['confidence'],
                'iocs.*.source' => $rules['source'],
                'iocs.*.note' => ['nullable', 'string', 'max:500'],
                // The written finding from the lookup these came from.
                'finding' => ['nullable', 'string', 'max:10000'],
                'lookup_ids' => ['nullable', 'array', 'max:100'],
                'lookup_ids.*' => ['integer'],
            ]);
            $this->claimLookups($request, $case, $data['lookup_ids'] ?? []);

            $added = 0;
            foreach ($data['iocs'] as $row) {
                $ioc = $case->iocs()->firstOrCreate(
                    ['type' => $row['type'], 'value' => $row['value']],
                    ['confidence' => $row['confidence'] ?? 'medium', 'source' => $row['source'] ?? 'lookup',
                        'context' => empty($row['note']) ? null : ['note' => $row['note']],
                        'first_seen' => now(), 'added_by' => $request->user()->id],
                );
                if ($ioc->wasRecentlyCreated) {
                    $added++;
                }
            }

            // Keep the explanation with the case: appended, dated, never overwriting
            // what an earlier round of searching wrote.
            if (! empty($data['finding']) && ! str_contains((string) $case->summary, $data['finding'])) {
                $case->summary = mb_substr(trim($case->summary."\n\n".'['.now()->format('Y-m-d H:i').' · '.$request->user()->name."]\n".$data['finding']), 0, 20000);
                $case->save();
            }

            return response()->json([
                'added' => $added,
                // Say how many were already on the case rather than reporting a count
                // that silently includes duplicates.
                'duplicates' => count($data['iocs']) - $added,
                'case' => $case->fresh()->load('iocs'),
            ], 201);
        }

        $data = $request->validate($rules);
        $ioc = $case->iocs()->firstOrCreate(
            ['type' => $data['type'], 'value' => $data['value']],
            ['confidence' => $data['confidence'] ?? 'medium', 'source' => $data['source'] ?? 'manual',
                'first_seen' => now(), 'added_by' => $request->user()->id],
        );

        return response()->json($ioc, 201);
    }

    public function updateStatus(Request $request, OsintCase $case): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:open,investigating,contained,closed'],
            'severity' => ['nullable', 'in:low,medium,high,critical'],
            'summary' => ['nullable', 'string', 'max:20000'],
            'mojo_ticket' => OsintCase::TICKET_RULE,
        ], ['mojo_ticket.regex' => 'Enter the Mojo ticket number only, for example 1234567.']);
        // Security can add or correct the ticket later.
        if ($request->exists('mojo_ticket')) {
            $case->mojo_ticket = OsintCase::cleanTicket($data['mojo_ticket'] ?? null);
        }
        $case->status = $data['status'];
        if ($request->exists('summary')) {
            $case->summary = $data['summary'];
        }
        if (isset($data['severity'])) {
            $case->severity = $data['severity'];
        }
        $case->closed_at = $data['status'] === 'closed' ? now() : null;
        // Working a reported case is acknowledging it.
        if ($data['status'] !== 'open' && $case->source === 'email_check' && ! $case->acknowledged_at) {
            $case->acknowledged_at = now();
            $case->acknowledged_by = $request->user()->id;
        }
        $case->save();

        return response()->json($case);
    }

    /** Export the case IoCs as CSV (?format=csv, default) or a STIX 2.1 bundle (?format=stix). */
    public function export(Request $request, OsintCase $case): StreamedResponse|JsonResponse
    {
        $case->load('iocs');
        if ($request->query('format') === 'stix') {
            return response()->json($this->stixBundle($case));
        }

        $name = "{$case->case_number}-iocs.csv";

        return response()->streamDownload(function () use ($case) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['type', 'value', 'confidence', 'source', 'first_seen', 'note']);
            // INJ-03: IoCs are pasted from attacker material, so a cell that opens with a
            // formula trigger is forced to text (OWASP CSV-injection guidance).
            $cell = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
            foreach ($case->iocs as $i) {
                fputcsv($out, array_map($cell, [$i->type, $i->value, $i->confidence, $i->source, optional($i->first_seen)->toIso8601String(), $i->context['note'] ?? '']));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv']);
    }

    private function stixBundle(OsintCase $case): array
    {
        $pattern = [
            'domain' => "[domain-name:value = '%s']",
            'host' => "[domain-name:value = '%s']",
            'ip' => "[ipv4-addr:value = '%s']",
            'url' => "[url:value = '%s']",
            'email' => "[email-addr:value = '%s']",
            'phone' => "[x-phone:value = '%s']",
        ];
        $objects = [];
        foreach ($case->iocs as $i) {
            $tpl = $pattern[$i->type] ?? "[x-ioc:value = '%s']";
            $objects[] = [
                'type' => 'indicator',
                'spec_version' => '2.1',
                'id' => 'indicator--'.\Illuminate\Support\Str::uuid(),
                'created' => optional($i->first_seen ?? $i->created_at)->toIso8601ZuluString(),
                'name' => "{$i->type}: {$i->value}",
                'pattern' => sprintf($tpl, addslashes($i->value)),
                'pattern_type' => 'stix',
                'confidence' => ['low' => 15, 'medium' => 50, 'high' => 85][$i->confidence] ?? 50,
            ];
        }

        return ['type' => 'bundle', 'id' => 'bundle--'.\Illuminate\Support\Str::uuid(), 'objects' => $objects];
    }
}
