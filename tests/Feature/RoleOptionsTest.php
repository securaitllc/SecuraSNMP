<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use App\Support\Access;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A super admin gives an option to a role or takes it away; the role ladder is the
 * default everywhere else.
 */
class RoleOptionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Access::forget();
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    public function test_every_listed_route_exists_and_its_default_matches_the_route_gate(): void
    {
        $byRoute = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            $required = 'viewer';
            foreach ($route->gatherMiddleware() as $m) {
                if (is_string($m) && str_starts_with($m, 'role:')) {
                    $role = substr($m, 5);
                    if (Roles::rank($role) > Roles::rank($required)) {
                        $required = $role;
                    }
                }
            }
            foreach ($route->methods() as $method) {
                $byRoute[$method.' '.substr($route->uri(), 4)] = $required;
            }
        }

        foreach (Access::FEATURES as $key => [, , $default, $routes]) {
            foreach ($routes as $listed) {
                if (str_ends_with($listed, '*')) {
                    $hits = array_filter($byRoute, fn ($k) => str_starts_with($k, substr($listed, 0, -1)), ARRAY_FILTER_USE_KEY);
                    $this->assertNotEmpty($hits, "{$key}: nothing matches {$listed}");
                } else {
                    $this->assertArrayHasKey($listed, $byRoute, "{$key}: no such route {$listed}");
                    $hits = [$listed => $byRoute[$listed]];
                }
                foreach ($hits as $route => $required) {
                    $this->assertSame($default, $required, "{$key}: {$route} is gated at {$required}, the option says {$default}");
                    $this->assertSame($key, Access::featureFor(...explode(' ', $route, 2)), "{$route} resolves to another option");
                }
            }
        }
    }

    public function test_without_changes_the_role_ladder_decides(): void
    {
        $this->actingAs($this->user('viewer'))->getJson('/api/trace?q=10.24.1.9')->assertOk();
        $this->actingAs($this->user('viewer'))->getJson('/api/isp-tasks')->assertForbidden();
        $this->actingAs($this->user('helpdesk'))->getJson('/api/isp-tasks')->assertOk();
        $this->actingAs($this->user('helpdesk'))->postJson('/api/alerts/acknowledge', [])->assertForbidden();
    }

    public function test_an_option_can_be_taken_from_a_role_and_given_to_a_lower_one(): void
    {
        Access::save(['helpdesk' => ['view.trace' => false, 'alarms.act' => true, 'isp_tasks' => false]]);

        $agent = $this->user('helpdesk');
        $this->actingAs($agent)->getJson('/api/trace?q=10.24.1.9')->assertForbidden();
        // The same page asked for with HEAD is the same page.
        $this->actingAs($agent)->json('HEAD', '/api/trace?q=10.24.1.9')->assertForbidden();
        $this->actingAs($agent)->getJson('/api/isp-tasks')->assertForbidden();
        // Given: the gate lets it through to the controller (422 = it validated the body).
        $this->actingAs($agent)->postJson('/api/alerts/acknowledge', [])->assertStatus(422);

        // Other roles are untouched.
        $this->actingAs($this->user('viewer'))->getJson('/api/trace?q=10.24.1.9')->assertOk();
        $this->actingAs($this->user('viewer'))->postJson('/api/alerts/acknowledge', [])->assertForbidden();
        $this->actingAs($this->user('analyst'))->getJson('/api/isp-tasks')->assertOk();

        $access = $this->actingAs($agent)->getJson('/api/user')->assertOk()->json('access');
        $this->assertFalse($access['view.trace']);
        $this->assertTrue($access['alarms.act']);
        $this->assertTrue($access['notes']);
    }

    public function test_a_super_admin_keeps_everything_and_a_wall_screen_gains_nothing(): void
    {
        Access::save(['admin' => ['view.trace' => false]]);

        $this->actingAs($this->user('super_admin'))->getJson('/api/trace?q=10.24.1.9')->assertOk();
        $this->actingAs($this->user('admin'))->getJson('/api/trace?q=10.24.1.9')->assertForbidden();
        $this->assertFalse(Access::allows($this->user('display'), 'view.trace'));
    }

    public function test_what_is_not_an_option_cannot_be_given(): void
    {
        Access::save(['helpdesk' => ['sites.edit' => true]]);
        $agent = $this->user('helpdesk');

        // Sites are an option; users and credentials are not, whatever is stored.
        $this->actingAs($agent)->postJson('/api/sites', [])->assertStatus(422);
        $this->actingAs($agent)->getJson('/api/users')->assertForbidden();
        $this->actingAs($agent)->getJson('/api/ssh-credentials')->assertForbidden();
        $this->actingAs($agent)->getJson('/api/role-access')->assertForbidden();
    }

    public function test_only_a_super_admin_reads_and_sets_the_options(): void
    {
        $this->actingAs($this->user('admin'))->getJson('/api/role-access')->assertForbidden();
        $this->actingAs($this->user('admin'))->putJson('/api/role-access', ['access' => ['admin' => ['view.trace' => true]]])->assertForbidden();

        $owner = $this->user('super_admin');
        $this->actingAs($owner)->getJson('/api/role-access')->assertOk()
            ->assertJsonPath('roles', Access::ROLES)->assertJsonPath('features.0.key', 'view.topology');

        $this->actingAs($owner)->putJson('/api/role-access', ['access' => ['helpdesk' => ['view.flows' => false, 'tools' => true]]])->assertOk();
        // Only the difference from the default is kept.
        $this->assertDatabaseCount('role_access', 1);
        $this->assertDatabaseHas('role_access', ['role' => 'helpdesk', 'feature' => 'view.flows', 'allowed' => false]);

        // Back to the default removes the row.
        $this->actingAs($owner)->putJson('/api/role-access', ['access' => ['helpdesk' => ['view.flows' => true]]])->assertOk();
        $this->assertDatabaseCount('role_access', 0);

        $this->actingAs($owner)->putJson('/api/role-access', ['access' => ['super_admin' => ['view.flows' => false]]])->assertStatus(422);
        $this->actingAs($owner)->putJson('/api/role-access', ['access' => ['helpdesk' => ['users' => true]]])->assertStatus(422);
    }

    public function test_isp_tasks_go_with_the_carrier_mail_they_show(): void
    {
        Access::save(['helpdesk' => ['carrier.read' => false]]);
        $agent = $this->user('helpdesk');

        $this->assertFalse(Access::allows($agent, 'isp_tasks'));
        $this->actingAs($agent)->getJson('/api/isp-tasks')->assertForbidden();
    }

    public function test_a_saved_change_is_served_at_once(): void
    {
        $agent = $this->user('helpdesk');
        $this->assertTrue(Access::allows($agent, 'view.mac'));   // fills the cache

        Access::save(['helpdesk' => ['view.mac' => false]]);

        $this->assertFalse(Access::allows($agent, 'view.mac'));
        $this->actingAs($agent)->getJson('/api/mac-addresses?q=aa:bb')->assertForbidden();
        // The search box does not hand the same data back.
        $this->actingAs($agent)->getJson('/api/search?q=10.24.1.9')->assertOk();
    }

    public function test_an_option_cannot_be_given_without_the_option_it_needs(): void
    {
        $boss = $this->user('super_admin');
        $this->actingAs($boss)->putJson('/api/role-access', ['access' => ['viewer' => ['isp_tasks' => true]]])
            ->assertStatus(422);
        $this->assertNull(Access::override('viewer', 'isp_tasks'));

        $this->actingAs($boss)->putJson('/api/role-access', ['access' => ['viewer' => ['isp_tasks' => true, 'carrier.read' => true]]])
            ->assertOk();
        $this->actingAs($this->user('viewer'))->getJson('/api/isp-tasks')->assertOk();

        // Taking the needed option alone is refused too.
        $this->actingAs($boss)->putJson('/api/role-access', ['access' => ['viewer' => ['carrier.read' => false]]])
            ->assertStatus(422);
    }

    public function test_a_copy_read_before_a_save_is_not_served_after_it(): void
    {
        Access::overrides();                       // a request reads the table…
        $staleKey = 'role_access.overrides.'.(int) \Illuminate\Support\Facades\Cache::get('role_access.overrides.version', 0);
        Access::save(['helpdesk' => ['view.trace' => false]]);
        \Illuminate\Support\Facades\Cache::put($staleKey, [], 60);   // …and stores its older copy after the save

        $this->assertFalse(Access::allows($this->user('helpdesk'), 'view.trace'));
    }

    public function test_an_analyst_reaches_the_cable_test_and_help_desk_does_not(): void
    {
        $device = \App\Models\Device::factory()->create(['vendor' => 'cisco']);
        // Past both gates, the analyst gets the vendor answer; the help desk gets refused.
        $this->actingAs($this->user('analyst'))->postJson("/api/devices/{$device->id}/tools/tdr", ['interface' => 'ge-0/0/1'])->assertStatus(422);
        $this->actingAs($this->user('helpdesk'))->postJson("/api/devices/{$device->id}/tools/tdr", ['interface' => 'ge-0/0/1'])->assertForbidden();
    }
}
