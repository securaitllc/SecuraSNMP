<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Circuit;
use App\Models\Device;
use App\Models\Site;
use App\Models\TroubleshootingNote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The troubleshooting log: Help Desk (and up) record what they did on a circuit or a
 * device ("rebooted the cable modem"). Everyone signed in can read it. Entries are
 * never edited or deleted through the API; a mistake is corrected by a new entry.
 */
class TroubleshootingNoteController extends Controller
{
    private const LIMIT = 100;

    public function forCircuit(Circuit $circuit): JsonResponse
    {
        return $this->list(TroubleshootingNote::where('circuit_id', $circuit->id));
    }

    public function forDevice(Device $device): JsonResponse
    {
        return $this->list(TroubleshootingNote::where('device_id', $device->id));
    }

    /** Circuit and device entries for the whole site, newest first. */
    public function forSite(Site $site): JsonResponse
    {
        return $this->list(TroubleshootingNote::where('site_id', $site->id));
    }

    public function storeForCircuit(Request $request, Circuit $circuit): JsonResponse
    {
        return $this->store($request, ['circuit_id' => $circuit->id, 'site_id' => $circuit->site_id]);
    }

    public function storeForDevice(Request $request, Device $device): JsonResponse
    {
        return $this->store($request, ['device_id' => $device->id, 'site_id' => $device->site_id]);
    }

    private function store(Request $request, array $target): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $user = $request->user();

        $note = TroubleshootingNote::create($target + [
            'user_id' => $user->id,
            'author_name' => $user->name,
            'body' => trim($data['body']),
        ]);

        return response()->json($this->present($note->load(['circuit:id,circuit_id', 'device:id,name'])), 201);
    }

    private function list(Builder $query): JsonResponse
    {
        // Entries written from the carrier's mail carry its words, so they follow the
        // same option as the mail history itself.
        if (! \App\Support\Access::allows(request()->user(), 'carrier.read')) {
            $query->where('carrier_content', false);
        }
        $notes = $query->with(['circuit:id,circuit_id', 'device:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::LIMIT)->get();

        return response()->json($notes->map(fn ($n) => $this->present($n))->values());
    }

    private function present(TroubleshootingNote $n): array
    {
        return [
            'id' => $n->id,
            'body' => $n->body,
            'author' => $n->author_name,
            'created_at' => $n->created_at,
            // What the entry is on, for the site timeline.
            'circuit_id' => $n->circuit_id,
            'circuit' => $n->circuit?->circuit_id,
            'device_id' => $n->device_id,
            'device' => $n->device?->name,
        ];
    }
}
