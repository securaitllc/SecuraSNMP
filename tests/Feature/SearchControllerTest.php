<?php

namespace Tests\Feature;

use App\Models\ArpEntry;
use App\Models\Circuit;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceHardwareChange;
use App\Models\DeviceInterface;
use App\Models\DeviceMember;
use App\Models\MacAddress;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchControllerTest extends TestCase
{
    use RefreshDatabase;

    /** INJ-01: `%%` is two literal percent signs, not a scan of five tables. */
    public function test_inj01_wildcard_search_term_does_not_match_every_row(): void
    {
        $site = Site::factory()->create(['name' => 'Orlando']);
        Device::factory()->create(['site_id' => $site->id, 'name' => 'ORL-SW1']);
        Circuit::factory()->create(['site_id' => $site->id]);

        $results = $this->actingAs(User::factory()->create())->getJson('/api/search?q=%25%25')->assertOk()->json();

        $this->assertSame([], $results, 'a literal %% must not act as a wildcard');
    }

    /** INJ-02: an escaped `_` matches only itself on every driver. */
    public function test_inj02_underscore_matches_literally(): void
    {
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'name' => 'core_sw']);
        Device::factory()->create(['site_id' => $site->id, 'name' => 'corexsw']);

        $labels = array_column($this->actingAs(User::factory()->create())->getJson('/api/search?q=core_')->assertOk()->json(), 'label');

        $this->assertSame(['core_sw'], $labels);
    }

    /** INJ-02: the alarm log search escapes through the same ESCAPE-clause helper. */
    public function test_inj02_alarm_log_search_matches_wildcards_literally(): void
    {
        $device = Device::factory()->create(['site_id' => Site::factory()->create()->id]);
        DeviceAlarm::factory()->create(['device_id' => $device->id, 'description' => 'Disk 95% full']);
        DeviceAlarm::factory()->create(['device_id' => $device->id, 'description' => 'Disk 950 full']);
        $user = User::factory()->create();

        $this->assertSame(['Disk 95% full'], array_column($this->actingAs($user)->getJson('/api/alarms/log?q='.urlencode('95%'))->assertOk()->json('alarms'), 'description'));
    }
    /** A serial off a shipping label finds the device and names its site. */
    public function test_current_serial_finds_the_device_and_its_site(): void
    {
        $site = Site::factory()->create(['name' => '#133 Charleston SC']);
        Device::factory()->create(['site_id' => $site->id, 'name' => 'SC133-ECB01', 'serial_number' => '001BBC3EB508']);

        $hits = $this->actingAs(User::factory()->create())->getJson('/api/search?q=001bbc3eb508')->assertOk()->json();

        $this->assertCount(1, $hits);
        $this->assertSame('SC133-ECB01', $hits[0]['label']);
        $this->assertStringContainsString('#133 Charleston SC', $hits[0]['sub']);
        $this->assertStringContainsString('serial 001BBC3EB508', $hits[0]['sub']);
    }

    /** The serial of a replaced unit resolves from the hardware-change trail, once. */
    public function test_old_serial_from_the_hardware_change_trail_finds_the_site(): void
    {
        $site = Site::factory()->create(['name' => '#133 Charleston SC']);
        $device = Device::factory()->create(['site_id' => $site->id, 'name' => 'SC133-ECB01', 'serial_number' => 'NEWEST', 'previous_serial_number' => 'MIDDLE', 'hardware_changed_at' => '2026-11-01 10:00:00']);
        DeviceHardwareChange::create(['device_id' => $device->id, 'field' => 'serial_number', 'old_value' => '001BBC369EA8', 'new_value' => 'MIDDLE', 'detected_at' => '2026-10-09 15:59:32']);
        DeviceHardwareChange::create(['device_id' => $device->id, 'field' => 'serial_number', 'old_value' => 'MIDDLE', 'new_value' => 'NEWEST', 'detected_at' => '2026-11-01 10:00:00']);

        $hits = $this->actingAs(User::factory()->create())->getJson('/api/search?q=001BBC369EA8')->assertOk()->json();

        $this->assertCount(1, $hits);
        $this->assertSame('device', $hits[0]['type']);
        $this->assertSame($device->id, $hits[0]['id']);
        $this->assertStringContainsString('#133 Charleston SC', $hits[0]['sub']);
        $this->assertStringContainsString('was serial 001BBC369EA8', $hits[0]['sub']);
        $this->assertStringContainsString('replaced 2026-10-09 by MIDDLE', $hits[0]['sub']);

        // previous_serial_number is matched on the device row itself, not duplicated from the trail.
        $hits = $this->actingAs(User::factory()->create())->getJson('/api/search?q=MIDDLE')->assertOk()->json();
        $this->assertCount(1, $hits);
        $this->assertStringContainsString('was serial MIDDLE · replaced 2026-11-01 by NEWEST', $hits[0]['sub']);
    }

    /** A Virtual Chassis member serial lands on the stack it belongs to. */
    public function test_virtual_chassis_member_serial_finds_the_stack(): void
    {
        $site = Site::factory()->create(['name' => 'Orlando']);
        $device = Device::factory()->create(['site_id' => $site->id, 'name' => 'ORL-SW1', 'serial_number' => 'MASTER1']);
        DeviceMember::create(['device_id' => $device->id, 'member_id' => 1, 'serial_number' => 'MEMBER2']);

        $hits = $this->actingAs(User::factory()->create())->getJson('/api/search?q=MEMBER2')->assertOk()->json();

        $this->assertCount(1, $hits);
        $this->assertSame('ORL-SW1', $hits[0]['label']);
        $this->assertStringContainsString('member serial MEMBER2', $hits[0]['sub']);
    }

    /**
     * An endpoint IP is only in the ARP store. The quick search never looked there, so
     * 10.200.84.101 found nothing (or a stale LLDP neighbour) while MAC Search found the
     * endpoint on its switch port. Both must now give the same answer.
     */
    public function test_an_endpoint_ip_finds_the_same_switch_port_as_mac_search(): void
    {
        $site = Site::factory()->create(['name' => '#184 Tampa']);
        $router = Device::factory()->create(['site_id' => $site->id, 'name' => 'TPA-FW']);
        $switch = Device::factory()->create(['site_id' => $site->id, 'name' => 'TPA-SW1']);
        $port = DeviceInterface::factory()->create(['device_id' => $switch->id, 'if_name' => 'ge-0/0/12']);
        ArpEntry::create(['device_id' => $router->id, 'site_id' => $site->id, 'ip' => '10.200.84.101',
            'mac' => 'AC:23:16:10:00:E0', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        MacAddress::create(['device_id' => $switch->id, 'device_interface_id' => $port->id, 'mac' => 'AC:23:16:10:00:E0',
            'vlan' => 20, 'oui_vendor' => 'Verkada', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $user = User::factory()->create();

        $hit = collect($this->actingAs($user)->getJson('/api/search?q=10.200.84.101')->assertOk()->json())
            ->firstWhere('label', '10.200.84.101');

        $this->assertNotNull($hit, 'the quick search must find the endpoint IP');
        $this->assertStringContainsString('AC:23:16:10:00:E0', $hit['sub']);
        $this->assertStringContainsString('TPA-SW1 · ge-0/0/12', $hit['sub']);
        $this->assertStringContainsString('vlan 20', $hit['sub']);
        $this->assertSame('/mac-search?q=10.200.84.101', $hit['route']);

        $mac = $this->actingAs($user)->getJson('/api/mac-addresses?q=10.200.84.101')->assertOk()->json('data.0');
        $this->assertSame('AC:23:16:10:00:E0', $mac['mac']);
        $this->assertSame('TPA-SW1', $mac['device_name']);
        $this->assertSame('ge-0/0/12', $mac['interface_name']);
    }

    /** 10.200.84.101 stripped to 1020084101 used to match any MAC holding those digits. */
    public function test_an_ip_is_not_read_as_a_mac_fragment(): void
    {
        $switch = Device::factory()->create(['site_id' => Site::factory()->create()->id]);
        MacAddress::create(['device_id' => $switch->id, 'mac' => '10:20:08:41:01:FF', 'vlan' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now()]);

        $labels = array_column($this->actingAs(User::factory()->create())->getJson('/api/search?q=10.200.84.101')->assertOk()->json(), 'label');

        $this->assertNotContains('10:20:08:41:01:FF', $labels);
    }

    public function test_a_complete_ip_address_matches_only_that_address(): void
    {
        $site = \App\Models\Site::factory()->create();
        $device = \App\Models\Device::factory()->create(['site_id' => $site->id]);
        foreach (['10.200.80.10' => 'AA:AA:AA:00:00:10', '10.200.80.100' => 'AA:AA:AA:00:01:00', '10.200.80.101' => 'AA:AA:AA:00:01:01'] as $ip => $mac) {
            \App\Models\ArpEntry::create(['device_id' => $device->id, 'site_id' => $site->id, 'ip' => $ip, 'mac' => $mac, 'first_seen_at' => now(), 'last_seen_at' => now()]);
            \App\Models\MacAddress::create(['device_id' => $device->id, 'mac' => $mac, 'vlan' => 'X', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }
        // Its digits, 1020080101, sit inside this MAC. It is not a match for the address.
        \App\Models\MacAddress::create(['device_id' => $device->id, 'mac' => '10:20:08:01:01:FF', 'vlan' => 'X', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $user = \App\Models\User::factory()->create();

        $labels = fn (string $q) => collect($this->actingAs($user)->getJson('/api/search?q='.$q)->assertOk()->json())->where('type', 'endpoint')->pluck('label')->sort()->values()->all();
        $this->assertSame(['10.200.80.10'], $labels('10.200.80.10'));
        $this->assertSame(['10.200.80.101'], $labels('10.200.80.101'));
        $this->assertCount(3, $labels('10.200.80.'), 'an unfinished address is still a prefix');

        $macs = fn (string $q) => collect($this->actingAs($user)->getJson('/api/mac-addresses?q='.$q)->assertOk()->json('data'))->pluck('mac')->sort()->values()->all();
        $this->assertSame(['AA:AA:AA:00:01:01'], $macs('10.200.80.101'));
        $this->assertSame(['AA:AA:AA:00:00:10'], $macs('10.200.80.10'));
    }
}
