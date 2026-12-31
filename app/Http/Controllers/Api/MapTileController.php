<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MapSetting;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * Local proxy + on-disk cache for the dashboard map's basemap tiles.
 *
 * The Leaflet map pulls tiles from the CARTO CDN. The Nodus server reaches CARTO
 * in ~0.07s, but the operators' browsers going out to the internet for every tile
 * is what makes the map feel slow. Serving tiles from here — fetched once from
 * CARTO, then cached — means each browser fetches over the fast LAN and repeat
 * loads (every NOC screen) hit the cache.
 *
 * CARTO now stamps "API KEY REQUIRED" across tiles fetched without a key, so the
 * key from MapSetting is appended when configured. Without one the map still
 * draws — just watermarked — and a WRONG key behaves the same way rather than
 * blanking the map, because CARTO answers 200 with the watermarked tile either way.
 */
class MapTileController extends Controller
{
    private const STYLES = ['dark' => 'dark_all', 'light' => 'light_all'];

    /** Cache flag: the tile upstream just failed, so stop calling it for a minute. */
    private const UPSTREAM_DOWN = 'maptile:upstream-down';

    /** Upstream answers that mean "stop asking": bad or exhausted key, rate limit. */
    private const UPSTREAM_REFUSED = [401, 402, 403, 429];

    /** Marker file whose age says when this container last swept expired tiles. */
    private const PRUNE_MARKER = '.pruned';

    /**
     * Binary tiles live in their own directory so the admin "clear tile cache"
     * button can flush them without wiping every other file-cache entry. It sits
     * under the default file store's path, so a full file-store flush still
     * takes the tiles with it.
     */
    public static function tileStore(): Repository
    {
        return Cache::build(['driver' => 'file', 'path' => self::tileDir()]);
    }

    private static function tileDir(): string
    {
        return storage_path('framework/cache/data/tiles');
    }

    /**
     * Delete tile files whose expiry has passed. Returns how many were removed.
     *
     * The file cache only drops an expired entry when that same key is read
     * again, and a tile nobody pans back to is never read again, so without this
     * sweep the directory only grows. Each file starts with its 10-digit expiry.
     */
    public static function pruneExpiredTiles(): int
    {
        $dir = self::tileDir();
        if (! is_dir($dir)) {
            return 0;
        }

        $removed = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if (! $file->isFile() || $file->getFilename() === self::PRUNE_MARKER) {
                continue;
            }
            $expiry = @file_get_contents($file->getPathname(), false, null, 0, 10);
            if (is_string($expiry) && ctype_digit($expiry) && (int) $expiry <= now()->getTimestamp()) {
                $removed += @unlink($file->getPathname()) ? 1 : 0;
            }
        }

        return $removed;
    }

    /**
     * Sweep expired tiles at most once an hour, after the response has gone out.
     *
     * Tiles sit on each web container's own disk, so a poller-side job cannot
     * reach them: the sweep has to run where the files are. The marker is a
     * local file for the same reason.
     */
    private function pruneOccasionally(): void
    {
        $marker = self::tileDir().'/'.self::PRUNE_MARKER;
        if (is_file($marker) && filemtime($marker) > now()->getTimestamp() - 3600) {
            return;
        }
        if (! @touch($marker)) {
            return;
        }

        app()->terminating(static fn () => self::pruneExpiredTiles());
    }

    /**
     * Take one slot of this minute's upstream fetch budget; false when it is spent.
     *
     * The route limit is per client, so many clients (or one behind many
     * addresses) could still drive unlimited keyed fetches and disk writes.
     * This is the one ceiling shared by every caller.
     */
    private function withinFetchBudget(): bool
    {
        $budget = (int) config('services.map_tiles.fetch_budget_per_minute', 600);
        $bucket = 'maptile:fetches:'.intdiv(now()->getTimestamp(), 60);
        Cache::add($bucket, 0, 120);

        return (int) Cache::increment($bucket) <= $budget;
    }

    /**
     * Cache-busting token for the tile URL — the fingerprint of the active key.
     *
     * Tiles are served `immutable` with a 30-day max-age, and the tile path does not
     * otherwise change when a key is added, so browsers would keep serving their
     * stored WATERMARKED tiles for a month after the key was fixed. Putting this in
     * the query string gives every key its own URL space, so a new key is fetched at
     * once while genuinely unchanged tiles stay cached. Not a secret: it is a
     * truncated hash, and the tile route is public anyway.
     */
    public function version(): Response
    {
        return response()->json(['v' => MapSetting::cacheNamespace()]);
    }

    public function show(string $style, int $z, int $x, int $y): Response
    {
        $cartoStyle = self::STYLES[$style] ?? null;
        // x/y must exist in the z grid (0..2^z-1): otherwise every invented
        // coordinate is an outbound CARTO fetch on the org's key and a file on disk.
        $edge = $z >= 0 && $z <= 19 ? 1 << $z : 0;
        if ($cartoStyle === null || $x < 0 || $y < 0 || $x >= $edge || $y >= $edge) {
            abort(404);
        }

        $apiKey = MapSetting::tileKey();
        $url = "https://basemaps.cartocdn.com/rastertiles/{$cartoStyle}/{$z}/{$x}/{$y}.png";
        if ($apiKey !== null) {
            // CARTO's parameter is `key`, not `api_key`.
            $url .= '?key='.urlencode($apiKey);
        }

        // The cache is namespaced by a fingerprint of the active key: adding or
        // rotating a key must not keep serving the previous key's tiles (30-day TTL
        // would otherwise leave watermarked tiles on screen for weeks). The `v2`
        // prefix retires everything cached under the old keyless URL scheme.
        $key = 'maptile:v2:'.MapSetting::cacheNamespace().":{$style}:{$z}:{$x}:{$y}";
        $store = self::tileStore();   // binary tiles belong on disk, not the DB cache

        $png = $store->get($key);
        // A failed or slow upstream is remembered for a minute. This route is public
        // and one map draws 20–40 tiles at once: without the breaker each of them held
        // a php-fpm worker for the full timeout, on every retry, and a stalled CARTO
        // (or a server with no internet egress) could occupy the whole pool.
        if ($png === null && ! Cache::has(self::UPSTREAM_DOWN) && $this->withinFetchBudget()) {
            try {
                $res = Http::connectTimeout(2)->timeout(4)->get($url);
                if ($res->successful()) {
                    $png = $res->body();
                    $store->put($key, $png, now()->addDays(30)); // never cache a failed fetch
                    $this->pruneOccasionally();
                } elseif ($res->serverError() || in_array($res->status(), self::UPSTREAM_REFUSED, true)) {
                    // A quota or key refusal will repeat for every tile, the same
                    // as an outage: asking again per request only burns the key.
                    Cache::put(self::UPSTREAM_DOWN, true, 60);
                }
            } catch (\Throwable) {
                Cache::put(self::UPSTREAM_DOWN, true, 60);
                // fall through to the CDN redirect below
            }
        }

        if ($png === null) {
            // CDN fallback — map still draws (watermarked if a key was required).
            // Redirect to the KEYLESS CARTO URL, never $url: $url carries ?key=<apiKey>,
            // and this route is public, so redirecting to it would emit the key the
            // proxy exists to hide in a client-visible 302 Location header.
            $keylessUrl = "https://basemaps.cartocdn.com/rastertiles/{$cartoStyle}/{$z}/{$x}/{$y}.png";

            return redirect()->away($keylessUrl);
        }

        return response($png, 200)
            ->header('Content-Type', 'image/png')
            ->header('Cache-Control', 'public, max-age=2592000, immutable');
    }
}
