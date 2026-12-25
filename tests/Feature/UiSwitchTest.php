<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * The image can serve two interfaces from one application and one database.
 * A browser picks one with /ui/next or /ui/classic.
 */
class UiSwitchTest extends TestCase
{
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
}
