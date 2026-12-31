<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\MapTileController;
use App\Models\MapSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MapTileProxyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The cache key now carries a version + a fingerprint of the active API
        // key, so clear the whole store rather than one hand-built key.
        Cache::store('file')->flush();
        Cache::forget('mapsetting:tilekey');
    }

    public function test_it_proxies_and_caches_a_tile(): void
    {
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('PNGBYTES', 200, ['Content-Type' => 'image/png'])]);

        $this->get('/map-tiles/dark/6/17/26')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        // Second request must serve from cache — no second upstream fetch.
        $this->get('/map-tiles/dark/6/17/26')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_it_falls_back_to_the_cdn_when_the_fetch_fails(): void
    {
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('', 502)]);

        $this->get('/map-tiles/dark/6/17/26')
            ->assertRedirect('https://basemaps.cartocdn.com/rastertiles/dark_all/6/17/26.png');
    }

    public function test_a_failing_upstream_is_not_called_again_for_every_tile(): void
    {
        // One map draws dozens of tiles at once. After the first failure the rest
        // must go straight to the fallback instead of each waiting out a timeout.
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('', 502)]);

        $this->get('/map-tiles/dark/6/17/26')->assertRedirect();
        $this->get('/map-tiles/dark/6/18/26')->assertRedirect();
        $this->get('/map-tiles/dark/6/19/26')->assertRedirect();

        Http::assertSentCount(1);
    }

    public function test_it_rejects_an_unknown_style(): void
    {
        Http::fake();
        // Bad style fails the route constraint → SPA catch-all, never the tile proxy.
        $this->get('/map-tiles/evil/6/17/26');
        Http::assertNothingSent();
    }

    public function test_the_cdn_fallback_never_leaks_the_api_key(): void
    {
        // The proxy exists to keep the CARTO key server-side. On a fetch failure the
        // fallback redirect must go to the KEYLESS URL — redirecting to the keyed URL
        // would emit the secret in a client-visible 302 Location header.
        MapSetting::query()->updateOrCreate(['id' => 1], ['provider' => 'carto', 'api_key' => 'SECRET-TILE-KEY-123']);
        Cache::forget('mapsetting:tilekey');
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('', 502)]);

        $location = (string) $this->get('/map-tiles/dark/6/17/26')
            ->assertRedirect('https://basemaps.cartocdn.com/rastertiles/dark_all/6/17/26.png')
            ->headers->get('Location');

        $this->assertStringNotContainsString('key=', $location, 'the fallback must not carry the API key');
        $this->assertStringNotContainsString('SECRET-TILE-KEY-123', $location);
    }

    public function test_the_upstream_fetch_budget_is_shared_by_every_client(): void
    {
        config(['services.map_tiles.fetch_budget_per_minute' => 3]);
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('PNGBYTES', 200)]);

        // Different client addresses: the per-client route limit does not help here.
        foreach ([20, 21, 22] as $x) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.24.0.{$x}"])
                ->get("/map-tiles/dark/6/{$x}/26")->assertOk();
        }

        // Budget spent: no fetch, no cached file, same answer as an upstream failure.
        $this->withServerVariables(['REMOTE_ADDR' => '10.24.0.99'])
            ->get('/map-tiles/dark/6/23/26')
            ->assertRedirect('https://basemaps.cartocdn.com/rastertiles/dark_all/6/23/26.png');
        Http::assertSentCount(3);

        // A tile already cached is still served while the budget is spent.
        $this->get('/map-tiles/dark/6/20/26')->assertOk();

        // The next minute has a fresh budget.
        $this->travel(61)->seconds();
        $this->get('/map-tiles/dark/6/23/26')->assertOk();
        Http::assertSentCount(4);
    }

    public function test_a_quota_refusal_trips_the_breaker(): void
    {
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('quota exceeded', 429)]);

        $this->get('/map-tiles/dark/6/17/26')->assertRedirect();
        $this->get('/map-tiles/dark/6/18/26')->assertRedirect();

        Http::assertSentCount(1);
    }

    public function test_a_missing_tile_does_not_trip_the_breaker(): void
    {
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('', 404)]);

        $this->get('/map-tiles/dark/6/17/26')->assertRedirect();
        $this->get('/map-tiles/dark/6/18/26')->assertRedirect();

        Http::assertSentCount(2);
    }

    public function test_expired_tiles_are_pruned_and_live_ones_kept(): void
    {
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('PNGBYTES', 200)]);
        $this->get('/map-tiles/dark/6/17/26')->assertOk();

        $this->travel(29)->days();
        $this->assertSame(0, MapTileController::pruneExpiredTiles());

        $this->get('/map-tiles/dark/6/18/26')->assertOk();   // cached on day 29

        $this->travel(2)->days();
        $this->assertSame(1, MapTileController::pruneExpiredTiles());

        // Only the day-29 tile is left, and it is still served from cache.
        $this->get('/map-tiles/dark/6/18/26')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_writing_a_tile_sweeps_expired_ones_at_most_hourly(): void
    {
        Http::fake(['*basemaps.cartocdn.com*' => Http::response('PNGBYTES', 200)]);
        $marker = storage_path('framework/cache/data/tiles/.pruned');
        @unlink($marker);

        $this->get('/map-tiles/dark/6/17/26')->assertOk();
        $this->assertFileExists($marker);

        $this->travel(31)->days();
        // The marker is older than an hour, so this write sweeps the stale tile.
        touch($marker, now()->subHours(2)->getTimestamp());
        $this->get('/map-tiles/dark/6/18/26')->assertOk();

        $this->assertSame(0, MapTileController::pruneExpiredTiles(), 'the sweep already ran');
    }
}
