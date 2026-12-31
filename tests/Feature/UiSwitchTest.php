<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Vite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The image can serve two interfaces from one application and one database.
 * A browser picks one with /ui/next or /ui/classic.
 */
class UiSwitchTest extends TestCase
{
    use RefreshDatabase;

    private string $manifest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manifest = public_path('build-next/manifest.json');
    }

    protected function tearDown(): void
    {
        Vite::useBuildDirectory('build');
        parent::tearDown();
    }

    public function test_choosing_an_interface_is_remembered_in_a_cookie(): void
    {
        $this->get('/ui/next')->assertRedirect('/')->assertCookie('nodus_ui', 'next');
        $this->get('/ui/classic')->assertRedirect('/')->assertCookie('nodus_ui', 'classic');
    }

    public function test_an_unknown_choice_sets_nothing(): void
    {
        $this->withoutVite();

        $this->get('/ui/other')->assertOk()->assertCookieMissing('nodus_ui');
    }

    public function test_the_shell_reads_the_next_build_only_for_a_browser_that_chose_it(): void
    {
        if (is_file($this->manifest)) {
            $this->markTestSkipped('A real build-next is present.');
        }

        @mkdir(dirname($this->manifest), 0777, true);
        file_put_contents($this->manifest, json_encode([
            'resources/ts/main.ts' => ['file' => 'assets/next-entry.js', 'isEntry' => true, 'src' => 'resources/ts/main.ts'],
        ]));

        try {
            $this->withCookie('nodus_ui', 'next')->get('/')
                ->assertOk()->assertSee('build-next/assets/next-entry.js', false)
                ->assertSee('favicon-next.ico', false);
        } finally {
            unlink($this->manifest);
            @rmdir(dirname($this->manifest));
        }
    }

    public function test_the_released_interface_keeps_its_own_tab_icon(): void
    {
        $this->withoutVite();
        config(['app.ui_default' => 'classic']);

        $this->withCookie('nodus_ui', 'classic')->get('/')
            ->assertOk()->assertSee('favicon.ico', false)->assertDontSee('favicon-next', false);
    }

    public function test_without_a_second_build_the_choice_changes_nothing(): void
    {
        if (is_file($this->manifest)) {
            $this->markTestSkipped('A real build-next is present.');
        }

        $this->withoutVite();

        $this->withCookie('nodus_ui', 'next')->get('/')->assertOk()->assertDontSee('build-next');
    }

    /** Runs the callback with a stand-in second build on disk. */
    private function withNextBuild(callable $run): void
    {
        $made = ! is_file($this->manifest);
        if ($made) {
            @mkdir(dirname($this->manifest), 0777, true);
            file_put_contents($this->manifest, json_encode([
                'resources/ts/main.ts' => ['file' => 'assets/next-entry.js', 'isEntry' => true, 'src' => 'resources/ts/main.ts'],
            ]));
        }

        try {
            config(['app.ui_default' => 'classic']);
            $run();
        } finally {
            if ($made) {
                unlink($this->manifest);
                @rmdir(dirname($this->manifest));
            }
        }
    }

    public function test_a_signed_in_account_gets_the_next_interface_only_when_picked_as_a_tester(): void
    {
        $this->withNextBuild(function () {
            $plain = \App\Models\User::factory()->create(['role' => 'helpdesk']);
            $tester = \App\Models\User::factory()->create(['role' => 'helpdesk', 'can_use_next_ui' => true]);
            $owner = \App\Models\User::factory()->create(['role' => 'super_admin']);

            // The browser's own choice does not open it for an account that was not picked.
            $this->actingAs($plain)->withCookie('nodus_ui', 'next')->get('/')
                ->assertOk()->assertDontSee('build-next', false);

            // A tester gets it without asking, and so does a super admin.
            $this->defaultCookies = [];
            $this->actingAs($owner)->get('/')->assertOk()->assertSee('build-next/assets/', false);
            $this->actingAs($tester)->get('/')->assertOk()->assertSee('build-next/assets/', false);

            // The tester can still go back.
            $this->actingAs($tester)->withCookie('nodus_ui', 'classic')->get('/')
                ->assertOk()->assertDontSee('build-next', false);

        });
    }

    public function test_an_admin_picks_testers_and_the_account_is_told(): void
    {
        config(['app.ui_default' => 'classic']);
        $admin = \App\Models\User::factory()->create(['role' => 'admin']);
        $agent = \App\Models\User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($agent)->getJson('/api/user')->assertOk()->assertJsonPath('can_use_next_ui', false);

        $this->actingAs($admin)->putJson("/api/users/{$agent->id}", [
            'name' => $agent->name, 'email' => $agent->email, 'role' => 'helpdesk', 'is_active' => true, 'can_use_next_ui' => true,
        ])->assertOk()->assertJsonPath('can_use_next_ui', true);

        $this->actingAs($agent->fresh())->getJson('/api/user')->assertOk()->assertJsonPath('can_use_next_ui', true);

        // An edit from the released interface does not know the switch and must not clear it.
        $this->actingAs($admin)->putJson("/api/users/{$agent->id}", [
            'name' => $agent->name, 'email' => $agent->email, 'role' => 'helpdesk', 'is_active' => true,
        ])->assertOk()->assertJsonPath('can_use_next_ui', true);

        // A help desk account cannot pick itself.
        $this->actingAs($agent->fresh())->putJson("/api/users/{$agent->id}", [
            'name' => $agent->name, 'email' => $agent->email, 'role' => 'helpdesk', 'is_active' => true, 'can_use_next_ui' => true,
        ])->assertForbidden();
    }
}
