<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PathTraceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TraceController extends Controller
{
    /** Where a MAC, an IP or a device sits, and the path from it to the site edge. Read only. */
    public function show(Request $request, PathTraceService $trace): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'max:100'],
            'site_id' => ['nullable', 'integer'],
        ]);

        return response()->json($trace->trace($data['q'], isset($data['site_id']) ? (int) $data['site_id'] : null));
    }
}
