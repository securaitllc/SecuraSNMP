<?php

use App\Http\Controllers\Api\MapTileController;
use App\Support\UiChoice;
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
    ->where(['style' => 'dark|light', 'z' => '[0-9]{1,2}', 'x' => '[0-9]{1,7}', 'y' => '[0-9]{1,7}'])
    ->middleware('throttle:120,1');

// SPA shell. Everything under /api is the JSON API: an unknown path there must
// be a JSON 404, not the shell.
//
// The image can carry two interfaces: the released one in public/build and the
// next one in public/build-next. Both talk to the same API and database. A browser
// picks one with /ui/next or /ui/classic, which is remembered in a cookie; with no
// cookie it gets NODUS_UI_DEFAULT. An image with a single build serves that build.
// Once signed in, the account decides who may have the next one: App\Support\UiChoice.
Route::get('/ui/{which}', function (string $which) {
    return redirect('/')->cookie('nodus_ui', $which, 60 * 24 * 90);
})->where('which', 'next|classic');

Route::get('{any?}', function (Request $request) {
    // The login page sends the browser to ?next= after sign-in. The released
    // interface checks that value before the browser tidies it, and a browser turns
    // "/.//host" or "/\\host" into "//host": another site. That bundle is frozen, so
    // a value that is not a plain path of this app is dropped here, for both interfaces.
    // Read from the raw query, as the browser does: it takes the FIRST "next" where
    // PHP takes the last, and it finds the login page under any spelling of the path.
    $given = [];
    foreach (explode('&', (string) $request->server('QUERY_STRING')) as $pair) {
        [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
        if (preg_match('/^next(\[|$)/i', urldecode($name))) {
            $given[] = urldecode($value);
        }
    }
    if ($given !== []) {
        $to = $given[0];
        $path = (string) strtok($to.'?', '?#');
        if (count($given) > 1 || ! str_starts_with($to, '/') || preg_match('/[\x00-\x20\x7f]/', $to)
            || preg_match('#//|\\\\|(^|/)(\.|%2e){1,2}(/|$)#i', $path)) {
            return redirect('/login'.($request->query('expired') ? '?expired=1' : ''));
        }
    }

    $next = UiChoice::isNext($request);
    Vite::useBuildDirectory($next ? 'build-next' : 'build');

    return view('application', ['uiNext' => $next]);
})->where('any', '^(?!api/).*$');
