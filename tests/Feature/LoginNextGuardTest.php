<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The login page follows ?next= after sign-in. A value a browser would read as
 * another site never reaches the page, whichever interface is served.
 */
class LoginNextGuardTest extends TestCase
{
    public function test_a_next_value_that_leaves_the_site_is_dropped(): void
    {
        foreach (['/.//elsewhere.example/x', '/%2e//elsewhere.example', '/\\elsewhere.example', '//elsewhere.example', "/\t/elsewhere.example",
            '/a/..//elsewhere.example', 'https://elsewhere.example', '/x/%2E%2e//elsewhere.example'] as $next) {
            $this->get('/login?expired=1&next='.rawurlencode($next))->assertRedirect('/login?expired=1');
        }
        $this->get('/login?next[]=/x&next[]=/y')->assertRedirect('/login');
        // A browser reads the first of two; PHP reads the last.
        $this->get('/login?next=/.//elsewhere.example&next=/sites')->assertRedirect('/login');
        $this->get('/login?next=/sites&next=/.//elsewhere.example')->assertRedirect('/login');
        // The login page answers under any spelling of its path.
        $this->get('/LOGIN?next=/.//elsewhere.example')->assertRedirect('/login');
        $this->get('/login/?%6Eext=/.//elsewhere.example')->assertRedirect('/login');
    }

    public function test_a_plain_path_of_this_app_is_left_alone(): void
    {
        foreach (['/devices/12?tab=ports', '/sites', '/trace?q=10.0.0.1#top', '/reports/a.b'] as $next) {
            $this->get('/login?next='.rawurlencode($next))->assertOk();
        }
        $this->get('/login')->assertOk();
    }
}
