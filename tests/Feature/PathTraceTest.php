<?php

namespace Tests\Feature;

use App\Models\ArpEntry;
use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\LldpNeighbor;
use App\Models\MacAddress;
use App\Models\Site;
use App\Models\User;
use App\Services\PathTraceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PathTraceTest extends TestCase
{
    use RefreshDatabase;

    private const MAC = '14:00:E9:23:47:FF';

    private function sees(Device $switch, string $port, int $ifIndex, array $extra = []): void
    {
        $iface = DeviceInterface::factory()->create(['device_id' => $switch->id, 'if_index' => $ifIndex, 'if_name' => $port]);
        MacAddress::create(array_merge([
            'device_id' => $switch->id, 'device_interface_id' => $iface->id, 'mac' => self::MAC, 'vlan' => 'VOICE',
            'oui_vendor' => 'Mitel', 'first_seen_at' => now()->subDay(), 'last_seen_at' => now(),
        ], $extra));
    }

    /** Access switch -> core switch -> edge, with the phone on the access switch. */
    private function site(string $name = '#049 Apopka FL'): array
    {
        $site = Site::factory()->create(['name' => $name]);
        $access = Device::factory()->create(['site_id' => $site->id, 'name' => 'SC049SWA002', 'role' => 'switch']);
        $core = Device::factory()->create(['site_id' => $site->id, 'name' => 'SC049SWA001', 'role' => 'switch']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'name' => 'SC049-EC01', 'role' => 'edgeconnect']);

        LldpNeighbor::create(['device_id' => $access->id, 'local_port' => 'xe-0/1/0.0', 'remote_sysname' => 'SC049SWA001.example.com', 'remote_port' => 'xe-0/1/2', 'neighbor_type' => 'switch', 'remote_device_id' => $core->id, 'last_seen_at' => now()]);
        LldpNeighbor::create(['device_id' => $core->id, 'local_port' => 'xe-0/1/2', 'remote_sysname' => 'SC049SWA002', 'remote_port' => 'xe-0/1/0', 'neighbor_type' => 'switch', 'remote_device_id' => $access->id, 'last_seen_at' => now()]);
        LldpNeighbor::create(['device_id' => $core->id, 'local_port' => 'ge-0/0/47', 'remote_sysname' => 'SC049-EC01', 'remote_port' => 'lan0', 'neighbor_type' => 'switch', 'remote_device_id' => $edge->id, 'last_seen_at' => now()]);

        return [$site, $access, $core, $edge];
    }

    public function test_a_mac_is_traced_from_its_access_port_up_through_the_switches_to_the_gateway(): void
    {
        [$site, $access, $core, $edge] = $this->site();
        $this->sees($access, 'ge-0/0/12', 12);
        $this->sees($core, 'xe-0/1/2', 502);
        LldpNeighbor::create(['device_id' => $access->id, 'local_port' => 'ge-0/0/12', 'remote_sysname' => 'regDN 500310,MINET_6920', 'extension' => '500310', 'neighbor_type' => 'phone', 'endpoint_model' => 'Mitel 6920', 'last_seen_at' => now()]);
        ArpEntry::create(['device_id' => $edge->id, 'site_id' => $site->id, 'ip' => '10.49.20.31', 'mac' => self::MAC, 'interface' => 'lan0.20', 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $out = (new PathTraceService)->trace('1400.e923.47ff');

        $this->assertSame('mac', $out['kind']);
        $t = $out['trace'];
        $this->assertSame('present', $t['state']);
        $this->assertSame('#049 Apopka FL', $t['site']['name']);
        $this->assertSame('Extension 500310', $t['target']['name']);
        $this->assertStringContainsString('The port reports Mitel 6920.', $t['hops'][0]['note']);
        $this->assertSame(['10.49.20.31'], $t['target']['ips']);
        $this->assertSame(
            [['access', 'SC049SWA002', 'ge-0/0/12'], ['transit', 'SC049SWA001', 'xe-0/1/2'], ['gateway', 'SC049-EC01', 'lan0.20']],
            array_map(fn ($h) => [$h['role'], $h['device_name'], $h['port']], $t['hops']),
        );
        $this->assertSame([], $t['also_seen']);
    }

    public function test_a_switch_below_the_access_switch_is_not_drawn_as_the_way_to_the_gateway(): void
    {
        // The gateway does not speak LLDP. It hangs off the main switch, which is also
        // where the device is plugged in; a second switch hangs below the main one and
        // sees the address on its uplink. The path is main switch -> gateway, nothing else.
        $site = Site::factory()->create(['name' => '#049 Apopka FL']);
        $main = Device::factory()->create(['site_id' => $site->id, 'name' => 'SC049SWA001', 'role' => 'switch']);
        $leaf = Device::factory()->create(['site_id' => $site->id, 'name' => 'SC049SWA002', 'role' => 'switch']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'name' => 'SC049-ECB01', 'role' => 'edgeconnect', 'ip_address' => '10.49.0.254']);
        LldpNeighbor::create(['device_id' => $leaf->id, 'local_port' => 'ge-0/0/47', 'remote_sysname' => 'SC049SWA001.example.com', 'remote_port' => 'ge-0/0/47', 'neighbor_type' => 'switch', 'last_seen_at' => now()]);

        $this->sees($main, 'ge-1/0/44', 544);
        $this->sees($leaf, 'ge-0/0/47', 47);
        ArpEntry::create(['device_id' => $edge->id, 'site_id' => $site->id, 'ip' => '10.49.0.40', 'mac' => self::MAC, 'interface' => ',Data', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        // The gateway's own address, and where each switch has learned it.
        ArpEntry::create(['device_id' => $main->id, 'site_id' => $site->id, 'ip' => '10.49.0.254', 'mac' => '00:1B:BC:00:00:01', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->sees($main, 'ge-0/1/3', 603, ['mac' => '00:1B:BC:00:00:01']);
        $this->sees($leaf, 'ge-0/0/47', 1047, ['mac' => '00:1B:BC:00:00:01', 'device_interface_id' => DeviceInterface::where('device_id', $leaf->id)->value('id')]);

        $t = (new PathTraceService)->trace('10.49.0.40')['trace'];

        $this->assertSame(
            [['access', 'SC049SWA001', 'ge-1/0/44'], ['gateway', 'SC049-ECB01', 'Data']],
            array_map(fn ($h) => [$h['role'], $h['device_name'], $h['port']], $t['hops']),
        );
        $this->assertStringContainsString('It connects to SC049SWA001 port ge-0/1/3.', $t['hops'][1]['note']);
        $this->assertSame(['SC049SWA002'], array_column($t['also_seen'], 'device_name'));
        $this->assertStringContainsString('On the link to SC049SWA001', $t['also_seen'][0]['note']);
    }

    public function test_an_ip_shared_by_two_sites_lists_both_and_traces_the_site_asked_for(): void
    {
        [$a, $accessA, , $edgeA] = $this->site('#049 Apopka FL');
        $b = Site::factory()->create(['name' => '#063 Baton Rouge LA']);
        $edgeB = Device::factory()->create(['site_id' => $b->id, 'name' => 'SC063-EC01', 'role' => 'edgeconnect']);
        $this->sees($accessA, 'ge-0/0/12', 12);
        ArpEntry::create(['device_id' => $edgeA->id, 'site_id' => $a->id, 'ip' => '192.168.255.10', 'mac' => self::MAC, 'first_seen_at' => now(), 'last_seen_at' => now()->subMinute()]);
        ArpEntry::create(['device_id' => $edgeB->id, 'site_id' => $b->id, 'ip' => '192.168.255.10', 'mac' => 'AA:BB:CC:00:00:01', 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $out = (new PathTraceService)->trace('192.168.255.10', $a->id);

        $this->assertSame('ip', $out['kind']);
        $this->assertCount(2, $out['candidates']);
        $this->assertSame(self::MAC, $out['trace']['target']['mac']);
        $this->assertSame('#049 Apopka FL', $out['trace']['site']['name']);
    }

    public function test_an_address_the_switch_no_longer_lists_is_reported_as_last_seen_not_as_present(): void
    {
        [, $access] = $this->site();
        $this->sees($access, 'ge-0/0/12', 12, ['absent_since' => now()->subHours(3), 'last_seen_at' => now()->subHours(4)]);

        $t = (new PathTraceService)->trace(self::MAC)['trace'];

        $this->assertSame('last_seen', $t['state']);
        $this->assertFalse($t['hops'][0]['present']);
        $this->assertStringContainsString('not proof of where it is now', implode(' ', $t['notes']));
    }

    public function test_a_mac_seen_only_on_links_between_switches_has_no_access_port_and_says_so(): void
    {
        [, $access] = $this->site();
        $this->sees($access, 'xe-0/1/0', 500);

        $t = (new PathTraceService)->trace(self::MAC)['trace'];

        $this->assertSame([], $t['hops']);
        $this->assertSame('unknown', $t['state']);
        $this->assertCount(1, $t['also_seen']);
        $this->assertStringContainsString('No access port found', $t['notes'][0]);
    }

    public function test_a_device_name_is_traced_link_by_link_to_the_site_edge(): void
    {
        $this->site();

        $out = (new PathTraceService)->trace('SC049SWA002');

        $this->assertSame('device', $out['kind']);
        // Wiring is not health: a drawn path must never claim the device is up.
        $this->assertSame('path', $out['trace']['state']);
        $this->assertSame(
            [['device', 'SC049SWA002', 'xe-0/1/0.0'], ['transit', 'SC049SWA001', 'ge-0/0/47'], ['edge', 'SC049-EC01', null]],
            array_map(fn ($h) => [$h['role'], $h['device_name'], $h['port']], $out['trace']['hops']),
        );
    }

    public function test_a_name_matching_several_devices_returns_the_choices_and_no_trace(): void
    {
        $this->site();

        $out = (new PathTraceService)->trace('SC049SWA');

        $this->assertNull($out['trace']);
        $this->assertCount(2, $out['candidates']);
    }

    public function test_the_endpoint_answers_any_signed_in_user_and_rejects_an_empty_query(): void
    {
        $this->site();
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->getJson('/api/trace?q=SC049-EC01')->assertOk()->assertJsonPath('trace.hops.0.role', 'device');
        $this->actingAs($viewer)->getJson('/api/trace')->assertStatus(422);
        $this->actingAs($viewer)->getJson('/api/trace?q=nothing-here')->assertOk()->assertJsonPath('kind', 'none');
    }

    /** A meter box hanging off a copier: the trace names the copier it shares the wall port with. */
    public function test_a_device_sharing_an_access_port_is_traced_to_the_device_beside_it(): void
    {
        [$site, $access, $core, $edge] = $this->site();
        $this->sees($access, 'ge-0/0/18', 18, ['oui_vendor' => 'Meter Maker']);
        $port = DeviceInterface::where('device_id', $access->id)->where('if_name', 'ge-0/0/18')->value('id');
        MacAddress::create(['device_id' => $access->id, 'device_interface_id' => $port, 'mac' => '02:00:5E:00:00:39', 'vlan' => 'PRINTERS',
            'oui_vendor' => 'Copier Maker', 'first_seen_at' => now()->subDay(), 'last_seen_at' => now()]);
        // Long gone from this port: not a lead.
        MacAddress::create(['device_id' => $access->id, 'device_interface_id' => $port, 'mac' => '02:00:5E:00:00:99', 'vlan' => 'PRINTERS',
            'first_seen_at' => now()->subDays(60), 'last_seen_at' => now()->subDays(30), 'absent_since' => now()->subDays(30)]);
        ArpEntry::create(['device_id' => $edge->id, 'site_id' => $site->id, 'ip' => '10.49.45.39', 'mac' => '02:00:5E:00:00:39', 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $t = (new PathTraceService)->trace(self::MAC)['trace'];

        $this->assertCount(1, $t['shares_port']);
        $this->assertSame('02:00:5E:00:00:39', $t['shares_port'][0]['mac']);
        $this->assertSame(['10.49.45.39'], $t['shares_port'][0]['ips']);
        $this->assertTrue($t['shares_port'][0]['present']);
        $this->assertStringContainsString('Copier Maker 10.49.45.39', implode(' ', $t['notes']));

        // A known-device label that already holds the address: said once, not twice.
        \App\Models\EndpointVerdict::create(['mac' => '02:00:5E:00:00:39', 'scope_site_id' => 0, 'verdict' => 'known', 'label' => 'Copier · static 10.49.45.39']);
        $notes = implode(' ', (new PathTraceService)->trace(self::MAC)['trace']['notes']);
        $this->assertSame(1, substr_count($notes, '10.49.45.39'));
    }

    public function test_a_device_alone_on_its_port_has_no_shared_port_lead(): void
    {
        [, $access] = $this->site();
        $this->sees($access, 'ge-0/0/12', 12);

        $this->assertSame([], (new PathTraceService)->trace(self::MAC)['trace']['shares_port']);
    }
}
