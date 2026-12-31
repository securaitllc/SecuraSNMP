<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceNextHop;
use App\Models\Site;
use App\Models\User;
use App\Services\CircuitMonitor;
use App\Services\SiteRefresh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_dns_notice_on_a_wan_port_does_not_mark_the_circuit_down(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '198.51.100.1', 'interface' => 'wan1', 'status' => 'up']);
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:262217:DNS resolution failed for at least one of the IPSLA targets in sla.example.test,8.8.8.8,8.8.4.4 on Port wan1 tunnel N/A label DIA1', 'severity' => 'warning', 'description' => 'DNS resolution for one of the IPSLA targets failed', 'first_seen_at' => now(), 'cleared_at' => null]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan1', 'gateway_ip' => '198.51.100.1', 'monitored_ip' => '198.51.100.1', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 12.0]))->check($circuit->fresh());
        $this->assertSame('up', $circuit->fresh()->status);

        $topo = $this->actingAs(User::factory()->create())->getJson("/api/sites/{$site->id}/topology")->assertOk();
        $this->assertNotSame('critical', $topo->json('incident.severity'));
    }

    public function test_the_ipsla_monitor_down_alarm_still_marks_the_circuit_down(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:262189:Ping for sla.example.test,8.8.8.8 on Port wan1 tunnel N/A label DIA1', 'severity' => 'warning', 'description' => 'IP SLA monitor Down', 'first_seen_at' => now(), 'cleared_at' => null]);
        $circuit = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan1', 'gateway_ip' => '198.51.100.1', 'monitored_ip' => '198.51.100.1', 'status' => 'up', 'monitor_via' => 'icmp']);

        (new CircuitMonitor(fn (string $ip) => ['loss' => 0, 'rtt' => 12.0]))->check($circuit->fresh());
        $this->assertSame('down', $circuit->fresh()->status);
    }

    public function test_refresh_reads_the_site_and_reports_who_answered(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'status' => 'active', 'name' => 'edge-a']);
        $quiet = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'status' => 'active', 'name' => 'edge-b']);
        DeviceNextHop::create(['device_id' => $quiet->id, 'ip_address' => '198.51.100.9', 'interface' => 'wan0', 'status' => 'up', 'last_checked_at' => now()->subHour()]);
        $other = Device::factory()->create(['role' => 'edgeconnect', 'status' => 'active']);

        $ran = [];
        $this->app->instance(SiteRefresh::class, new SiteRefresh(function (array $jobs) use (&$ran, $edge) {
            $ran = $jobs;
            DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '198.51.100.1', 'interface' => 'wan0', 'status' => 'up', 'last_checked_at' => now()]);
        }));

        $res = $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/sites/{$site->id}/topology/refresh")->assertOk();
        $rows = collect($res->json('devices'))->keyBy('name');
        $this->assertTrue($rows['edge-a']['next_hops']);
        $this->assertFalse($rows['edge-b']['next_hops']);
        $this->assertContains(['nexthops:poll-device', $edge->id], $ran);
        $this->assertNotContains($other->id, array_column($ran, 1));

        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))->postJson("/api/sites/{$site->id}/topology/refresh")->assertForbidden();
    }

    public function test_a_wan_that_lost_its_tunnels_is_named_while_the_overlays_stay_up(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'edge-a']);
        Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'CableCo', 'wan_interface' => 'wan0', 'gateway_ip' => '198.51.100.1', 'monitored_ip' => '198.51.100.1']);
        Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'FiberCo', 'wan_interface' => 'wan1', 'gateway_ip' => '203.0.113.1', 'monitored_ip' => '203.0.113.1']);
        $block = fn (string $name, string $kind, string $ip, string $oper) => "Tunnel {$name}({$kind}_7) state\n  Admin: up\n  Oper: {$oper}\n  Local IP address: {$ip}\n";
        $out = $block('to_HUB-A_Default', 'bondedTunnel', '0.0.0.0', 'Up - Active')
            .$block('to_HUB-A_CABLE-INET', 'tunnel', '198.51.100.2', 'Down')
            .$block('to_HUB-B_CABLE-INET', 'tunnel', '198.51.100.2', 'Down')
            .$block('to_HUB-A_FIBER-INET', 'tunnel', '203.0.113.2', 'Up - Active')
            ."Tunnel to_HUB-B_FIBER-INET(tunnel_9) state\n";   // cut off: says nothing
        (new \App\Services\SshVerifier(fn () => ['show tunnel' => $out]))->verify($edge);

        $this->assertSame(3, \App\Models\TunnelPath::count());
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:65537:Tunnel', 'severity' => 'critical', 'description' => 'Tunnel down', 'first_seen_at' => now(), 'cleared_at' => null]);

        $res = $this->actingAs(User::factory()->create())->getJson("/api/sites/{$site->id}/topology")->assertOk();
        $node = collect($res->json('nodes'))->firstWhere('label', 'edge-a');
        $this->assertSame('2 of 3 WAN tunnels down', $node['tunnels']);
        $this->assertSame(['wan' => 'WAN0 CableCo', 'total' => 2, 'down' => 2], $node['wan_paths']['by_wan'][0]);
        $this->assertSame(['wan' => 'WAN1 FiberCo', 'total' => 1, 'down' => 0], $node['wan_paths']['by_wan'][1]);
        $this->assertFalse($node['tunnels_stale']);
        $this->assertStringContainsString('2 of 3 WAN tunnels down (WAN0 CableCo 2 of 2); all 1 overlay tunnels still up on the other WAN', $res->json('incident.layers.tunnels.label'));
    }

    public function test_a_tunnel_alarm_with_no_per_wan_reading_claims_no_count(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'edge-a']);
        \App\Models\Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'up']);
        DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:65537:Tunnel', 'severity' => 'critical', 'description' => 'Tunnel down', 'first_seen_at' => now(), 'cleared_at' => null]);

        $res = $this->actingAs(User::factory()->create())->getJson("/api/sites/{$site->id}/topology")->assertOk();
        $node = collect($res->json('nodes'))->firstWhere('label', 'edge-a');
        $this->assertSame('tunnel alarm, count not known', $node['tunnels']);
        $this->assertNull($node['wan_paths']);
        $this->assertStringContainsString('which tunnels is not known yet', $res->json('incident.layers.tunnels.label'));
    }
}
