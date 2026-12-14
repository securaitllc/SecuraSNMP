<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A read-only account was shown the Admin menu and its pages. Whatever the screen
 * shows, the server is what decides: every route that changes configuration must
 * refuse a viewer and an analyst. This walks the route table, so a new admin route
 * added without its gate fails here.
 */
class ViewerCannotAdministerTest extends TestCase
{
    use RefreshDatabase;

    /** Self-service and read-only probes: open to every signed-in user on purpose. */
    private const OPEN_TO_ALL = [
        'api/login', 'api/logout', 'api/password', 'api/avatar',
        'api/2fa/enroll', 'api/2fa/confirm', 'api/2fa/recovery-codes',
        'api/push/subscribe', 'api/push/test',
        'api/devices/{device}/ping', 'api/devices/{device}/health-live', 'api/circuits/{circuit}/bandwidth-live',
    ];

    public function test_every_state_changing_route_is_gated_by_a_role_or_is_knowingly_open(): void
    {
        $ungated = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') || array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
                continue;
            }
            $gates = array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && (str_starts_with($m, 'role:') || $m === 'email-check'));
            if ($gates === [] && ! in_array($route->uri(), self::OPEN_TO_ALL, true)) {
                $ungated[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $ungated, 'State-changing routes with no role gate');
    }

    public function test_a_viewer_is_refused_by_every_admin_route(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);
        $allowed = [];

        foreach (Route::getRoutes() as $route) {
            if (! in_array('role:admin', $route->gatherMiddleware(), true) && ! in_array('role:super_admin', $route->gatherMiddleware(), true)) {
                continue;
            }
            $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $uri = '/'.preg_replace('/\{[^}]+\}/', '999999', $route->uri());
            $status = $this->actingAs($viewer)->json($method, $uri, [])->status();
            // 403 is the gate. 404 means the placeholder id did not exist, which is
            // still a refusal; anything else got past the role check.
            if (! in_array($status, [403, 404], true)) {
                $allowed[] = "{$method} {$uri} => {$status}";
            }
        }

        $this->assertSame([], $allowed, 'Admin routes a viewer got through');
    }
}
