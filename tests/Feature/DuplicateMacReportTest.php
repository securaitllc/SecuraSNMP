<?php

namespace Tests\Feature;

use App\Models\ArpEntry;
use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\MacAddress;
use App\Models\Site;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A MAC is globally unique by design. The same one at two sites means something
 * is cloning it — Massey's Dell fleet does, and it both poisons MAC search and
 * inflates a subnet's occupancy. The report names the sites and the ports.
 */
class DuplicateMacReportTest extends TestCase
{
    use RefreshDatabase;

    private function seen(Site $site, string $switchName, string $port, string $mac, string $vendor = 'Dell Inc.', array $ips = [], $at = null, bool $gone = false): void
    {
        $device = Device::firstOrCreate(
            ['site_id' => $site->id, 'name' => $switchName],
            Device::factory()->raw(['site_id' => $site->id, 'name' => $switchName, 'role' => 'switch']),
        );
        $iface = DeviceInterface::firstOrCreate(
            ['device_id' => $device->id, 'if_name' => $port],
            ['if_index' => crc32($port) % 1000, 'status' => 'up', 'admin_status' => 'up'],
        );
        MacAddress::create([
            'device_id' => $device->id, 'device_interface_id' => $iface->id,
            'mac' => $mac, 'oui_vendor' => $vendor, 'vlan' => 'WORKSTATIONS_PRINTERS',
            'first_seen_at' => now()->subDays(30), 'last_seen_at' => $at ?? now(), 'absent_since' => $gone ? ($at ?? now()) : null,
        ]);
        foreach ($ips as $ip) {
            ArpEntry::create([
                'device_id' => $device->id, 'site_id' => $site->id, 'ip' => $ip, 'mac' => $mac,
                'first_seen_at' => now()->subDay(), 'last_seen_at' => now(),
            ]);
        }
    }

    private function report(array $filters = []): array
    {
        return (new ReportService)->generate('duplicate-macs', now()->subDay(), now(), $filters);
    }

    public function test_it_names_every_site_and_port_a_cloned_mac_answers_on(): void
    {
        $a = Site::factory()->create(['name' => '#198 Fort Lauderdale']);
        $b = Site::factory()->create(['name' => '#013 Ocala']);
        $clone = 'D4:A2:CD:4E:99:F4';

        $this->seen($a, 'FL0082-SC198SWA001', 'ge-0/0/22', $clone, ips: ['10.200.77.52', '10.200.77.59']);
        $this->seen($b, 'FL0079-SC013SWA001', 'ge-0/0/8', $clone, ips: ['10.200.54.88']);
        // A normal endpoint at one site only.
        $this->seen($a, 'FL0082-SC198SWA001', 'ge-0/0/40', '74:BF:C0:47:C6:20', 'CANON INC.');

        $r = $this->report();
        $macs = array_column($r['rows'], 'mac');

        $this->assertSame([$clone, $clone], $macs, 'only the MAC that spans sites is a finding');
        $this->assertSame(2, $r['rows'][0]['sites']);
        $this->assertEqualsCanonicalizing(
            ['FL0082-SC198SWA001|ge-0/0/22', 'FL0079-SC013SWA001|ge-0/0/8'],
            array_map(fn ($row) => $row['switch'].'|'.$row['port'], $r['rows']),
            'the report has to say which port to unplug'
        );
        $this->assertSame('1', collect($r['summary'])->firstWhere('label', 'Duplicate MACs now')['value']);
    }

    public function test_the_addresses_a_clone_answers_for_are_counted_per_site(): void
    {
        $a = Site::factory()->create(['name' => '#198']);
        $b = Site::factory()->create(['name' => '#013']);
        $clone = 'D4:A2:CD:4E:99:F4';
        $this->seen($a, 'SW-A', 'ge-0/0/22', $clone, ips: ['10.200.77.52', '10.200.77.59', '10.200.77.61']);
        $this->seen($b, 'SW-B', 'ge-0/0/8', $clone, ips: ['10.200.54.88']);

        $rows = collect($this->report()['rows'])->keyBy('site_name');

        // Per site, because a private range repeats fleet-wide — this is the number
        // that explains an IPAM range reading full.
        $this->assertSame(3, $rows['#198']['addresses']);
        $this->assertSame(1, $rows['#013']['addresses']);
    }

    public function test_virtual_and_multicast_macs_are_not_findings(): void
    {
        $a = Site::factory()->create();
        $b = Site::factory()->create();
        // Every gateway pair at every site carries a VRRP MAC. That is the design.
        foreach ([$a, $b] as $i => $site) {
            $this->seen($site, "SW-{$i}", 'ge-0/0/1', '00:00:5E:00:01:01', 'ICANN, IANA Department');
            $this->seen($site, "SW-{$i}", 'ge-0/0/2', '01:00:5E:7F:FF:FA', 'Multicast');
        }

        $this->assertSame([], $this->report()['rows']);
    }

    public function test_one_site_learning_a_mac_on_two_ports_is_not_a_clone(): void
    {
        $site = Site::factory()->create();
        // A roaming laptop, or a stack: same site, two ports. Normal.
        $this->seen($site, 'SW-1', 'ge-0/0/1', 'AA:BB:CC:DD:EE:FF');
        $this->seen($site, 'SW-2', 'ge-0/0/1', 'AA:BB:CC:DD:EE:FF');

        $this->assertSame([], $this->report()['rows']);
    }

    public function test_the_report_is_in_the_catalog_and_reachable(): void
    {
        $catalog = $this->actingAs(User::factory()->create())
            ->getJson('/api/reports/catalog')->assertOk()->json();
        $entry = collect($catalog['reports'])->firstWhere('type', 'duplicate-macs');

        $this->assertNotNull($entry, 'it has to be pickable from the reports page');
        $this->assertFalse($entry['time_scoped'], 'a clone is a state, not a window');
    }

    public function test_a_device_that_moved_between_sites_is_not_a_duplicate(): void
    {
        $a = Site::factory()->create(['name' => '#041 Clermont']);
        $b = Site::factory()->create(['name' => '#056 Winter Haven']);
        // A dock carried from one branch to the next: gone from the first, live at the second.
        $this->seen($a, 'SW-A', 'ge-0/0/11', 'D4:A2:CD:4E:9B:78', at: now()->subDays(12), gone: true);
        $this->seen($b, 'SW-B', 'ge-0/0/32', 'D4:A2:CD:4E:9B:78');

        $r = $this->report();
        $this->assertSame([], $r['rows']);
        $this->assertSame('1', collect($r['summary'])->firstWhere('label', 'Moved between sites (not duplicates)')['value']);
    }

    public function test_sites_on_one_switched_network_are_one_place(): void
    {
        $hq = Site::factory()->create(['name' => '#893 HQ']);
        $lc = Site::factory()->create(['name' => '#886 Learning Center']);
        // A campus: every endpoint is learned by both sites' switches.
        for ($i = 0; $i < 12; $i++) {
            $mac = sprintf('F0:20:FF:BC:26:%02X', $i);
            $this->seen($hq, 'HQSWA-FL2', 'ge-0/0/'.$i, $mac);
            $this->seen($lc, 'SC891SWA001', 'xe-0/1/0', $mac);
        }

        $r = $this->report();
        $this->assertSame([], $r['rows'], 'twelve shared endpoints are a shared network, not twelve clones');
        $this->assertSame('1', collect($r['summary'])->firstWhere('label', 'Site groups sharing one network')['value']);
    }

    public function test_a_duplicate_is_listed_once_per_site_on_its_edge_port(): void
    {
        $a = Site::factory()->create(['name' => 'A']);
        $b = Site::factory()->create(['name' => 'B']);
        $clone = 'D4:A2:CD:4E:99:F4';
        $this->seen($a, 'A-SW1', 'ge-0/0/22', $clone);
        $this->seen($a, 'A-SW2', 'xe-0/1/0', $clone);      // the trunk it is also learned on
        foreach (['AA:00:00:00:00:01', 'AA:00:00:00:00:02', 'AA:00:00:00:00:03'] as $other) {
            $this->seen($a, 'A-SW2', 'xe-0/1/0', $other);
        }
        $this->seen($b, 'B-SW1', 'ge-0/0/8', $clone);

        $ports = array_map(fn ($row) => $row['switch'].'|'.$row['port'], $this->report()['rows']);
        $this->assertEqualsCanonicalizing(['A-SW1|ge-0/0/22', 'B-SW1|ge-0/0/8'], $ports);
    }

    public function test_the_site_filter_still_finds_a_duplicate_whose_other_half_is_elsewhere(): void
    {
        $a = Site::factory()->create(['name' => 'A']);
        $b = Site::factory()->create(['name' => 'B']);
        $this->seen($a, 'A-SW1', 'ge-0/0/22', 'D4:A2:CD:4E:99:F4');
        $this->seen($b, 'B-SW1', 'ge-0/0/8', 'D4:A2:CD:4E:99:F4');

        $this->assertCount(2, $this->report(['site_id' => $a->id])['rows']);
    }

    public function test_moved_devices_are_listed_on_request_in_the_order_they_travelled(): void
    {
        $a = Site::factory()->create(['name' => '#041 Clermont']);
        $b = Site::factory()->create(['name' => '#056 Winter Haven']);
        $dock = 'D4:A2:CD:4E:9B:78';
        $this->seen($a, 'SW-A', 'ge-0/0/11', $dock, at: now()->subDays(12), gone: true);
        $this->seen($b, 'SW-B', 'ge-0/0/32', $dock);
        // A real duplicate, to show both kinds come back together.
        $c = Site::factory()->create(['name' => 'C']);
        $d = Site::factory()->create(['name' => 'D']);
        $this->seen($c, 'SW-C', 'ge-0/0/1', 'D4:A2:CD:4E:99:F4');
        $this->seen($d, 'SW-D', 'ge-0/0/1', 'D4:A2:CD:4E:99:F4');

        $this->assertCount(2, $this->report()['rows'], 'off by default');

        $rows = collect($this->report(['include_moved' => true])['rows']);
        $moved = $rows->where('mac', $dock)->values();
        $this->assertSame(['#041 Clermont', '#056 Winter Haven'], $moved->pluck('site_name')->all());
        $this->assertSame(['Moved. Left this site', 'Moved. Here now'], $moved->pluck('finding')->all());
        $this->assertSame(2, $rows->where('finding', 'Duplicate. In two places now')->count());
    }
}
