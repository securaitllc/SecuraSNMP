<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The read endpoints any signed-in user can call take their parameters from the
 * query string. A list where one value is expected must be refused, not crash.
 */
class ReadEndpointParameterTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_list_where_one_value_is_expected_is_refused_not_a_server_error(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);
        $site = Site::factory()->create();
        $device = Device::factory()->create(['site_id' => $site->id]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id]);

        $urls = [
            '/api/ipam/space?supernet[]=1',
            '/api/ipam/reservations?cidr[]=1',
            '/api/flows/overview?q[]=1',
            '/api/flows/overview?hours[]=2',
            '/api/flows/timeseries?q[]=1',
            '/api/flows/values?field[]=1',
            '/api/flows/values?term[]=1',
            '/api/flows/resolve?ips[]=1',
            '/api/flows/search?q[]=1',
            '/api/flows/search?device_id[]=1',
            "/api/devices/{$device->id}/flows/top-talkers?metric[]=1",
            "/api/devices/metrics?device_id={$device->id}&range[]=1",
            "/api/interfaces/metrics?device_id={$device->id}&range[]=1",
            "/api/tunnels/metrics?device_id={$device->id}&range[]=1",
            "/api/circuits/metrics?circuit_id={$circuit->id}&range[]=1",
            "/api/circuits/{$circuit->id}/path-metrics?range[]=1",
            '/api/mac-addresses?q[]=1',
        ];
        foreach ($urls as $url) {
            $this->assertSame(422, $this->actingAs($viewer)->getJson($url)->status(), $url);
        }
    }

    public function test_the_same_endpoints_still_answer_ordinary_requests(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);
        $site = Site::factory()->create();
        $device = Device::factory()->create(['site_id' => $site->id]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id]);

        $urls = [
            '/api/ipam/space',
            '/api/ipam/reservations?cidr=10.24.5.0/24',
            '/api/flows/overview?q=&hours=6',
            '/api/flows/timeseries?q=&hours=24',
            '/api/flows/values?field=app&term=&hours=1',
            '/api/flows/resolve?ips=',
            '/api/flows/search?q=&hours=1',
            "/api/flows/search?hours=1&device_id={$device->id}",
            "/api/devices/{$device->id}/flows/top-talkers?metric=packets",
            "/api/devices/metrics?device_id={$device->id}&range=7d",
            "/api/interfaces/metrics?device_id={$device->id}",
            "/api/tunnels/metrics?device_id={$device->id}&range=1h",
            "/api/circuits/metrics?circuit_id={$circuit->id}&range=30d",
            "/api/circuits/{$circuit->id}/path-metrics",
            '/api/mac-addresses?q=10.24.5.',
        ];
        foreach ($urls as $url) {
            $this->assertSame(200, $this->actingAs($viewer)->getJson($url)->status(), $url);
        }
    }
}
