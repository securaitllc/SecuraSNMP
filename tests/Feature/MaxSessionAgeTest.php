<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceMaxSessionAge;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * "Sessions expire after N hours" was never true for the people using this app.
 *
 * A Laravel session lifetime is INACTIVITY, not age — every request slides it
 * forward, and the NOC polls every 30 seconds, so an open tab renewed itself
 * indefinitely. Remember-me covered whatever was left: when a session did lapse, the
 * cookie re-authenticated on the next request with no password and no authenticator
 * prompt.
 *
 * So the deadline cannot live in the session, which a remember-me revival replaces.
 * It lives on the user, written only by a real credential login.
 */
class MaxSessionAgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.max_session_hours' => 8]);
    }

    public function test_a_session_older_than_the_limit_is_refused(): void
    {
        $user = User::factory()->create(['is_active' => true, 'last_login_at' => now()->subHours(9)]);

        $this->actingAs($user)->getJson('/api/user')
            ->assertStatus(401)
            ->assertJsonPath('reason', 'max_session_age');
    }

    public function test_a_session_inside_the_limit_is_fine(): void
    {
        $user = User::factory()->create(['is_active' => true, 'last_login_at' => now()->subHours(7)]);

        $this->actingAs($user)->getJson('/api/user')->assertOk();
    }

    public function test_polling_does_not_extend_the_limit(): void
    {
        // The whole point: activity used to renew the session forever. Age is
        // measured from the login, so requests in between change nothing.
        $user = User::factory()->create(['is_active' => true, 'last_login_at' => now()->subHours(7)]);

        $this->actingAs($user)->getJson('/api/user')->assertOk();
        $this->travel(90)->minutes();
        $this->actingAs($user)->getJson('/api/user')->assertStatus(401);
    }

    public function test_an_unknown_login_time_is_not_treated_as_fresh(): void
    {
        // A session revived from a remember-me cookie never passes through the login
        // controller, so it has no recorded login. An age nothing established must
        // not be read as a new one.
        $user = User::factory()->create(['is_active' => true, 'last_login_at' => null]);

        $this->actingAs($user)->getJson('/api/user')->assertStatus(401);
    }

    public function test_a_wall_display_is_exempt(): void
    {
        // A display account signs into a mounted TV once and is meant to stay up.
        // Nobody is there at 3am to sign it back in.
        $user = User::factory()->create([
            'is_active' => true, 'role' => 'display', 'last_login_at' => now()->subDays(30),
        ]);

        $this->actingAs($user)->getJson('/api/user')->assertStatus(200);
    }

    public function test_logging_in_restarts_the_clock(): void
    {
        $user = User::factory()->create([
            'email' => 'noc@securasnmp.local',
            'password' => bcrypt('ChangeMe123!'),
            'is_active' => true,
            'last_login_at' => now()->subHours(20),
        ]);

        $this->postJson('/api/login', ['email' => 'noc@securasnmp.local', 'password' => 'ChangeMe123!'])
            ->assertOk();

        $this->assertTrue($user->fresh()->last_login_at->greaterThan(now()->subMinute()));
    }

    public function test_the_limit_can_be_turned_off(): void
    {
        config(['auth.max_session_hours' => 0]);
        $user = User::factory()->create(['is_active' => true, 'last_login_at' => now()->subDays(5)]);

        $this->actingAs($user)->getJson('/api/user')->assertOk();
    }

    /** AUTH-05: a fresh login on device B does not extend device A's session. */
    public function test_a_new_login_elsewhere_does_not_extend_an_old_session(): void
    {
        // The account's last credential login is fresh (device B), but this session
        // (device A) was opened nine hours ago. Its own clock decides.
        $user = User::factory()->create(['is_active' => true, 'last_login_at' => now()]);

        $this->actingAs($user)
            ->withSession(['auth_session' => ['user' => $user->id, 'login_at' => now()->subHours(9)->timestamp, 'epoch' => 0]])
            ->getJson('/api/user')
            ->assertStatus(401)
            ->assertJsonPath('reason', 'max_session_age');
    }

    /** AUTH-05: a credential login starts this session's own clock. */
    public function test_login_records_the_login_time_in_the_session(): void
    {
        $user = User::factory()->create([
            'email' => 'clock@securasnmp.local',
            'password' => bcrypt('ChangeMe123!'),
            'is_active' => true,
        ]);

        $this->postJson('/api/login', ['email' => 'clock@securasnmp.local', 'password' => 'ChangeMe123!'])
            ->assertOk();

        $this->assertSame($user->id, session('auth_session.user'));
        $this->assertEqualsWithDelta(now()->timestamp, session('auth_session.login_at'), 5);
    }

    /** A cookie left on a forgotten machine must not open a session because its owner signed in elsewhere today. */
    public function test_a_remember_cookie_does_not_borrow_a_login_made_on_another_device(): void
    {
        $user = User::factory()->create(['is_active' => true, 'role' => 'admin', 'last_login_at' => now(), 'remember_token' => 'left-behind']);
        $cookie = $user->id.'|left-behind|'.$user->password;

        $this->withCredentials()->withCookie(Auth::guard('web')->getRecallerName(), $cookie)
            ->getJson('/api/user', ['Referer' => config('app.url')])
            ->assertStatus(401);
        $this->assertNotSame('left-behind', $user->fresh()->remember_token, 'the cookie is dead afterwards');
    }

    /** The cookie may sign in on a route that has no age check. The request after it must still be refused. */
    public function test_a_revival_on_another_route_is_not_taken_for_a_typed_login(): void
    {
        $user = User::factory()->create(['is_active' => true, 'role' => 'admin', 'last_login_at' => now()]);

        $this->actingAs($user)->withSession([EnforceMaxSessionAge::REVIVED => $user->id])
            ->getJson('/api/user')->assertStatus(401);
    }

    public function test_the_cookie_sign_in_leaves_its_mark_in_the_session(): void
    {
        $user = User::factory()->create(['is_active' => true, 'role' => 'admin']);
        $this->get('/login');   // a request with a session

        event(new Login('web', $user, true));

        $this->assertSame($user->id, request()->hasSession() ? request()->session()->get(EnforceMaxSessionAge::REVIVED) : null);
    }

    public function test_only_a_wall_display_is_given_a_remember_cookie(): void
    {
        config(['auth.mfa_enforced' => false]);
        $recaller = Auth::guard('web')->getRecallerName();
        foreach (['admin' => false, 'display' => true] as $role => $expected) {
            $user = User::factory()->create(['is_active' => true, 'role' => $role, 'password' => bcrypt('Sup3r-long-secret!')]);
            $res = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'Sup3r-long-secret!', 'remember' => true], ['Referer' => config('app.url')]);
            $res->assertOk();
            $this->assertSame($expected, collect($res->headers->getCookies())->contains(fn ($c) => $c->getName() === $recaller && $c->getValue() !== ''), $role);
            Auth::guard('web')->logout();
            $this->flushSession();
        }
    }
}
