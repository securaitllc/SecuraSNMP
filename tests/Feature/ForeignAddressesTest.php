<?php

namespace Tests\Feature;

use App\Jobs\DeliverAlertNotification;
use App\Models\ArpEntry;
use App\Models\Device;
use App\Models\EndpointAlert;
use App\Models\InterfaceAddress;
use App\Models\Site;
use App\Models\User;
use App\Services\EndpointAlerts;
use App\Services\ForeignAddresses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class ForeignAddressesTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private Device $gw;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = Site::factory()->create(['name' => '#024 Orlando']);
        $this->gw = Device::factory()->create(['site_id' => $this->site->id, 'name' => 'BRANCH-GW']);
        InterfaceAddress::create(['device_id' => $this->gw->id, 'ip' => '10.24.10.1', 'prefix_len' => 24, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        Bus::fake([DeliverAlertNotification::class]);
    }

    private function arp(string $ip, string $mac, $at = null, ?string $interface = null, bool $onSwitch = true): void
    {
        $at ??= now();
        if ($onSwitch && ! \App\Models\MacAddress::where('mac', $mac)->exists()) {
            \App\Models\MacAddress::create(['device_id' => $this->gw->id, 'mac' => $mac, 'vlan' => 'ENDPOINTS', 'first_seen_at' => $at, 'last_seen_at' => $at]);
        }
        ArpEntry::create(['device_id' => $this->gw->id, 'site_id' => $this->site->id, 'ip' => $ip, 'mac' => $mac,
            'interface' => $interface, 'first_seen_at' => $at, 'last_seen_at' => $at]);
    }

    /** Twenty ordinary devices on the site LAN, so a few odd addresses stay a small share. */
    private function lan(): void
    {
        foreach (range(20, 39) as $h) {
            $this->arp("10.24.10.{$h}", sprintf('00:11:22:00:10:%02X', $h));
        }
    }

    private function found(): array
    {
        return collect(app(ForeignAddresses::class)->find()['rows'])->keyBy('mac')->all();
    }

    public function test_a_phone_that_carried_a_hotspot_address_in_is_listed_as_carried_not_as_a_hotspot(): void
    {
        $this->lan();
        $this->arp('10.24.10.77', '06:AA:BB:00:00:44');
        $this->arp('172.20.10.3', '06:AA:BB:00:00:44');

        $row = $this->found()['06:AA:BB:00:00:44'];

        $this->assertSame('carried', $row['kind']);
        $this->assertSame('172.20.10.3', $row['ip']);
        $this->assertSame('10.24.10.77', $row['site_ip']);
        $this->assertSame('iPhone Personal Hotspot', $row['range']);
        $this->assertCount(1, $this->found(), 'ordinary LAN devices are not listed');
    }

    public function test_a_device_answering_as_the_hotspot_gateway_is_a_hotspot_and_raises_a_critical_alert(): void
    {
        $this->lan();
        $this->arp('192.168.137.1', '00:11:22:00:00:99');
        $this->arp('192.168.137.52', '00:11:22:00:00:9A');

        $found = $this->found();
        $this->assertSame('hotspot', $found['00:11:22:00:00:99']['kind']);
        $this->assertSame('stray', $found['00:11:22:00:00:9A']['kind']);

        $r = app(EndpointAlerts::class)->reconcile();
        $this->assertSame(1, $r['opened']);
        $alert = EndpointAlert::sole();
        $this->assertSame(['hotspot', '00:11:22:00:00:99', '192.168.137.1'], [$alert->kind, $alert->mac, $alert->ip]);
        Bus::assertDispatched(DeliverAlertNotification::class, 1);

        // Gone from the ARP tables for a day: the alert closes.
        ArpEntry::where('mac', '00:11:22:00:00:99')->update(['last_seen_at' => now()->subDays(2)]);
        $this->assertSame(1, app(EndpointAlerts::class)->reconcile()['resolved']);
        $this->assertNotNull($alert->fresh()->resolved_at);
    }

    public function test_three_devices_in_one_sharing_range_mean_something_on_site_serves_it(): void
    {
        $this->lan();
        foreach ([2, 3, 4] as $h) {
            $this->arp("172.20.10.{$h}", "00:11:22:00:20:0{$h}");
        }

        $this->assertSame(['served', 'served', 'served'], array_column(array_values($this->found()), 'kind'));
        $this->assertSame(3, app(EndpointAlerts::class)->reconcile()['opened']);
    }

    public function test_a_site_whose_lan_is_configured_in_a_sharing_range_is_not_called_a_hotspot(): void
    {
        $lan = \App\Models\DeviceInterface::factory()->create(['device_id' => $this->gw->id, 'if_name' => 'lan0']);
        InterfaceAddress::create(['device_id' => $this->gw->id, 'device_interface_id' => $lan->id, 'ip' => '192.168.2.254', 'prefix_len' => 24, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        foreach (range(1, 30) as $h) {
            $this->arp("192.168.2.{$h}", sprintf('00:11:22:00:30:%02X', $h));
        }

        $this->assertSame([], app(ForeignAddresses::class)->find()['rows']);
    }

    public function test_crowding_a_sharing_range_with_addresses_does_not_clear_the_hotspot(): void
    {
        $this->lan();
        $this->arp('192.168.137.1', '00:11:22:00:00:99');
        foreach (range(10, 40) as $h) {
            $this->arp("192.168.137.{$h}", sprintf('06:00:00:00:50:%02X', $h));
        }

        $this->assertSame('hotspot', $this->found()['00:11:22:00:00:99']['kind']);
        app(EndpointAlerts::class)->reconcile();
        $this->assertTrue(EndpointAlert::where('mac', '00:11:22:00:00:99')->where('kind', 'hotspot')->whereNull('resolved_at')->exists());
    }

    public function test_a_wan_subnet_does_not_make_a_sharing_range_look_like_the_site_lan(): void
    {
        $this->lan();
        $wan = \App\Models\DeviceInterface::factory()->create(['device_id' => $this->gw->id, 'if_name' => 'wan0']);
        InterfaceAddress::create(['device_id' => $this->gw->id, 'device_interface_id' => $wan->id, 'ip' => '192.168.2.10', 'prefix_len' => 24, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->arp('192.168.2.1', '00:11:22:00:00:99');

        $this->assertSame('hotspot', $this->found()['00:11:22:00:00:99']['kind']);
    }

    public function test_an_old_worse_record_does_not_hide_a_current_alertable_one(): void
    {
        $this->lan();
        // Was the hotspot gateway five days ago; today it and two others hold served addresses.
        $this->arp('172.20.10.1', '00:11:22:00:00:99', now()->subDays(5));
        foreach ([2, 3, 4] as $h) {
            $this->arp("172.20.10.{$h}", $h === 2 ? '00:11:22:00:00:99' : "00:11:22:00:20:0{$h}");
        }

        $row = $this->found()['00:11:22:00:00:99'];
        $this->assertSame('hotspot', $row['kind'], 'the worst finding is what is shown');
        $this->assertTrue(\Illuminate\Support\Carbon::parse($row['alert_seen_at'])->gte(now()->subHour()), 'and it still counts as current');

        app(EndpointAlerts::class)->reconcile();
        $this->assertTrue(EndpointAlert::where('mac', '00:11:22:00:00:99')->whereNull('resolved_at')->exists());
    }

    public function test_a_known_verdict_does_not_quiet_a_device_sharing_a_connection(): void
    {
        $this->lan();
        $this->arp('192.168.137.1', '00:11:22:00:00:99');
        \App\Models\EndpointVerdict::create(['mac' => '00:11:22:00:00:99', 'scope_site_id' => 0, 'verdict' => 'known']);

        $this->assertSame(1, app(EndpointAlerts::class)->reconcile()['opened']);
    }

    public function test_a_subnet_on_a_management_port_or_an_unnamed_interface_does_not_clear_a_sharing_range(): void
    {
        $this->lan();
        $me = \App\Models\DeviceInterface::factory()->create(['device_id' => $this->gw->id, 'if_name' => 'me0']);
        InterfaceAddress::create(['device_id' => $this->gw->id, 'device_interface_id' => $me->id, 'ip' => '192.168.2.20', 'prefix_len' => 24, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        InterfaceAddress::create(['device_id' => $this->gw->id, 'ip' => '192.168.43.20', 'prefix_len' => 24, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->arp('192.168.2.1', '00:11:22:00:00:98');
        $this->arp('192.168.43.1', '00:11:22:00:00:99');
        $this->arp('192.168.43.77', '00:11:22:00:00:9A');

        $found = $this->found();
        $this->assertSame(['hotspot', 'hotspot'], [$found['00:11:22:00:00:98']['kind'], $found['00:11:22:00:00:99']['kind']]);
        $this->assertArrayNotHasKey('00:11:22:00:00:9A', $found, 'an ordinary address in such a subnet is still the site\'s');
    }

    public function test_the_carrier_side_public_addresses_and_stale_entries_are_ignored(): void
    {
        $this->lan();
        $this->arp('192.168.100.1', '00:11:22:00:40:01', null, 'wan0');
        $this->arp('8.8.8.8', '00:11:22:00:40:02');
        $this->arp('192.168.43.1', '00:11:22:00:40:03', now()->subDays(30));

        $this->assertSame([], $this->found());
    }

    public function test_a_device_from_another_of_our_sites_and_one_no_switch_has_learned_are_kept_as_quiet_kinds(): void
    {
        $this->lan();
        $other = Site::factory()->create(['name' => '#030 Tampa']);
        $otherGw = Device::factory()->create(['site_id' => $other->id, 'name' => 'OTHER-GW']);
        InterfaceAddress::create(['device_id' => $otherGw->id, 'ip' => '10.30.10.1', 'prefix_len' => 24, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->arp('10.24.10.90', '00:11:22:00:60:01');
        $this->arp('10.30.10.55', '00:11:22:00:60:01');          // a tablet that came from Tampa
        $this->arp('192.168.1.1', '00:11:22:00:60:02', null, null, false); // the carrier's modem

        $out = app(ForeignAddresses::class)->find();

        // Kept and marked, never dropped: the page folds them away, a person can open them.
        $this->assertSame(['00:11:22:00:60:02' => 'unlearned', '00:11:22:00:60:01' => 'other_site'], array_column($out['rows'], 'kind', 'mac'));
        $this->assertSame(['other_site' => 1, 'not_on_switch' => 1], $out['left_out']);
        $this->assertSame(0, app(EndpointAlerts::class)->reconcile()['opened']);

        // Sharing a connection is reported whatever range or port it shows on.
        $this->arp('172.20.10.1', '00:11:22:00:60:03', null, null, false);
        $this->assertSame('hotspot', app(ForeignAddresses::class)->find()['rows'][0]['kind']);
    }

    public function test_the_list_is_readable_by_any_signed_in_user_and_names_the_site(): void
    {
        $this->lan();
        $this->arp('172.20.10.1', '00:11:22:00:00:99');

        $this->getJson('/api/endpoint-watch/foreign')->assertUnauthorized();
        $data = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/endpoint-watch/foreign')->assertOk()->json('data');

        $this->assertSame(['hotspot', '#024 Orlando'], [$data[0]['kind'], $data[0]['site_name']]);
    }
}
