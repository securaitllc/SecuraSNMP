<?php

namespace Tests\Feature;

use App\Models\ArpEntry;
use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\HeaderlessPacketSighting;
use App\Models\MacAddress;
use App\Models\Site;
use App\Services\MacPoller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MacPollerTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_upserts_learned_macs_with_vendor_interface_and_juniper_vlan(): void
    {
        $device = Device::factory()->create();
        // Juniper returns the ifIndex directly in dot1qTpFdbPort (561), not a bridge port.
        $iface = DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 561, 'if_name' => 'ge-0/0/5']);

        $walker = function (Device $d, string $oid) {
            if (str_contains($oid, '17.7.1.2.2.1.2')) {
                return ".1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.12.17.34.51 = INTEGER: 561\n"; // fdbId 2, Cisco MAC, port(ifIndex) 561
            }
            if (str_contains($oid, '2636.3.40.1.5.1.5.1.5')) {
                return ".1.3.6.1.4.1.2636.3.40.1.5.1.5.1.5.2 = Gauge32: 4\n";           // jnxExVlanTag: index 2 -> VLAN 4
            }

            return ".1.3.6.1.2.1.17.1.4.1.2.5 = INTEGER: 999\n";                        // basePort map (won't contain 561)
        };

        $n = (new MacPoller($walker))->poll($device);

        $this->assertSame(1, $n);
        $row = MacAddress::first();
        $this->assertSame('00:00:0C:11:22:33', $row->mac);
        $this->assertSame('4', $row->vlan);                  // older EX: index 2 -> jnxExVlanTag tag 4
        $this->assertSame($iface->id, $row->device_interface_id); // 561 matched as ifIndex directly
        $this->assertStringContainsString('Cisco', $row->oui_vendor);
        $this->assertNotNull($row->first_seen_at);
    }

    public function test_an_address_on_a_guest_and_a_corporate_vlan_is_recorded_on_the_corporate_one(): void
    {
        $device = Device::factory()->create();
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 561, 'if_name' => 'ge-0/0/5']);

        // The same address twice in one walk: corporate VLAN 4 first, guest VLAN 999 last.
        // The row keeps one VLAN, and it must not be the guest one.
        $walker = function (Device $d, string $oid) {
            if (str_contains($oid, '17.7.1.2.2.1.2')) {
                return ".1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.12.17.34.51 = INTEGER: 561\n"
                    .".1.3.6.1.2.1.17.7.1.2.2.1.2.3.0.0.12.17.34.51 = INTEGER: 561\n";
            }
            if (str_contains($oid, '2636.3.40.1.5.1.5.1.5')) {
                return ".1.3.6.1.4.1.2636.3.40.1.5.1.5.1.5.2 = Gauge32: 4\n"
                    .".1.3.6.1.4.1.2636.3.40.1.5.1.5.1.5.3 = Gauge32: 999\n";
            }

            return '';
        };

        (new MacPoller($walker))->poll($device);

        $this->assertSame(['4'], MacAddress::pluck('vlan')->all());
    }

    public function test_an_address_on_the_personal_wifi_and_a_corporate_vlan_is_recorded_on_the_corporate_one(): void
    {
        config(['endpoints.personal_vlans' => ['50']]);
        $device = Device::factory()->create();
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 561, 'if_name' => 'ge-0/0/5']);

        // Both walk orders, and a guest VLAN beside them: the strictest VLAN is kept.
        foreach ([[4, 50, 999], [50, 4, 999], [999, 50, 4]] as $tags) {
            MacAddress::query()->delete();
            $walker = function (Device $d, string $oid) use ($tags) {
                if (str_contains($oid, '17.7.1.2.2.1.2')) {
                    return implode('', array_map(fn ($i) => ".1.3.6.1.2.1.17.7.1.2.2.1.2.{$i}.0.0.12.17.34.51 = INTEGER: 561\n", [2, 3, 4]));
                }
                if (str_contains($oid, '2636.3.40.1.5.1.5.1.5')) {
                    return implode('', array_map(fn ($i, $t) => ".1.3.6.1.4.1.2636.3.40.1.5.1.5.1.5.{$i} = Gauge32: {$t}\n", [2, 3, 4], $tags));
                }

                return '';
            };
            (new MacPoller($walker))->poll($device);
            $this->assertSame(['4'], MacAddress::pluck('vlan')->all(), implode(',', $tags));
        }

        // Personal beats guest.
        MacAddress::query()->delete();
        $walker = fn (Device $d, string $oid) => match (true) {
            str_contains($oid, '17.7.1.2.2.1.2') => ".1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.12.17.34.51 = INTEGER: 561\n.1.3.6.1.2.1.17.7.1.2.2.1.2.3.0.0.12.17.34.51 = INTEGER: 561\n",
            str_contains($oid, '2636.3.40.1.5.1.5.1.5') => ".1.3.6.1.4.1.2636.3.40.1.5.1.5.1.5.2 = Gauge32: 50\n.1.3.6.1.4.1.2636.3.40.1.5.1.5.1.5.3 = Gauge32: 999\n",
            default => '',
        };
        (new MacPoller($walker))->poll($device);
        $this->assertSame(['50'], MacAddress::pluck('vlan')->all());
    }

    public function test_a_corrupt_fdb_read_is_rejected_not_upserted(): void
    {
        // A corrupt/truncated SNMP read floods impossible 00:00:xx MACs. The guard must
        // reject the whole batch (0 rows, no writes) so it can't poison the table for the
        // 90-day retention — a good later poll can't overwrite a row keyed by a bogus mac.
        $device = Device::factory()->create();
        $lines = [];
        for ($i = 1; $i <= 40; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.196608.0.0.64.17.%d.%d = INTEGER: 5', $i % 256, ($i * 7) % 256);
        }
        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';

        $n = (new MacPoller($walker))->poll($device);

        $this->assertSame(0, $n, 'a corrupt 00:00-flood batch must be rejected');
        $this->assertSame(0, MacAddress::count(), 'nothing from a corrupt read may be upserted');
    }

    public function test_els_mist_switch_uses_shifted_index_and_vlan_name(): void
    {
        $device = Device::factory()->create();
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 523, 'if_name' => 'ge-0/0/1']);

        $walker = function (Device $d, string $oid) {
            if (str_contains($oid, '17.7.1.2.2.1.2')) {
                return ".1.3.6.1.2.1.17.7.1.2.2.1.2.131072.0.0.12.17.34.51 = INTEGER: 523\n"; // fdbId 131072 (=2<<16)
            }
            if (str_contains($oid, '3.48.1.3.1.1.2')) {
                return ".1.3.6.1.4.1.2636.3.48.1.3.1.1.2.2 = STRING: \"ENDPOINTS\"\n";          // jnxL2ald: index 2 -> name
            }

            return ".1.3.6.1.2.1.17.1.4.1.2.1 = INTEGER: 999\n"; // basePort (no 523), jnxExVlanTag empty
        };

        (new MacPoller($walker))->poll($device);

        $row = MacAddress::first();
        $this->assertSame('ENDPOINTS', $row->vlan);   // 131072>>16 = index 2 -> name
        $this->assertNotNull($row->device_interface_id);
    }

    public function test_re_poll_updates_last_seen_not_first_seen(): void
    {
        $device = Device::factory()->create();
        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2')
            ? ".1.3.6.1.2.1.17.7.1.2.2.1.2.1.0.0.12.17.34.51 = INTEGER: 3\n"
            : ".1.3.6.1.2.1.17.1.4.1.2.3 = INTEGER: 9\n";

        $poller = new MacPoller($walker);
        $poller->poll($device, now()->subDay());
        $first = MacAddress::first()->first_seen_at;
        $poller->poll($device, now());

        $this->assertSame(1, MacAddress::count()); // upsert, not duplicate
        $row = MacAddress::first();
        $this->assertEquals($first->timestamp, $row->first_seen_at->timestamp);
        $this->assertTrue($row->last_seen_at->gt($row->first_seen_at));
    }

    public function test_re_polling_collapses_a_stale_vlan_label_fork_to_one_row(): void
    {
        // The bug: one MAC accumulated a row per VLAN label it was ever decoded under
        // (a raw index "262144" → a wrong name → the right name), so the device page
        // showed the same MAC two or three times. A poll must collapse the forks to the
        // single current row.
        $device = Device::factory()->create();
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 523, 'if_name' => 'ge-0/0/1']);
        foreach (['262144', 'MASSEY-WIFI'] as $staleVlan) {
            MacAddress::create([
                'device_id' => $device->id, 'mac' => '00:00:0C:11:22:33', 'vlan' => $staleVlan,
                'oui_vendor' => 'Cisco', 'first_seen_at' => now()->subDay(), 'last_seen_at' => now()->subDay(),
            ]);
        }
        $this->assertSame(2, MacAddress::count());

        $walker = function (Device $d, string $oid) {
            if (str_contains($oid, '17.7.1.2.2.1.2')) {
                return ".1.3.6.1.2.1.17.7.1.2.2.1.2.131072.0.0.12.17.34.51 = INTEGER: 523\n"; // fdbId 2<<16
            }
            if (str_contains($oid, '3.48.1.3.1.1.2')) {
                return ".1.3.6.1.4.1.2636.3.48.1.3.1.1.2.2 = STRING: \"WORKSTATIONS_PRINTERS\"\n";
            }

            return ".1.3.6.1.2.1.17.1.4.1.2.1 = INTEGER: 999\n";
        };

        (new MacPoller($walker))->poll($device);

        $this->assertSame(1, MacAddress::count(), 'stale VLAN forks must collapse to one row');
        $this->assertSame('WORKSTATIONS_PRINTERS', MacAddress::sole()->vlan);
    }

    public function test_a_mac_the_walk_no_longer_lists_is_marked_absent_not_left_looking_present(): void
    {
        // The whole bug behind "121 addresses on ge-0/0/22": the port went down, its
        // switching table emptied, and every row it had ever learned sat unchanged for
        // the 90-day retention. A successful poll that does not list a MAC is positive
        // evidence it left the table, and that has to be written down.
        $device = Device::factory()->create();
        $port = DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 561, 'if_name' => 'ge-0/0/22']);

        $gone = MacAddress::create([
            'device_id' => $device->id,
            'device_interface_id' => $port->id,
            'mac' => 'D4:A2:CD:4E:99:F4',
            'vlan' => '30',
            'first_seen_at' => now()->subDays(20),
            'last_seen_at' => now()->subMinutes(30),
        ]);

        // A healthy walk that returns a DIFFERENT, still-present MAC.
        $walker = function (Device $d, string $oid) {
            if (str_contains($oid, '17.7.1.2.2.1.2')) {
                return ".1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.12.17.34.51 = INTEGER: 561\n";
            }

            return '';
        };
        (new MacPoller($walker))->poll($device);

        $this->assertNotNull($gone->fresh()->absent_since, 'a MAC the switch stopped reporting must be marked gone');
        $this->assertNotNull($gone->fresh()->device_interface_id, 'but the port it was on stays readable');
        $this->assertNull(
            MacAddress::where('mac', '00:00:0C:11:22:33')->first()->absent_since,
            'the MAC the walk did return is present',
        );
    }

    public function test_a_mac_that_comes_back_clears_its_absence(): void
    {
        $device = Device::factory()->create();
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 561, 'if_name' => 'ge-0/0/5']);
        MacAddress::create([
            'device_id' => $device->id,
            'mac' => '00:00:0C:11:22:33',
            'vlan' => '4',
            'first_seen_at' => now()->subDays(20),
            'last_seen_at' => now()->subHours(6),
            'absent_since' => now()->subHours(5),
        ]);

        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2')
            ? ".1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.12.17.34.51 = INTEGER: 561\n"
            : '';
        (new MacPoller($walker))->poll($device);

        $this->assertNull(MacAddress::where('mac', '00:00:0C:11:22:33')->first()->absent_since);
    }

    public function test_a_rejected_corrupt_read_never_marks_anything_absent(): void
    {
        // The batch guard returns before any write. A corrupt walk must not be read as
        // "everything left the switch" — that would blank the whole fleet's placement.
        $device = Device::factory()->create();
        $row = MacAddress::create([
            'device_id' => $device->id,
            'mac' => 'D4:A2:CD:4E:99:F4',
            'vlan' => '30',
            'first_seen_at' => now()->subDays(20),
            'last_seen_at' => now()->subMinutes(30),
        ]);

        $lines = [];
        for ($i = 1; $i <= 40; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.196608.0.0.64.17.%d.%d = INTEGER: 5', $i % 256, ($i * 7) % 256);
        }
        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';

        (new MacPoller($walker))->poll($device);

        $this->assertNull($row->fresh()->absent_since);
    }

    public function test_addresses_that_are_really_ip_header_bytes_are_not_stored(): void
    {
        $device = Device::factory()->create();
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 561, 'if_name' => 'xe-0/1/1']);

        $walker = function (Device $d, string $oid) {
            if (! str_contains($oid, '17.7.1.2.2.1.2')) {
                return '';
            }

            return implode("\n", [
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.64.17.46.156 = INTEGER: 561',   // 00:00:40:11:2E:9C  TTL 64, UDP, checksum
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.128.17.3.233 = INTEGER: 561',   // 00:00:80:11:03:E9  TTL 128, UDP
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.127.17.9.9 = INTEGER: 561',     // 00:00:7F:11:09:09  TTL 127, UDP
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.64.0.64.6.1.2 = INTEGER: 561',      // 40:00:40:06:01:02  don't-fragment, TTL 64, TCP
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.12.17.34.51 = INTEGER: 561',    // 00:00:0C:11:22:33  a real Cisco address
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.94.0.1.17 = INTEGER: 561',      // 00:00:5E:00:01:11  VRRP
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.64.34.1.2 = INTEGER: 561',      // 00:00:40:22:01:02  same vendor block, not a header
            ])."\n";
        };

        (new MacPoller($walker))->poll($device);

        $this->assertSame(
            ['00:00:0C:11:22:33', '00:00:40:22:01:02', '00:00:5E:00:01:11'],
            MacAddress::where('device_id', $device->id)->orderBy('mac')->pluck('mac')->all(),
        );
    }

    public function test_stored_header_byte_addresses_are_removed_by_the_migration(): void
    {
        $device = Device::factory()->create();
        foreach (['00:00:40:11:2E:9C', '00:00:80:11:03:E9', '40:00:40:06:01:02', '00:00:0C:11:22:33', 'BC:80:4E:55:12:11'] as $mac) {
            MacAddress::create(['device_id' => $device->id, 'mac' => $mac, 'vlan' => 'X', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }

        (require database_path('migrations/2026_12_16_000001_remove_ip_header_byte_mac_rows.php'))->up();

        $this->assertSame(['00:00:0C:11:22:33', 'BC:80:4E:55:12:11'], MacAddress::orderBy('mac')->pluck('mac')->all());
    }

    public function test_the_port_that_saw_headerless_packets_is_recorded(): void
    {
        $device = Device::factory()->create();
        $uplink = DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 561, 'if_name' => 'xe-0/1/1']);

        $walker = function (Device $d, string $oid) {
            if (! str_contains($oid, '17.7.1.2.2.1.2')) {
                return '';
            }

            return implode("\n", [
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.64.17.46.156 = INTEGER: 561',   // 00:00:40:11 on the uplink
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.64.17.9.9 = INTEGER: 561',      // 00:00:40:11 again, another checksum
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.128.17.3.233 = INTEGER: 561',   // 00:00:80:11
                '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.12.17.34.51 = INTEGER: 561',    // a real address
            ])."\n";
        };

        (new MacPoller($walker))->poll($device);
        (new MacPoller($walker))->poll($device);

        $rows = HeaderlessPacketSighting::orderBy('signature')->get();
        $this->assertSame(['00:00:40:11', '00:00:80:11'], $rows->pluck('signature')->all());
        $this->assertSame([4, 2], $rows->pluck('addresses')->all(), 'two polls: 2+2 and 1+1');
        $this->assertSame([2, 2], $rows->pluck('polls')->all());
        $this->assertSame($uplink->id, $rows[0]->device_interface_id);
        $this->assertSame(1, MacAddress::count(), 'the addresses themselves are still not stored');
    }

    /** A device can be given an address shaped like header bytes. One the gateway holds in ARP is a device. */
    public function test_a_header_shaped_address_the_gateway_knows_is_stored_as_a_device(): void
    {
        $site = Site::factory()->create();
        $device = Device::factory()->create(['site_id' => $site->id]);
        ArpEntry::create(['device_id' => $device->id, 'site_id' => $site->id, 'ip' => '10.49.1.20', 'mac' => '00:00:40:11:AA:01', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", [
            '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.64.17.170.1 = INTEGER: 561',   // 00:00:40:11:AA:01  in ARP: a device
            '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.64.17.170.2 = INTEGER: 561',   // 00:00:40:11:AA:02  nobody owns it
            '.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.12.17.34.51 = INTEGER: 561',
        ])."\n" : '';

        (new MacPoller($walker))->poll($device);

        $this->assertSame(['00:00:0C:11:22:33', '00:00:40:11:AA:01'], MacAddress::orderBy('mac')->pluck('mac')->all());
    }

    /** Made-up addresses sent from one port must not make the poller throw away the rest of the switch. */
    public function test_implausible_addresses_on_one_port_do_not_discard_the_whole_table(): void
    {
        $device = Device::factory()->create();
        $good = DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 505, 'if_name' => 'ge-0/0/5']);
        $bad = DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 507, 'if_name' => 'ge-0/0/7']);
        $then = now()->subMinutes(15);
        // Known before: one that has since left the good port, one sitting on the flooded port.
        MacAddress::create(['device_id' => $device->id, 'device_interface_id' => $good->id, 'mac' => 'BC:80:4E:00:00:01', 'vlan' => '2', 'first_seen_at' => $then, 'last_seen_at' => $then]);
        MacAddress::create(['device_id' => $device->id, 'device_interface_id' => $bad->id, 'mac' => 'BC:80:4E:00:00:02', 'vlan' => '2', 'first_seen_at' => $then, 'last_seen_at' => $then]);

        $lines = [];
        for ($i = 1; $i <= 60; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.2.0.0.170.%d.%d.%d = INTEGER: 507', $i, $i, $i); // 00:00:AA:..
        }
        for ($i = 1; $i <= 12; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.2.%d.21.93.7.8.%d = INTEGER: 505', 16 + 4 * $i, $i);    // twelve makers
        }
        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines)."\n" : '';

        $n = (new MacPoller($walker))->poll($device);

        $this->assertSame(12, $n, 'the rest of the table is kept');
        $this->assertSame(0, MacAddress::where('mac', 'like', '00:00:AA:%')->count(), 'the made-up addresses are not stored');
        $this->assertNotNull(MacAddress::where('mac', 'BC:80:4E:00:00:01')->value('absent_since'), 'a departed address is still marked gone');
        $this->assertNull(MacAddress::where('mac', 'BC:80:4E:00:00:02')->value('absent_since'), 'the unread port is not judged');
    }
}
