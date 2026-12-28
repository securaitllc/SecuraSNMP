<?php

use App\Http\Controllers\Api\MapTileController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

// Local proxy + cache for the dashboard map's basemap tiles. Public (tiles are
// public map data, requested straight by Leaflet) and registered before the SPA
// catch-all so it isn't swallowed by it.
// Must be declared BEFORE the {style}/{z}/{x}/{y} tile route, or "version" would
// be matched as a style and 404.
// Throttled per client: the proxy is unauthenticated, and every uncached tile is
// an outbound fetch on the paid CARTO key plus a 30-day disk-cache write.
Route::get('/map-tiles/version', [MapTileController::class, 'version'])
    ->middleware('throttle:120,1');

Route::get('/map-tiles/{style}/{z}/{x}/{y}', [MapTileController::class, 'show'])
    ->where(['style' => 'dark|light', 'z' => '[0-9]+', 'x' => '[0-9]+', 'y' => '[0-9]+'])
    ->middleware('throttle:120,1');

// SPA shell. Everything under /api is the JSON API: an unknown path there must
// be a JSON 404, not the shell.
//
// The image can carry two interfaces: the released one in public/build and the
// next one in public/build-next. Both talk to the same API and database. A browser
// picks one with /ui/next or /ui/classic, which is remembered in a cookie; with no
// cookie it gets NODUS_UI_DEFAULT. An image with a single build serves that build.
Route::get('/ui/{which}', function (string $which) {
    return redirect('/')->cookie('nodus_ui', $which, 60 * 24 * 90);
})->where('which', 'next|classic');

Route::get('{any?}', function (Request $request) {
    $ui = $request->cookie('nodus_ui') ?: config('app.ui_default');

    $next = $ui === 'next' && is_file(public_path('build-next/manifest.json'));
    if ($next) {
        Vite::useBuildDirectory('build-next');
    }

    return view('application', ['uiNext' => $next]);
})->where('any', '^(?!api/).*$');
