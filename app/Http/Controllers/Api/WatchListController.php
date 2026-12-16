<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Circuit;
use App\Models\TroubleshootingNote;
use App\Services\CircuitWatchList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The dashboard's "Under watch" list, and an operator's flag that puts a circuit on it. */
class WatchListController extends Controller
{
    public function index(CircuitWatchList $list): JsonResponse
    {
        return response()->json(['data' => $list->rows()]);
    }

    public function watch(Request $request, Circuit $circuit): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $user = $request->user();
        $circuit->update(['watched_at' => now(), 'watch_note' => $note, 'watched_by_name' => $user->name]);
        $this->timeline($circuit, $user, 'Put under watch'.($note ? ": {$note}" : '.'));

        return response()->json($circuit->only(['id', 'watched_at', 'watch_note', 'watched_by_name']));
    }

    public function unwatch(Request $request, Circuit $circuit): JsonResponse
    {
        $user = $request->user();
        if ($circuit->watched_at) {
            $circuit->update(['watched_at' => null, 'watch_note' => null, 'watched_by_name' => null]);
            $this->timeline($circuit, $user, 'Taken off watch.');
        }

        return response()->json($circuit->only(['id', 'watched_at', 'watch_note', 'watched_by_name']));
    }

    private function timeline(Circuit $circuit, $user, string $body): void
    {
        TroubleshootingNote::create([
            'site_id' => $circuit->site_id,
            'circuit_id' => $circuit->id,
            'user_id' => $user->id,
            'author_name' => $user->name,
            'body' => $body,
        ]);
    }
}
