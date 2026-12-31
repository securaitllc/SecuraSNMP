<?php

namespace Tests\Feature;

use App\Models\ArpEntry;
use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\AuditLog;
use App\Models\EndpointVerdict;
use App\Models\LldpNeighbor;
use App\Models\MacAddress;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Nobody keeps a list of Massey's endpoints, so the list is built by baselining a
 * site and judging what arrives afterwards. These pin what is and is not judged.
 */
class EndpointWatchTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private Device $switch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = Site::factory()->create(['name' => '#024 Orlando']);
        $this->switch = Device::factory()->create(['site_id' => $this->site->id, 'name' => 'SC024SWA001']);
    }

    private function port(string $name, ?Device $on = null): DeviceInterface
    {
        return DeviceInterface::factory()->create(['device_id' => ($on ?? $this->switch)->id, 'if_name' => $name]);
    }

    private function seen(string $mac, DeviceInterface $port, string $vlan = 'ENDPOINTS', ?string $last = null, ?Device $on = null): void
    {
        MacAddress::create([
            'device_id' => ($on ?? $this->switch)->id, 'device_interface_id' => $port->id,
            'mac' => $mac, 'vlan' => $vlan, 'oui_vendor' => 'Dell Inc.',
            'first_seen_at' => now()->subDay(), 'last_seen_at' => $last ? now()->parse($last) : now(),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function baseline(array $extra = []): \Illuminate\Testing\TestResponse
    {
        // By default the operator has reviewed everything the page lists as open.
        $listed = $this->actingAs($this->admin())->getJson('/api/endpoint-watch?site_id='.$this->site->id)->json('data.*.mac');

        return $this->actingAs($this->admin())->postJson('/api/endpoint-watch/baseline', $extra + [
            'site_id' => $this->site->id, 'macs' => $listed,
        ]);
    }

    private function statuses(string $query = 'show=all'): array
    {
        return collect($this->actingAs($this->admin())->getJson("/api/endpoint-watch?{$query}")->json('data'))
            ->pluck('status', 'mac')->all();
    }

    public function test_before_a_baseline_an_endpoint_is_unreviewed_not_new_and_not_fine(): void
    {
        $this->seen('00:11:22:00:00:01', $this->port('ge-0/0/1'));

        $res = $this->actingAs($this->admin())->getJson('/api/endpoint-watch')->assertOk();

        $this->assertSame('unreviewed', $res->json('data.0.status'));
        $this->assertSame(0, $res->json('sites_baselined'));
        $this->assertNull($res->json('sites.0.baselined_at'));
    }

    public function test_baselining_accepts_what_is_there_and_flags_what_arrives_after(): void
    {
        $this->seen('00:11:22:00:00:01', $this->port('ge-0/0/1'));

        $this->baseline()->assertOk()->assertJson(['accepted' => 1]);

        $this->seen('00:11:22:00:00:02', $this->port('ge-0/0/2'));

        $this->assertSame(
            ['00:11:22:00:00:02' => 'new', '00:11:22:00:00:01' => 'known'],
            $this->statuses(),
        );
        // The default view is only what needs a person.
        $this->assertSame(['00:11:22:00:00:02' => 'new'], $this->statuses(''));
    }

    public function test_baselining_never_clears_an_unauthorized_verdict(): void
    {
        $this->seen('00:11:22:00:00:09', $this->port('ge-0/0/9'));
        EndpointVerdict::create(['mac' => '00:11:22:00:00:09', 'scope_site_id' => 0, 'verdict' => 'unauthorized']);

        $this->baseline()->assertJson(['accepted' => 0]);

        $this->assertSame(['00:11:22:00:00:09' => 'unauthorized'], $this->statuses());
    }

    public function test_guest_vlans_are_not_judged(): void
    {
        $this->seen('00:11:22:00:00:03', $this->port('ge-0/0/3'), '999');

        $this->assertSame(['00:11:22:00:00:03' => 'guest'], $this->statuses());
        $this->assertSame([], $this->statuses(''));
    }

    public function test_a_made_up_address_on_the_personal_wifi_is_set_aside_and_a_real_one_is_still_judged(): void
    {
        config(['endpoints.personal_vlans' => ['staff-personal']]);
        // Somebody's phone, behind an access point nobody has accepted yet.
        $ap = $this->port('ge-0/0/23');
        LldpNeighbor::create(['device_id' => $this->switch->id, 'local_port' => 'ge-0/0/23.0', 'remote_sysname' => 'AP-HALL', 'remote_mac' => '5C:5B:35:00:00:23', 'neighbor_type' => 'ap', 'last_seen_at' => now()]);
        $this->seen('5C:5B:35:00:00:23', $ap, 'MGMT');
        $this->seen('06:AA:BB:00:09:01', $ap, 'STAFF-PERSONAL');
        // A made-up address plugged straight into a port of its own: not a phone on Wi-Fi.
        $this->seen('06:AA:BB:00:09:04', $this->port('ge-0/0/3'), 'STAFF-PERSONAL');
        $this->seen('00:11:22:00:09:02', $this->port('ge-0/0/4'), 'STAFF-PERSONAL');   // a real address
        $this->seen('06:AA:BB:00:09:03', $this->port('ge-0/0/5'), 'ENDPOINTS');        // made up, on a company VLAN

        $s = $this->statuses();
        $this->assertSame('private', $s['06:AA:BB:00:09:01']);
        $this->assertSame('unreviewed', $s['06:AA:BB:00:09:04']);
        $this->assertSame('unreviewed', $s['00:11:22:00:09:02']);
        $this->assertSame('unreviewed', $s['06:AA:BB:00:09:03']);

        // Without the setting nothing is set aside.
        config(['endpoints.personal_vlans' => []]);
        $this->assertSame('unreviewed', $this->statuses()['06:AA:BB:00:09:01']);
    }

    public function test_an_address_heard_over_an_uplink_at_another_site_is_listed_once_where_it_is_plugged_in(): void
    {
        $other = Site::factory()->create(['name' => '#025 Annex']);
        $far = Device::factory()->create(['site_id' => $other->id, 'name' => 'SC025SWA001']);
        $uplink = $this->port('xe-0/1/0', $far);
        // Both ends name each other: a real switch-to-switch link.
        LldpNeighbor::create(['device_id' => $far->id, 'local_port' => 'xe-0/1/0', 'remote_sysname' => 'SC024SWA001', 'remote_mac' => '00:AA:00:00:00:01', 'neighbor_type' => 'switch', 'remote_device_id' => $this->switch->id, 'last_seen_at' => now()]);
        LldpNeighbor::create(['device_id' => $this->switch->id, 'local_port' => 'xe-0/1/0', 'remote_sysname' => 'SC025SWA001', 'remote_port' => 'xe-0/1/0', 'remote_mac' => '00:AA:00:00:00:02', 'neighbor_type' => 'switch', 'remote_device_id' => $far->id, 'last_seen_at' => now()]);
        // A box on a desk port that only claims to be a switch: not an uplink.
        $fake = $this->port('ge-0/0/30', $far);
        LldpNeighbor::create(['device_id' => $far->id, 'local_port' => 'ge-0/0/30', 'remote_sysname' => 'SC024SWA001', 'remote_mac' => '00:AA:00:00:00:09', 'neighbor_type' => 'switch', 'last_seen_at' => now()]);
        // And one that announces the name of the switch that really is linked on xe-0/1/0.
        $liar = $this->port('ge-0/0/32', $far);
        LldpNeighbor::create(['device_id' => $far->id, 'local_port' => 'ge-0/0/32', 'remote_sysname' => 'SC024SWA001', 'remote_mac' => '00:AA:00:00:00:0A', 'neighbor_type' => 'switch', 'remote_device_id' => $this->switch->id, 'last_seen_at' => now()]);
        $this->seen('00:11:22:00:07:06', $this->port('ge-0/0/11'));
        $this->seen('00:11:22:00:07:06', $liar, 'ENDPOINTS', null, $far);
        // A desk port announcing its own switch's name, on a third switch that names nobody else.
        $third = Device::factory()->create(['site_id' => $other->id, 'name' => 'SC025SWA002']);
        $self = $this->port('ge-0/0/33', $third);
        LldpNeighbor::create(['device_id' => $third->id, 'local_port' => 'ge-0/0/33', 'remote_sysname' => 'SC025SWA002', 'neighbor_type' => 'switch', 'remote_device_id' => $third->id, 'last_seen_at' => now()]);
        $this->seen('00:11:22:00:07:07', $this->port('ge-0/0/12'));
        $this->seen('00:11:22:00:07:07', $self, 'ENDPOINTS', null, $third);
        // The only port naming a switch that names this one back, but on another port.
        $lone = $this->port('ge-0/0/34', $third);
        LldpNeighbor::create(['device_id' => $third->id, 'local_port' => 'ge-0/0/34', 'remote_sysname' => 'SC024SWA001', 'neighbor_type' => 'switch', 'remote_device_id' => $this->switch->id, 'last_seen_at' => now()]);
        LldpNeighbor::create(['device_id' => $this->switch->id, 'local_port' => 'xe-0/1/1', 'remote_sysname' => 'SC025SWA002', 'remote_port' => 'xe-0/1/3', 'neighbor_type' => 'switch', 'remote_device_id' => $third->id, 'last_seen_at' => now()]);
        $this->seen('00:11:22:00:07:08', $this->port('ge-0/0/13'));
        $this->seen('00:11:22:00:07:08', $lone, 'ENDPOINTS', null, $third);
        $this->seen('00:11:22:00:07:04', $this->port('ge-0/0/9'));
        $this->seen('00:11:22:00:07:04', $fake, 'ENDPOINTS', null, $far);
        // A guest-only device here that the far site hears on a company VLAN.
        $this->seen('00:11:22:00:07:05', $this->port('ge-0/0/10'), '999');
        $this->seen('00:11:22:00:07:05', $uplink, 'ENDPOINTS', null, $far);
        // A crowded desk port there, plus a quieter uplink sighting at the same site: still plugged in there.
        $busy = $this->port('ge-0/0/31', $far);
        foreach (range(1, 3) as $i) {
            $this->seen("00:11:22:00:08:0{$i}", $busy, 'ENDPOINTS', null, $far);
        }
        $this->seen('00:11:22:00:08:01', $this->port('xe-0/1/0'));   // heard back at the first site over its uplink

        $this->seen('00:11:22:00:07:01', $this->port('ge-0/0/7'));          // plugged in here
        $this->seen('00:11:22:00:07:01', $uplink, 'ENDPOINTS', null, $far);  // heard there over the uplink
        // Plugged into a port of its own at both sites: a moved or copied address, both shown.
        $this->seen('00:11:22:00:07:02', $this->port('ge-0/0/8'));
        $this->seen('00:11:22:00:07:02', $this->port('ge-0/0/8', $far), 'ENDPOINTS', null, $far);
        // Only ever heard over the uplink: still listed, once.
        $this->seen('00:11:22:00:07:03', $uplink, 'ENDPOINTS', null, $far);

        $rows = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all')->json('data'));
        $this->assertSame([$this->site->id], $rows->where('mac', '00:11:22:00:07:01')->pluck('site_id')->all());
        $this->assertCount(2, $rows->where('mac', '00:11:22:00:07:02'));
        $this->assertCount(1, $rows->where('mac', '00:11:22:00:07:03'));
        $this->assertCount(2, $rows->where('mac', '00:11:22:00:07:04'), 'a claimed switch on a desk port hides nothing');
        $this->assertCount(2, $rows->where('mac', '00:11:22:00:07:06'), 'nor does one that borrows the name of a real neighbour');
        $this->assertCount(2, $rows->where('mac', '00:11:22:00:07:07'), 'nor one that announces its own switch');
        $this->assertCount(2, $rows->where('mac', '00:11:22:00:07:08'), 'nor a lone claim the far switch places on another port');
        $this->assertSame(['unreviewed'], $rows->where('mac', '00:11:22:00:07:05')->pluck('status')->all(), 'seen on a company VLAN elsewhere, so not guest');
        $this->assertSame([$other->id], $rows->where('mac', '00:11:22:00:08:01')->pluck('site_id')->all());

        // Asking for the far site alone must not bring the heard address back.
        $far = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all&site_id='.$other->id)->json('data'));
        $this->assertSame(['00:11:22:00:07:02', '00:11:22:00:07:03', '00:11:22:00:07:04', '00:11:22:00:07:06', '00:11:22:00:07:07', '00:11:22:00:07:08', '00:11:22:00:08:01', '00:11:22:00:08:02', '00:11:22:00:08:03'], $far->pluck('mac')->sort()->values()->all());
    }

    /** An access point on ge-0/0/24 with six phones behind it. */
    private function accessPointWithPhones(string $apMac = '5C:5B:35:00:00:24'): void
    {
        $port = $this->port('ge-0/0/24');
        LldpNeighbor::create(['device_id' => $this->switch->id, 'local_port' => 'ge-0/0/24.0', 'remote_sysname' => 'AP-LOBBY', 'remote_mac' => $apMac, 'neighbor_type' => 'ap', 'last_seen_at' => now()]);
        $this->seen($apMac, $port, 'MGMT');
        foreach (range(1, 6) as $i) {
            // 06:… has the locally-administered bit set: a made-up address.
            $this->seen(sprintf('06:AA:BB:00:01:%02X', $i), $port, 'MASSEY-WIFI');
        }
    }

    public function test_a_private_address_is_set_aside_only_behind_an_access_point_that_was_accepted(): void
    {
        $this->seen('02:AA:BB:00:00:01', $this->port('ge-0/0/4'));
        $this->accessPointWithPhones();

        // LLDP says "access point", but nobody has accepted it: its word earns nothing.
        $before = $this->statuses();
        $this->assertSame('unreviewed', $before['06:AA:BB:00:01:01']);
        $this->assertSame('unreviewed', $before['5C:5B:35:00:00:24']);

        $this->baseline();
        $after = $this->statuses();

        $this->assertSame('known', $after['5C:5B:35:00:00:24'], 'the access point itself is accepted');
        $this->assertSame('private', $after['06:AA:BB:00:01:01'], 'a phone behind an accepted access point cannot be recognised again');
        $this->assertSame('new', $after['02:AA:BB:00:00:01'], 'plugged into the building, so it is still judged');
    }

    public function test_a_device_announcing_itself_as_an_access_point_cannot_hide_itself(): void
    {
        // The rogue's own address is made up too, and it is the LLDP neighbour.
        $this->accessPointWithPhones('06:99:99:00:00:01');
        $this->baseline();

        $rows = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch')->json('data'))->keyBy('mac');

        $this->assertSame('new', $rows['06:99:99:00:00:01']['status']);
        $this->assertSame('unconfirmed', $rows['06:99:99:00:00:01']['attachment']);
        $this->assertSame('AP-LOBBY', $rows['06:AA:BB:00:01:01']['neighbour_name'], 'the name it announces is shown, not trusted');
        $this->assertSame('new', $rows['06:AA:BB:00:01:01']['status'], 'and neither can what is behind it');
    }

    public function test_announcing_the_address_of_an_access_point_on_another_port_earns_nothing(): void
    {
        $this->accessPointWithPhones();
        $this->baseline();

        // A rogue on ge-0/0/30 says over LLDP that it is the accepted access point.
        $rogue = $this->port('ge-0/0/30');
        LldpNeighbor::create(['device_id' => $this->switch->id, 'local_port' => 'ge-0/0/30', 'remote_sysname' => 'AP-LOBBY', 'remote_mac' => '5C:5B:35:00:00:24', 'neighbor_type' => 'ap', 'last_seen_at' => now()]);
        $this->seen('06:EE:EE:00:00:01', $rogue, 'MASSEY-WIFI');

        $rows = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch')->json('data'))->keyBy('mac');

        $this->assertSame('new', $rows['06:EE:EE:00:00:01']['status']);
        $this->assertSame('unconfirmed', $rows['06:EE:EE:00:00:01']['attachment']);
    }

    public function test_a_baseline_never_accepts_a_made_up_address(): void
    {
        $this->seen('02:AA:BB:00:00:01', $this->port('ge-0/0/4'));
        $this->seen('00:11:22:00:00:01', $this->port('ge-0/0/1'));

        $this->baseline()->assertJson(['accepted' => 1]);

        $this->assertSame('new', $this->statuses()['02:AA:BB:00:00:01']);
    }

    public function test_a_hub_full_of_made_up_addresses_cannot_hide_itself(): void
    {
        // Many addresses on a port with no access point or switch behind it: the count
        // is something the person who plugged it in controls, so it earns no exemption.
        $port = $this->port('ge-0/0/11');
        foreach (range(1, 6) as $i) {
            $this->seen(sprintf('06:CC:DD:00:01:%02X', $i), $port);
        }

        $rows = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch')->json('data'));

        $this->assertCount(6, $rows);
        $this->assertSame(['unreviewed'], $rows->pluck('status')->unique()->values()->all());
        $this->assertSame(['crowded'], $rows->pluck('attachment')->unique()->values()->all());
    }

    public function test_one_sighting_on_a_corporate_vlan_ends_the_guest_exemption(): void
    {
        $this->seen('00:11:22:00:00:0A', $this->port('ge-0/0/12'), '999');
        $core = Device::factory()->create(['site_id' => $this->site->id, 'name' => 'SC024-CORE']);
        $this->seen('00:11:22:00:00:0A', $this->port('xe-0/1/0', $core), 'ENDPOINTS', null, $core);

        $this->assertSame(['00:11:22:00:00:0A' => 'unreviewed'], $this->statuses());
    }

    public function test_an_address_the_switch_no_longer_holds_is_not_listed_and_does_not_crowd_a_port(): void
    {
        $port = $this->port('ge-0/0/13');
        $this->seen('00:11:22:00:00:0B', $port);
        foreach (range(1, 6) as $i) {
            $this->seen(sprintf('00:11:22:00:03:%02X', $i), $port);
        }
        MacAddress::where('mac', 'like', '00:11:22:00:03:%')->update(['absent_since' => now()->subHour()]);

        $rows = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all')->json('data'));

        $this->assertSame(['00:11:22:00:00:0B'], $rows->pluck('mac')->all());
        $this->assertSame('wired', $rows[0]['attachment']);
    }

    public function test_a_baseline_accepts_only_what_was_on_the_reviewed_list(): void
    {
        $this->seen('00:11:22:00:00:01', $this->port('ge-0/0/1'));
        // On the network, but not on the list the operator reviewed: plugged in after
        // it loaded, or an old address that came back.
        $this->seen('00:11:22:00:00:02', $this->port('ge-0/0/2'));

        $this->baseline(['macs' => ['00:11:22:00:00:01', '00:11:22:00:00:77']])->assertJson(['accepted' => 1]);

        $statuses = $this->statuses();
        $this->assertSame('known', $statuses['00:11:22:00:00:01']);
        $this->assertSame('new', $statuses['00:11:22:00:00:02']);
        $this->assertArrayNotHasKey('00:11:22:00:00:77', $statuses, 'naming an address that is not there accepts nothing');
    }

    public function test_a_second_baseline_does_not_accept_new_arrivals_unless_told_to(): void
    {
        $this->seen('00:11:22:00:00:01', $this->port('ge-0/0/1'));
        $this->baseline();
        $this->seen('00:11:22:00:00:02', $this->port('ge-0/0/2'));

        $this->baseline()->assertJson(['accepted' => 0]);
        $this->assertSame('new', $this->statuses()['00:11:22:00:00:02']);

        $this->baseline(['accept_new' => true])->assertJson(['accepted' => 1]);
        $this->assertSame('known', $this->statuses()['00:11:22:00:00:02']);
    }

    public function test_a_baseline_acceptance_holds_only_at_its_own_site(): void
    {
        $this->seen('00:11:22:00:00:01', $this->port('ge-0/0/1'));
        $this->baseline();

        $other = Site::factory()->create(['name' => '#105 Plano']);
        $switch = Device::factory()->create(['site_id' => $other->id, 'name' => 'SC105SWA001']);
        $this->seen('00:11:22:00:00:01', $this->port('ge-0/0/1', $switch), 'ENDPOINTS', null, $switch);

        $bySite = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all')->json('data'))
            ->pluck('status', 'site_id')->all();

        $this->assertSame('known', $bySite[$this->site->id]);
        $this->assertSame('unreviewed', $bySite[$other->id], 'accepted in Orlando says nothing about Plano');
    }

    public function test_reading_the_list_is_audited(): void
    {
        $this->actingAs($this->admin())->getJson('/api/endpoint-watch')->assertOk();

        $this->assertTrue(AuditLog::where('action', 'api.read')->where('path', 'api/endpoint-watch')->exists());
    }

    public function test_an_endpoint_is_placed_on_its_access_port_not_the_uplink_it_was_seen_through(): void
    {
        $core = Device::factory()->create(['site_id' => $this->site->id, 'name' => 'SC024-CORE']);
        $uplink = $this->port('xe-0/1/0', $core);
        foreach (range(1, 8) as $i) {
            $this->seen(sprintf('00:11:22:00:02:%02X', $i), $uplink, 'ENDPOINTS', null, $core);
        }
        $this->seen('00:11:22:00:02:01', $this->port('ge-0/0/7'));

        $row = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all')->json('data'))
            ->firstWhere('mac', '00:11:22:00:02:01');

        $this->assertSame('SC024SWA001', $row['device_name']);
        $this->assertSame('ge-0/0/7', $row['interface_name']);
        $this->assertSame('wired', $row['attachment']);
    }

    public function test_an_address_unseen_for_a_week_is_gone(): void
    {
        $this->seen('00:11:22:00:00:05', $this->port('ge-0/0/5'), 'ENDPOINTS', '-8 days');

        $this->assertSame([], $this->statuses());
    }

    public function test_a_verdict_can_be_given_and_taken_back(): void
    {
        $this->seen('00:11:22:00:00:06', $this->port('ge-0/0/6'));
        ArpEntry::create(['device_id' => $this->switch->id, 'site_id' => $this->site->id, 'ip' => '10.200.24.50', 'mac' => '00:11:22:00:00:06', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/api/endpoint-watch/verdict', [
            'macs' => ['00:11:22:00:00:06'], 'verdict' => 'unauthorized', 'note' => 'Personal router under a desk',
        ])->assertOk();

        $row = $this->actingAs($admin)->getJson('/api/endpoint-watch')->json('data.0');
        $this->assertSame('unauthorized', $row['status']);
        $this->assertSame('10.200.24.50', $row['ip']);
        $this->assertSame('Personal router under a desk', $row['note']);

        $this->actingAs($admin)->postJson('/api/endpoint-watch/verdict', ['macs' => ['00:11:22:00:00:06'], 'verdict' => 'clear'])->assertOk();
        $this->assertSame(['00:11:22:00:00:06' => 'unreviewed'], $this->statuses());
    }

    public function test_an_inventory_import_makes_access_points_known_and_never_clears_an_unauthorized_one(): void
    {
        $this->accessPointWithPhones();
        EndpointVerdict::create(['mac' => '00:11:22:00:00:09', 'scope_site_id' => 0, 'verdict' => 'unauthorized']);

        $this->actingAs($this->admin())->postJson('/api/endpoint-watch/import', [
            'note' => 'Juniper Mist inventory',
            'entries' => [
                ['mac' => '5c:5b:35:00:00:24', 'label' => 'BRANCH-AP1'],
                ['mac' => '00:11:22:00:00:09', 'label' => 'not really ours'],
                ['mac' => '06:aa:bb:00:01:01', 'label' => 'a made-up address'],
            ],
        ])->assertOk()->assertJson(['imported' => 1, 'skipped_unauthorized' => ['00:11:22:00:00:09'], 'skipped_private' => ['06:AA:BB:00:01:01']]);
        $this->assertFalse(EndpointVerdict::where('mac', '06:AA:BB:00:01:01')->exists());

        $rows = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all')->json('data'))->keyBy('mac');
        $this->assertSame('known', $rows['5C:5B:35:00:00:24']['status']);
        $this->assertSame('BRANCH-AP1', $rows['5C:5B:35:00:00:24']['label']);
        $this->assertSame('private', $rows['06:AA:BB:00:01:01']['status'], 'phones behind a listed access point are set aside');
        $this->assertSame('unauthorized', EndpointVerdict::where('mac', '00:11:22:00:00:09')->value('verdict'));

        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson('/api/endpoint-watch/import', ['entries' => [['mac' => '5c:5b:35:00:00:24']]])->assertForbidden();
    }

    public function test_a_stray_hotspot_address_in_the_gateway_arp_table_does_not_replace_the_leased_one(): void
    {
        // A phone that was tethered announces 172.20.10.3 on the way in; the gateway
        // caches it beside the address DHCP leased, and happens to have seen it last.
        $this->seen('06:AA:BB:00:00:44', $this->port('ge-0/0/44'), 'MASSEY-WIFI');
        $gw = Device::factory()->create(['site_id' => $this->site->id, 'name' => 'SC024-ECB01']);
        $arp = fn (string $ip, string $mac, $at) => \App\Models\ArpEntry::create(['device_id' => $gw->id, 'site_id' => $this->site->id, 'ip' => $ip, 'mac' => $mac, 'first_seen_at' => $at, 'last_seen_at' => $at]);
        $arp('192.168.50.245', '06:AA:BB:00:00:44', now()->subMinutes(20));
        $arp('172.20.10.3', '06:AA:BB:00:00:44', now());
        $arp('192.168.50.10', '00:11:22:00:00:AA', now());
        $arp('192.168.50.11', '00:11:22:00:00:AB', now());

        $row = fn () => collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all')->json('data'))->firstWhere('mac', '06:AA:BB:00:00:44');
        $this->assertSame('192.168.50.245', $row()['ip'], 'the populated LAN range wins over a lone stray');

        // And when the site's own gateway is configured on that subnet, that settles it
        // even against a busier stray range.
        foreach (range(4, 9) as $h) {
            $arp("172.20.10.{$h}", sprintf('00:11:22:00:01:%02X', $h), now());
        }
        \App\Models\InterfaceAddress::create(['device_id' => $gw->id, 'ip' => '192.168.50.1', 'prefix_len' => 24, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->assertSame('192.168.50.245', $row()['ip']);

        $this->assertSame('192.168.50.245', $this->actingAs($this->admin())->getJson('/api/mac-addresses?q=06:AA:BB:00:00:44')->json('data.0.ip'));
    }

    public function test_an_old_address_in_a_busy_range_loses_to_the_current_one_in_a_quiet_range(): void
    {
        $this->seen('00:11:22:00:00:01', $this->port('ge-0/0/1'));
        $gw = Device::factory()->create(['site_id' => $this->site->id, 'name' => 'SC024-ECB01']);
        $arp = fn (string $ip, string $mac, $at) => \App\Models\ArpEntry::create(['device_id' => $gw->id, 'site_id' => $this->site->id, 'ip' => $ip, 'mac' => $mac, 'first_seen_at' => $at, 'last_seen_at' => $at]);
        // Where it lived last week, in a range full of other devices.
        $arp('10.24.10.50', '00:11:22:00:00:01', now()->subDays(6));
        foreach (range(60, 70) as $h) {
            $arp("10.24.10.{$h}", sprintf('00:11:22:00:02:%02X', $h), now());
        }
        // Where it is now, alone in its range.
        $arp('10.24.99.7', '00:11:22:00:00:01', now());

        $row = collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all')->json('data'))->firstWhere('mac', '00:11:22:00:00:01');

        $this->assertSame('10.24.99.7', $row['ip']);
    }

    public function test_a_device_nodus_manages_is_known_by_the_addresses_it_reported_itself(): void
    {
        $fw = Device::factory()->create(['site_id' => $this->site->id, 'name' => 'BRANCH-FW01', 'ip_address' => '10.24.0.1', 'snmp_version' => 'v2c']);
        // What the firewall answers when asked for its own interface addresses.
        $walk = ".1.3.6.1.2.1.2.2.1.6.1 = Hex-STRING: 00 09 0F 00 00 01\n.1.3.6.1.2.1.2.2.1.6.2 = STRING: 0:9:f:0:0:2\n.1.3.6.1.2.1.2.2.1.6.3 = STRING: \n.1.3.6.1.2.1.2.2.1.6.4 = Hex-STRING: 00 00 00 00 00 00";
        $walk .= "\n.1.3.6.1.2.1.2.2.1.6.5 = Hex-STRING: 02 09 0F 00 00 05\n.1.3.6.1.2.1.2.2.1.6.6 = Hex-STRING: 00 00 5E 00 01 0A";
        $collector = new \App\Services\DeviceAddressCollector(fn () => $walk);
        $this->assertSame(2, $collector->collect($fw), 'made-up and virtual-router addresses are not taken');

        $this->seen('00:09:0F:00:00:01', $this->port('ge-0/0/46'));
        // Something else claims the firewall's IP on the wire. A claim earns nothing.
        $this->seen('00:11:22:00:00:66', $this->port('ge-0/0/9'));
        \App\Models\ArpEntry::create(['device_id' => $this->switch->id, 'site_id' => $this->site->id, 'ip' => '10.24.0.1', 'mac' => '00:11:22:00:00:66', 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $rows = fn () => collect($this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=all')->json('data'))->keyBy('mac');
        $row = $rows()['00:09:0F:00:00:01'];
        $this->assertSame(['known', 'BRANCH-FW01', true], [$row['status'], $row['label'], $row['managed']]);
        $this->assertSame(['unreviewed', false], [$rows()['00:11:22:00:00:66']['status'], $rows()['00:11:22:00:00:66']['managed']]);

        // An address the firewall stops reporting stops being the firewall's, and one
        // it has not confirmed for over a week no longer counts.
        (new \App\Services\DeviceAddressCollector(fn () => '.1.3.6.1.2.1.2.2.1.6.2 = STRING: 0:9:f:0:0:2'))->collect($fw);
        $this->assertSame('unreviewed', $rows()['00:09:0F:00:00:01']['status']);
        \App\Models\DeviceHardwareAddress::create(['device_id' => $fw->id, 'mac' => '00:09:0F:00:00:01', 'first_seen_at' => now()->subDays(20), 'last_seen_at' => now()->subDays(8)]);
        $this->assertSame('unreviewed', $rows()['00:09:0F:00:00:01']['status']);
        \App\Models\DeviceHardwareAddress::where('mac', '00:09:0F:00:00:01')->update(['last_seen_at' => now()]);

        // A person's verdict always wins over the automatic one.
        EndpointVerdict::create(['mac' => '00:09:0F:00:00:01', 'scope_site_id' => 0, 'verdict' => 'unauthorized']);
        $this->assertSame('unauthorized', $rows()['00:09:0F:00:00:01']['status']);
    }

    public function test_only_an_admin_can_baseline_or_judge(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->postJson('/api/endpoint-watch/baseline', ['site_id' => $this->site->id, 'macs' => []])->assertForbidden();
        $this->actingAs($viewer)->postJson('/api/endpoint-watch/verdict', ['macs' => ['00:11:22:00:00:06'], 'verdict' => 'known'])->assertForbidden();
        $this->actingAs($viewer)->getJson('/api/endpoint-watch')->assertOk();
    }

    /** A flagged device that talks in bursts must not vanish between bursts. */
    public function test_an_unauthorized_device_stays_listed_while_no_switch_holds_it(): void
    {
        $port = $this->port('ge-0/0/18');
        $this->seen('00:11:22:00:00:50', $port, 'ENDPOINTS', '-20 minutes');
        MacAddress::where('mac', '00:11:22:00:00:50')->update(['absent_since' => now()->subMinutes(5)]);
        // Silent too, but nobody flagged it: it is not listed.
        $this->seen('00:11:22:00:00:51', $port, 'ENDPOINTS', '-20 minutes');
        MacAddress::where('mac', '00:11:22:00:00:51')->update(['absent_since' => now()->subMinutes(5)]);
        // Flagged and connected: listed once, as connected.
        $this->seen('00:11:22:00:00:52', $this->port('ge-0/0/19'));
        foreach (['50', '52'] as $n) {
            EndpointVerdict::create(['mac' => "00:11:22:00:00:{$n}", 'scope_site_id' => 0, 'verdict' => 'unauthorized']);
        }

        $r = $this->actingAs($this->admin())->getJson('/api/endpoint-watch?show=unauthorized')->assertOk();
        $rows = collect($r->json('data'))->keyBy('mac');

        $this->assertEqualsCanonicalizing(['00:11:22:00:00:50', '00:11:22:00:00:52'], $rows->keys()->all());
        $this->assertFalse($rows['00:11:22:00:00:50']['connected']);
        $this->assertSame('ge-0/0/18', $rows['00:11:22:00:00:50']['interface_name']);
        $this->assertTrue($rows['00:11:22:00:00:52']['connected']);
        $this->assertSame(2, $r->json('totals.unauthorized'));
    }
}
