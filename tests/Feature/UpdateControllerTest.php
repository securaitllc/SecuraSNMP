<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpdateControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.github.token' => 'fake-token', 'services.github.repo' => 'securaitllc/SecuraSNMP']);
    }

    public function test_viewer_cannot_check_for_updates(): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->getJson('/api/updates/check')->assertForbidden();
    }

    private function currentVersion(): string
    {
        return trim(file_get_contents(base_path('VERSION')));
    }

    public function test_reports_update_available_from_the_version_file_on_the_default_branch(): void
    {
        $current = $this->currentVersion();
        // The contents API returns the VERSION file base64-encoded.
        Http::fake([
            'api.github.com/*' => Http::response(['content' => base64_encode("99.0.0\n")]),
        ]);

        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->getJson('/api/updates/check');

        $response->assertOk();
        $response->assertJson([
            'current' => $current,
            'latest' => '99.0.0',
            'update_available' => true,
        ]);
    }

    public function test_reports_no_update_when_current_is_latest(): void
    {
        $current = $this->currentVersion();
        Http::fake([
            'api.github.com/*' => Http::response(['content' => base64_encode($current."\n")]),
        ]);

        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->getJson('/api/updates/check');

        $response->assertOk();
        $response->assertJson([
            'current' => $current,
            'latest' => $current,
            'update_available' => false,
        ]);
    }

    public function test_degrades_gracefully_when_github_api_fails(): void
    {
        Http::fake([
            'api.github.com/*' => Http::response([], 500),
        ]);

        $admin = User::factory()->admin()->create();

        // A GitHub hiccup must not 500 the update check (it pollutes the UI).
        $this->actingAs($admin)->getJson('/api/updates/check')
            ->assertOk()
            ->assertJsonPath('update_available', false);
    }

    public function test_degrades_gracefully_when_github_not_configured(): void
    {
        config(['services.github.token' => null]);

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->getJson('/api/updates/check')
            ->assertOk()
            ->assertJsonPath('configured', false);
    }

    public function test_response_never_contains_the_github_token(): void
    {
        Http::fake([
            'api.github.com/*' => Http::response([['name' => 'v0.1.0']]),
        ]);

        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->getJson('/api/updates/check');

        $this->assertStringNotContainsString('fake-token', $response->getContent());
    }

    public function test_classic_interface_is_told_its_own_bundle_version(): void
    {
        $user = User::factory()->create();
        $classicFile = base_path('CLASSIC_VERSION');
        $nextManifest = public_path('build-next/manifest.json');
        $madeManifest = ! is_file($nextManifest);
        file_put_contents($classicFile, "0.0.1\n");
        if ($madeManifest) {
            @mkdir(dirname($nextManifest), 0777, true);
            file_put_contents($nextManifest, '{}');
        }

        try {
            config(['app.ui_default' => 'classic']);
            $this->actingAs($user)->getJson('/api/version')
                ->assertOk()->assertJson(['version' => '0.0.1', 'server' => $this->currentVersion()]);

            // The next interface is for accounts picked as testers.
            $user->update(['can_use_next_ui' => true]);

            // The cookie is encrypted; only a same-origin (stateful) request decrypts it, as the SPA's do.
            $this->actingAs($user)->withCookie('nodus_ui', 'next')
                ->withCredentials()->withHeader('Referer', config('app.url'))->getJson('/api/version')
                ->assertOk()->assertJson(['version' => $this->currentVersion()]);
        } finally {
            unlink($classicFile);
            if ($madeManifest) {
                unlink($nextManifest);
            }
        }
    }

    public function test_version_is_the_server_version_without_a_classic_bundle(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/version')
            ->assertOk()->assertJson(['version' => $this->currentVersion()]);
    }
}
