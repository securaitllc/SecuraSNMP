<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class UpdateController extends Controller
{
    /** The running application version (from the VERSION file baked into the image). */
    public function version(Request $request): JsonResponse
    {
        $server = trim(@file_get_contents(base_path('VERSION'))) ?: 'unknown';

        // The classic interface is a frozen bundle from an older release. Its update
        // check compares its own baked-in number with `version`, so a browser on the
        // classic interface is told that number; otherwise it prompts to reload on
        // every page, and a reload can never satisfy it. `server` is always the truth.
        $classic = is_file(base_path('CLASSIC_VERSION')) ? trim((string) @file_get_contents(base_path('CLASSIC_VERSION'))) : '';
        $ui = $request->cookie('nodus_ui') ?: config('app.ui_default');
        $onClassic = $classic !== '' && ! ($ui === 'next' && is_file(public_path('build-next/manifest.json')));

        return response()->json([
            'version' => $onClassic ? $classic : $server,
            'server' => $server,
        ]);
    }

    public function check(): JsonResponse
    {
        $token = config('services.github.token');
        $repo = config('services.github.repo');
        $current = trim(@file_get_contents(base_path('VERSION'))) ?: 'unknown';

        // Update checking is optional — degrade gracefully (no 500s spamming the
        // console / update badge) when it isn't configured or GitHub is unreachable.
        if (! $token || ! $repo) {
            return response()->json(['current' => $current, 'latest' => $current, 'update_available' => false, 'configured' => false]);
        }

        try {
            // The latest shipped version is simply the VERSION file on the repo's
            // default branch — ONE request, always correct. The old approach listed
            // /tags, which GitHub paginates at 30: once the release history grew past
            // 30 tags the newest ones fell off page 1, so the check reported an old
            // version as "latest" and the app looked up-to-date when it wasn't.
            $response = Http::withToken($token)->acceptJson()->timeout(8)
                ->get("https://api.github.com/repos/{$repo}/contents/VERSION");
        } catch (\Throwable) {
            return response()->json(['current' => $current, 'latest' => $current, 'update_available' => false, 'configured' => true]);
        }

        if (! $response->successful()) {
            return response()->json(['current' => $current, 'latest' => $current, 'update_available' => false, 'configured' => true]);
        }

        // Contents API returns the file base64-encoded (with newlines base64_decode ignores).
        $latest = trim(base64_decode((string) $response->json('content')));
        if (! preg_match('/^\d+\.\d+\.\d+$/', $latest)) {
            $latest = $current;
        }

        return response()->json([
            'current' => $current,
            'latest' => $latest,
            'update_available' => version_compare($latest, $current, '>'),
            'configured' => true,
        ]);
    }
}
