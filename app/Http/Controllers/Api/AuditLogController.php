<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Sql;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    /**
     * Latest 200 entries. Optional filters reach older history, e.g. to rebuild a
     * record that was deleted: ?target_type=Circuit&target_id=138, or ?path=api/circuits/138.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'target_type' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z]+$/'],
            'target_id' => ['nullable', 'string', 'max:40'],
            'path' => ['nullable', 'string', 'max:255'],
        ]);

        $query = AuditLog::latest('created_at');
        if (! empty($data['target_type'])) {
            $query->where('target_type', 'App\\Models\\'.$data['target_type']);
        }
        if (! empty($data['target_id'])) {
            $query->where('target_id', $data['target_id']);
        }
        if (! empty($data['path'])) {
            // Exact path or anything under it (api/circuits/138, api/circuits/138/monitoring).
            $path = trim($data['path'], '/');
            $query->where(function ($q) use ($path) {
                $q->where('path', $path);
                Sql::whereLike($q, 'path', Sql::escapeLike($path).'/%', 'or');
            });
        }

        return response()->json($query->limit(200)->get());
    }
}
