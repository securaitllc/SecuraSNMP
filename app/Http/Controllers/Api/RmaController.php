<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Rma;
use App\Models\RmaEvent;
use App\Services\RmaWatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RmaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $show = $request->query('show', 'open');
        $rows = Rma::query()
            ->with('device:id,name,serial_number', 'site:id,name,site_number')
            ->when($show !== 'all', fn ($q) => $q->open())
            ->when($request->query('device_id'), fn ($q, $id) => $q->where('device_id', (int) $id))
            ->orderByDesc('opened_at')
            ->limit(500)
            ->get()
            ->map(fn (Rma $r) => $this->row($r));

        $open = Rma::open()->get();

        return response()->json([
            'data' => $rows,
            'counts' => [
                'open' => $open->count(),
                'vendor' => $open->whereIn('status', ['case_opened', 'rma_approved', 'replacement_shipped'])->count(),
                'on_site' => $open->where('status', 'replacement_received')->count(),
                'return_owed' => $open->whereIn('status', Rma::RETURN_OWED)->count(),
                'attention' => $open->filter(fn (Rma $r) => RmaWatch::attention($r) !== [])->count(),
            ],
        ]);
    }

    public function show(Rma $rma): JsonResponse
    {
        $rma->load('device:id,name,serial_number', 'site:id,name,site_number');

        return response()->json($this->row($rma) + [
            'events' => $rma->events()->limit(200)->get(['id', 'user_name', 'kind', 'status', 'note', 'created_at']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);
        $status = $data['status'] ?? 'case_opened';
        unset($data['status'], $data['note']);
        $device = isset($data['device_id']) ? Device::find($data['device_id']) : null;
        $now = now();

        $rma = Rma::create($data + [
            'status' => 'case_opened', 'opened_at' => $now, 'status_changed_at' => $now, 'created_by' => $request->user()?->id,
        ]);
        // Taken from the device when it is one Nodus manages, so the record starts right.
        if ($device) {
            $rma->fill([
                'site_id' => $rma->site_id ?? $device->site_id,
                'vendor' => $rma->vendor ?: $device->vendor,
                'model' => $rma->model ?: $device->model,
                'failed_serial' => $rma->failed_serial ?: $device->serial_number,
            ])->save();
        }
        RmaEvent::create(['rma_id' => $rma->id, 'user_id' => $request->user()?->id, 'user_name' => $request->user()?->name, 'kind' => 'status', 'status' => 'case_opened', 'note' => $data['reason'], 'created_at' => $now]);
        if ($status !== 'case_opened') {
            RmaWatch::move($rma, $status, $request->user()?->id, $request->user()?->name);
        }

        return response()->json($this->row($rma->fresh(['device', 'site'])), 201);
    }

    public function update(Request $request, Rma $rma): JsonResponse
    {
        $data = $this->validated($request, false);
        $status = $data['status'] ?? null;
        $note = $data['note'] ?? null;
        unset($data['status'], $data['note']);

        // A new return date is a new deadline to be reminded of.
        if (array_key_exists('return_due_on', $data) && (string) $data['return_due_on'] !== (string) $rma->return_due_on?->toDateString()) {
            $data['return_notified_at'] = null;
        }
        $rma->fill($data)->save();

        if ($status !== null && $status !== $rma->status) {
            RmaWatch::move($rma, $status, $request->user()?->id, $request->user()?->name, $note);
        } elseif ($note !== null && trim($note) !== '') {
            RmaEvent::create(['rma_id' => $rma->id, 'user_id' => $request->user()?->id, 'user_name' => $request->user()?->name, 'kind' => 'note', 'note' => $note, 'created_at' => now()]);
        }

        return $this->show($rma->fresh());
    }

    public function destroy(Rma $rma): JsonResponse
    {
        $rma->delete();

        return response()->json(['deleted' => true]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $text = fn (int $max) => ['nullable', 'string', "max:{$max}"];

        return $request->validate([
            'device_id' => ['nullable', 'integer', 'exists:devices,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'item' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'reason' => [$creating ? 'required' : 'sometimes', 'string', 'max:4000'],
            'vendor' => $text(64), 'model' => $text(96),
            'case_number' => $text(64), 'rma_number' => $text(64),
            'failed_serial' => $text(64), 'replacement_serial' => $text(64),
            'outbound_carrier' => ['nullable', Rule::in(Rma::CARRIERS)], 'outbound_tracking' => $text(64),
            'return_carrier' => ['nullable', Rule::in(Rma::CARRIERS)], 'return_tracking' => $text(64),
            'return_due_on' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in(Rma::STATUSES)],
            'note' => $text(4000),
        ]);
    }

    /** @return array<string, mixed> */
    private function row(Rma $r): array
    {
        return [
            'id' => $r->id,
            'item' => $r->item,
            'device_id' => $r->device_id, 'device_name' => $r->device?->name, 'device_serial' => $r->device?->serial_number,
            'site_id' => $r->site_id, 'site_name' => $r->site?->name,
            'vendor' => $r->vendor, 'model' => $r->model,
            'case_number' => $r->case_number, 'rma_number' => $r->rma_number,
            'failed_serial' => $r->failed_serial, 'replacement_serial' => $r->replacement_serial,
            'reason' => $r->reason, 'status' => $r->status,
            'outbound_carrier' => $r->outbound_carrier, 'outbound_tracking' => $r->outbound_tracking,
            'return_carrier' => $r->return_carrier, 'return_tracking' => $r->return_tracking,
            'return_due_on' => $r->return_due_on?->toDateString(),
            'return_due' => in_array($r->status, Rma::RETURN_OWED, true) ? RmaWatch::returnDue($r)?->toDateString() : null,
            'opened_at' => $r->opened_at, 'status_changed_at' => $r->status_changed_at,
            'received_at' => $r->received_at, 'installed_at' => $r->installed_at,
            'return_shipped_at' => $r->return_shipped_at, 'closed_at' => $r->closed_at,
            'attention' => RmaWatch::attention($r),
        ];
    }
}
