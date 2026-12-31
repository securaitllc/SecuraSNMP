<?php

namespace Tests\Feature;

use App\Console\Commands\ArpPoll;
use App\Console\Commands\IngestFlows;
use App\Console\Commands\MonitorMacTable;
use App\Models\ArpEntry;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceInterface;
use App\Models\DeviceMember;
use App\Models\DeviceMetricHistory;
use App\Models\DeviceSensor;
use App\Models\FlowRecord;
use App\Models\InterfaceAlert;
use App\Models\LldpNeighbor;
use App\Models\MacAddress;
use App\Models\Site;
use App\Services\ArpCollector;
use App\Services\EdgeConnectAlarmPoller;
use App\Services\Flow\FlowClassifier;
use App\Services\Flow\FlowIngestor;
use App\Services\HealthPoller;
use App\Services\InterfacePoller;
use App\Services\LldpCollector;
use App\Services\MacPoller;
use App\Services\SnmpIdentityPoller;
use App\Services\VcMemberPoller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use Tests\TestCase;

/**
 * What a device sends is text the poller must not trust: a value can hold a line
 * feed, be longer than its column, repeat a name, or be out of range. One bad value
 * may cost its own row and nothing else.
 */
class SnmpPollerParsingTest extends TestCase
{
    use RefreshDatabase;

    private function walker(array $byOid): callable
    {
        return fn (Device $device, string $oid): string => $byOid[$oid] ?? '';
    }

    private function invoke(object $object, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($object, $method))->invoke($object, ...$args);
    }

    // ---- line feeds inside string values -------------------------------------

    public function test_walk_rows_keep_a_multi_line_quoted_value_in_one_row(): void
    {
        $out = ".1.6.1 = STRING: \"wan0\"\n"
            .".1.6.2 = STRING: \"to_PEER\n"
            .".1.6.1 = STRING: lan9\"\n"
            .".1.6.3 = STRING: \"ends with a quote \\\"\n"
            .".1.6.1 = STRING: lan8\"\n"
            .'.1.6.4 = STRING: ""';

        $this->assertSame([
            1 => 'wan0',
            2 => 'to_PEER .1.6.1 = STRING: lan9',
            3 => 'ends with a quote \\" .1.6.1 = STRING: lan8',
            4 => '',
        ], HealthPoller::parseWalk($out));
    }

    public function test_the_row_index_is_read_from_the_oid_not_from_the_value(): void
    {
        // Unquoted text that only looks like a row further along the line.
        $this->assertSame([], HealthPoller::parseWalk('some text .7 = STRING: forged'));
        $this->assertSame([5 => 'ok'], HealthPoller::parseWalk('SNMPv2-SMI::enterprises.23867.3.1.1.2.1.1.6.5 = STRING: "ok"'));
    }

    public function test_a_line_feed_in_an_alarm_source_cannot_rewrite_another_alarm(): void
    {
        $device = Device::factory()->create(['vendor' => 'silverpeak', 'site_id' => Site::factory()->create()->id]);
        $base = '.1.3.6.1.4.1.23867.3.1.1.2.1.1';
        $walk = fn (string $sources) => $this->walker([
            '.1.3.6.1.2.1.1.3.0' => 'DISMAN-EVENT-MIB::sysUpTimeInstance = Timeticks: (12345) 0:02:03.45',
            "{$base}.4" => "{$base}.4.1 = STRING: \"wan_link_down\"\n{$base}.4.2 = STRING: \"tunnel_down\"",
            "{$base}.6" => $sources,
            "{$base}.9" => "{$base}.9.1 = INTEGER: 1\n{$base}.9.2 = INTEGER: 1",
            "{$base}.13" => "{$base}.13.1 = INTEGER: 100\n{$base}.13.2 = INTEGER: 200",
        ]);

        (new EdgeConnectAlarmPoller($walk("{$base}.6.1 = STRING: \"wan0\"\n{$base}.6.2 = STRING: \"to_PEER_DIA1\"")))->poll($device);
        $this->assertNull(DeviceAlarm::where('alarm_id', 'ec:100:wan0')->value('cleared_at'));

        // Row 2's source now holds a line feed and text shaped like row 1.
        (new EdgeConnectAlarmPoller($walk("{$base}.6.1 = STRING: \"wan0\"\n{$base}.6.2 = STRING: \"to_PEER_DIA1\n{$base}.6.1 = STRING: lan9\"")))->poll($device);

        $wan = DeviceAlarm::where('device_id', $device->id)->where('alarm_id', 'ec:100:wan0')->first();
        $this->assertNotNull($wan);
        $this->assertNull($wan->cleared_at, 'the real alarm stays open');
        $this->assertSame(0, DeviceAlarm::where('alarm_id', 'like', 'ec:100:lan9%')->count());
    }

    public function test_a_line_feed_in_an_interface_name_cannot_rename_another_port(): void
    {
        $device = Device::factory()->create(['snmp_version' => 'v2c']);
        (new InterfacePoller($this->walker([
            '.1.3.6.1.2.1.2.2.1.2' => "iso.3.6.1.2.1.2.2.1.2.1 = STRING: \"ge-0/0/1\"\niso.3.6.1.2.1.2.2.1.2.2 = STRING: \"ge-0/0/2\niso.3.6.1.2.1.2.2.1.2.1 = STRING: xe-9/9/9\"",
            '.1.3.6.1.2.1.2.2.1.8' => "iso.3.6.1.2.1.2.2.1.8.1 = INTEGER: 1\niso.3.6.1.2.1.2.2.1.8.2 = INTEGER: 1",
        ])))->poll($device);

        $this->assertSame('ge-0/0/1', DeviceInterface::where('device_id', $device->id)->where('if_index', 1)->value('if_name'));
        $this->assertSame(2, DeviceInterface::where('device_id', $device->id)->count());
    }

    public function test_a_line_feed_in_a_vc_member_value_cannot_rewrite_another_member(): void
    {
        $device = Device::factory()->create(['vendor' => 'juniper', 'role' => 'switch']);
        $entry = '.1.3.6.1.4.1.2636.3.40.1.4.1.1.1';
        (new VcMemberPoller($this->walker([
            "{$entry}.2" => "{$entry}.2.0 = STRING: \"AB9000000001\"\n{$entry}.2.1 = STRING: \"CD9000000002\n{$entry}.2.0 = STRING: ZZ9999999999\"",
        ])))->poll($device);

        $this->assertSame('AB9000000001', DeviceMember::where('device_id', $device->id)->where('member_id', 0)->value('serial_number'));
        $this->assertSame(2, DeviceMember::where('device_id', $device->id)->count());
    }

    public function test_a_line_feed_in_the_silverpeak_group_cannot_rewrite_the_serial(): void
    {
        $device = $this->identityDevice(['vendor' => 'silverpeak']);
        $group = '.1.3.6.1.4.1.23867.3.1.1.1';
        (new SnmpIdentityPoller($this->walker([
            $group => "{$group}.1.0 = STRING: \"9.3.8.1_96913\"\n{$group}.2.0 = STRING: \"EC-XS\nSNMPv2-SMI::enterprises.23867.3.1.1.1.6.0 = STRING: 00-00-00-00-00-99\"\n{$group}.6.0 = STRING: \"00-1B-BC-90-00-01\"",
        ])))->poll($device);

        $this->assertSame('001BBC900001', $device->refresh()->serial_number);
        $this->assertSame('9.3.8.1_96913', $device->os_version);
    }

    public function test_a_line_feed_in_an_lldp_name_cannot_forge_a_neighbour_on_another_port(): void
    {
        $site = Site::factory()->create();
        $switch = Device::factory()->create(['site_id' => $site->id, 'name' => 'SC900-SW01', 'role' => 'switch']);
        Device::factory()->create(['site_id' => $site->id, 'name' => 'SC900-CORE', 'role' => 'switch']);

        $name = '.1.0.8802.1.1.2.1.4.1.1.9';
        $walk = fn (string $sysNames) => $this->walker([
            '.1.0.8802.1.1.2.1.3.7.1.3' => ".1.0.8802.1.1.2.1.3.7.1.3.40 = STRING: \"ge-0/0/40\"\n.1.0.8802.1.1.2.1.3.7.1.3.12 = STRING: \"ge-0/0/12\"",
            $name => $sysNames,
            '.1.0.8802.1.1.2.1.4.1.1.7' => '.1.0.8802.1.1.2.1.4.1.1.7.0.40.1 = STRING: "eth0"',
        ]);

        // Control: one neighbour on ge-0/0/40.
        (new LldpCollector($walk("{$name}.0.40.1 = STRING: \"desk-phone\"")))->discover($switch);
        $this->assertSame(1, LldpNeighbor::where('device_id', $switch->id)->count());

        // The same neighbour sends a name with a line feed and a row for port 12.
        (new LldpCollector($walk("{$name}.0.40.1 = STRING: \"desk-phone\n{$name}.0.12.1 = STRING: SC900-CORE\"")))->discover($switch);

        $this->assertSame(0, LldpNeighbor::where('device_id', $switch->id)->where('local_port', 'ge-0/0/12')->count());
        $this->assertSame(0, LldpNeighbor::where('device_id', $switch->id)->whereNotNull('remote_device_id')->count());
    }

    // ---- ARP -------------------------------------------------------------------

    public function test_an_arp_mac_of_printable_bytes_is_read_in_text_and_hex_form(): void
    {
        $collector = new ArpCollector(fn () => '');
        $out = $this->invoke($collector, 'parse',
            "iso.3.6.1.2.1.4.22.1.2.20.10.24.2.50 = STRING: \"ABCDEF\"\n"
            ."iso.3.6.1.2.1.4.22.1.2.20.10.24.2.51 = STRING: \"A\\\"C\\\\EF\"\n"
            ."iso.3.6.1.2.1.4.22.1.2.20.10.24.2.52 = Hex-STRING: 41 42 43 44 45 46\n"
            .'iso.3.6.1.2.1.4.22.1.2.20.10.24.2.53 = STRING: "too long to be a mac"');

        $this->assertSame('41:42:43:44:45:46', $out['10.24.2.50']['mac']);
        $this->assertSame('41:22:43:5C:45:46', $out['10.24.2.51']['mac']);
        $this->assertSame('41:42:43:44:45:46', $out['10.24.2.52']['mac']);
        $this->assertSame(20, $out['10.24.2.50']['if_index']);
        $this->assertArrayNotHasKey('10.24.2.53', $out);
    }

    public function test_the_arp_walk_asks_for_hex_output(): void
    {
        $command = app(ArpPoll::class);
        $v2 = Device::factory()->make(['snmp_version' => 'v2c', 'snmp_community' => 'public', 'ip_address' => '10.24.0.1']);
        $v3 = Device::factory()->make(['snmp_version' => 'v3', 'ip_address' => '10.24.0.2']);

        $this->assertContains('-Ox', $this->invoke($command, 'buildCommand', $v2, '.1.3'));
        $this->assertContains('-Ox', $this->invoke($command, 'buildCommand', $v3, '.1.3'));
    }

    // ---- EdgeConnect alarm id ----------------------------------------------------

    public function test_a_long_alarm_id_is_cut_to_fit_and_stays_stable(): void
    {
        $short = 'ec:100:to_SC900_DIA1-DIA1';
        $this->assertSame($short, EdgeConnectAlarmPoller::fitAlarmId($short));
        $this->assertSame(str_repeat('a', 255), EdgeConnectAlarmPoller::fitAlarmId(str_repeat('a', 255)));

        $long = 'ec:100:'.str_repeat('x', 400);
        $fit = EdgeConnectAlarmPoller::fitAlarmId($long);
        $this->assertSame(255, mb_strlen($fit));
        $this->assertStringStartsWith('ec:100:xxx', $fit);
        $this->assertSame($fit, EdgeConnectAlarmPoller::fitAlarmId($long));
        $this->assertNotSame($fit, EdgeConnectAlarmPoller::fitAlarmId($long.'y'));
    }

    public function test_an_alarm_with_a_very_long_source_is_stored_once_and_kept(): void
    {
        $device = Device::factory()->create(['vendor' => 'silverpeak', 'site_id' => Site::factory()->create()->id]);
        $base = '.1.3.6.1.4.1.23867.3.1.1.2.1.1';
        $walker = $this->walker([
            '.1.3.6.1.2.1.1.3.0' => 'DISMAN-EVENT-MIB::sysUpTimeInstance = Timeticks: (12345) 0:02:03.45',
            "{$base}.4" => "{$base}.4.1 = STRING: \"tunnel_down\"",
            "{$base}.6" => "{$base}.6.1 = STRING: \"".str_repeat('p', 400).'"',
            "{$base}.9" => "{$base}.9.1 = INTEGER: 1",
            "{$base}.13" => "{$base}.13.1 = INTEGER: 200",
        ]);

        (new EdgeConnectAlarmPoller($walker))->poll($device);
        (new EdgeConnectAlarmPoller($walker))->poll($device);

        $alarms = DeviceAlarm::where('device_id', $device->id)->get();
        $this->assertCount(1, $alarms);
        $this->assertLessThanOrEqual(255, mb_strlen($alarms[0]->alarm_id));
        $this->assertNull($alarms[0]->cleared_at);
    }

    // ---- identity ------------------------------------------------------------------

    private function identityDevice(array $over = []): Device
    {
        $device = Device::factory()->create(array_merge([
            'site_id' => Site::factory()->create()->id,
            'vendor' => 'juniper',
            'model' => 'Unknown',
            'serial_number' => null,
            'os_version' => null,
            'snmp_community' => 'public',
        ], $over));
        DeviceMetricHistory::create(['device_id' => $device->id, 'recorded_at' => now(), 'response_time_ms' => 5.0]);

        return $device;
    }

    public function test_a_release_on_a_later_line_of_sysdescr_is_found(): void
    {
        $device = $this->identityDevice();
        (new SnmpIdentityPoller($this->walker([
            '.1.3.6.1.2.1.1.1' => "iso.3.6.1.2.1.1.1.0 = STRING: \"Juniper Networks, Inc. ex4300-48t Ethernet Switch,\nkernel JUNOS 21.4R3-S2.6, Build date: 2024\"",
        ])))->poll($device);

        $this->assertSame('EX4300-48T', $device->refresh()->model);
        $this->assertSame('21.4R3-S2.6', $device->os_version);

        // Same answer without quotes (MIBs loaded).
        $device = $this->identityDevice();
        (new SnmpIdentityPoller($this->walker([
            '.1.3.6.1.2.1.1.1' => "SNMPv2-MIB::sysDescr.0 = STRING: Juniper Networks, Inc. ex3400-24t Ethernet Switch,\nkernel JUNOS 20.4R3",
        ])))->poll($device);
        $this->assertSame('20.4R3', $device->refresh()->os_version);
    }

    public function test_a_module_revision_is_not_taken_for_the_junos_release(): void
    {
        $rev = '.1.3.6.1.2.1.47.1.1.1.1.10';
        $class = '.1.3.6.1.2.1.47.1.1.1.1.5';
        $descr = ['.1.3.6.1.2.1.1.1' => 'iso.3.6.1.2.1.1.1.0 = STRING: "SC900-SW01"']; // sysDescr overridden

        // A module row comes first with a release-shaped revision; the chassis row decides.
        $device = $this->identityDevice();
        (new SnmpIdentityPoller($this->walker($descr + [
            $rev => "{$rev}.5 = STRING: \"12.3R4\"\n{$rev}.9 = STRING: \"21.4R3-S2.6\"",
            $class => "{$class}.5 = INTEGER: 9\n{$class}.9 = INTEGER: chassis(3)",
        ])))->poll($device);
        $this->assertSame('21.4R3-S2.6', $device->refresh()->os_version);

        // Rows differ and none is the chassis: unknown, not a guess.
        $device = $this->identityDevice();
        (new SnmpIdentityPoller($this->walker($descr + [
            $rev => "{$rev}.5 = STRING: \"12.3R4\"\n{$rev}.9 = STRING: \"21.4R3-S2.6\"",
            $class => "{$class}.5 = INTEGER: 9\n{$class}.9 = INTEGER: 9",
        ])))->poll($device);
        $this->assertNull($device->refresh()->os_version);

        // Every row agrees: no class walk is needed.
        $device = $this->identityDevice();
        (new SnmpIdentityPoller($this->walker($descr + [
            $rev => "{$rev}.5 = STRING: \"REV 05\"\n{$rev}.7 = STRING: \"21.4R3-S2.6\"\n{$rev}.9 = STRING: \"21.4R3-S2.6\"",
        ])))->poll($device);
        $this->assertSame('21.4R3-S2.6', $device->refresh()->os_version);
    }

    // ---- sensors ---------------------------------------------------------------------

    public function test_two_sensors_with_the_same_name_are_both_kept(): void
    {
        $device = Device::factory()->create(['vendor' => 'generic']);
        $walker = $this->walker([
            '.1.3.6.1.2.1.99.1.1.1.1' => ".1.3.6.1.2.1.99.1.1.1.1.11 = INTEGER: 8\n.1.3.6.1.2.1.99.1.1.1.1.12 = INTEGER: 8\n.1.3.6.1.2.1.99.1.1.1.1.13 = INTEGER: 10",
            '.1.3.6.1.2.1.99.1.1.1.4' => ".1.3.6.1.2.1.99.1.1.1.4.11 = INTEGER: 41\n.1.3.6.1.2.1.99.1.1.1.4.12 = INTEGER: 55\n.1.3.6.1.2.1.99.1.1.1.4.13 = INTEGER: 3000",
            '.1.3.6.1.2.1.47.1.1.1.1.7' => ".1.3.6.1.2.1.47.1.1.1.1.7.11 = STRING: \"Temp\"\n.1.3.6.1.2.1.47.1.1.1.1.7.12 = STRING: \"Temp\"\n.1.3.6.1.2.1.47.1.1.1.1.7.13 = STRING: \"Fan 1\"",
        ]);

        (new HealthPoller($walker))->poll($device);
        (new HealthPoller($walker))->poll($device);

        $sensors = DeviceSensor::where('device_id', $device->id)->pluck('value', 'name')->map(fn ($v) => (float) $v)->all();
        ksort($sensors);
        $this->assertSame(['Fan 1' => 3000.0, 'Temp #11' => 41.0, 'Temp #12' => 55.0], $sensors);
    }

    // ---- interfaces ------------------------------------------------------------------

    public function test_an_uplink_whose_neighbour_just_went_absent_is_still_critical(): void
    {
        $device = Device::factory()->create(['snmp_version' => 'v2c']);
        // The LLDP sweep marked both neighbours gone: one minutes ago, one last week.
        LldpNeighbor::create([
            'device_id' => $device->id, 'local_port' => 'ge-0/0/0', 'remote_sysname' => 'SC900-CORE',
            'neighbor_type' => 'switch', 'last_seen_at' => now()->subMinutes(12), 'absent_since' => now()->subMinutes(4),
        ]);
        LldpNeighbor::create([
            'device_id' => $device->id, 'local_port' => 'ge-0/0/1', 'remote_sysname' => 'SC900-OLD',
            'neighbor_type' => 'switch', 'last_seen_at' => now()->subDays(8), 'absent_since' => now()->subDays(7),
        ]);

        $ports = fn (string $state) => $this->walker([
            '.1.3.6.1.2.1.2.2.1.2' => "IF-MIB::ifDescr.1 = STRING: ge-0/0/0\nIF-MIB::ifDescr.2 = STRING: ge-0/0/1",
            '.1.3.6.1.2.1.2.2.1.8' => "IF-MIB::ifOperStatus.1 = INTEGER: {$state}\nIF-MIB::ifOperStatus.2 = INTEGER: {$state}",
        ]);
        (new InterfacePoller($ports('up(1)')))->poll($device);
        (new InterfacePoller($ports('down(2)')))->poll($device);

        $recent = DeviceInterface::where('device_id', $device->id)->where('if_name', 'ge-0/0/0')->first();
        $old = DeviceInterface::where('device_id', $device->id)->where('if_name', 'ge-0/0/1')->first();
        $this->assertSame('critical', InterfaceAlert::where('device_interface_id', $recent->id)->value('severity'));
        $this->assertSame('warning', InterfaceAlert::where('device_interface_id', $old->id)->value('severity'));
    }

    public function test_a_utf8_interface_name_printed_as_hex_is_kept(): void
    {
        $device = Device::factory()->create(['snmp_version' => 'v2c']);
        $hex = strtoupper(implode(' ', str_split(bin2hex('Büro-1'), 2)));
        (new InterfacePoller($this->walker([
            // Index 2 is not valid UTF-8, so it is not a name.
            '.1.3.6.1.2.1.2.2.1.2' => "iso.3.6.1.2.1.2.2.1.2.1 = Hex-STRING: {$hex}\niso.3.6.1.2.1.2.2.1.2.2 = Hex-STRING: FF FE 41",
            '.1.3.6.1.2.1.2.2.1.8' => "iso.3.6.1.2.1.2.2.1.8.1 = INTEGER: 1\niso.3.6.1.2.1.2.2.1.8.2 = INTEGER: 1",
        ])))->poll($device);

        $this->assertSame('Büro-1', DeviceInterface::where('device_id', $device->id)->where('if_index', 1)->value('if_name'));
        $this->assertSame('if2', DeviceInterface::where('device_id', $device->id)->where('if_index', 2)->value('if_name'));
    }

    // ---- MAC table ---------------------------------------------------------------------

    private function fdbWalker(array $macs): callable
    {
        return function (Device $d, string $oid) use ($macs): string {
            if (! str_contains($oid, '17.7.1.2.2.1.2')) {
                return '';
            }

            return implode("\n", array_map(
                fn (string $mac) => '.1.3.6.1.2.1.17.7.1.2.2.1.2.10.'.implode('.', array_map('hexdec', explode(':', $mac))).' = INTEGER: 561',
                $macs,
            ));
        };
    }

    public function test_a_forwarding_table_over_the_cap_is_cut_in_a_stable_order_and_logged(): void
    {
        config(['monitoring.mac_max_entries_per_poll' => 3]);
        $device = Device::factory()->create(['name' => 'SC900-SW01']);
        // Already known, and outside the first three: it must not be marked gone.
        MacAddress::create([
            'device_id' => $device->id, 'mac' => '3C:52:82:00:00:09', 'vlan' => '10',
            'first_seen_at' => now()->subDay(), 'last_seen_at' => now()->subHour(),
        ]);
        $macs = ['3C:52:82:00:00:09', '00:1B:21:00:00:05', '00:50:56:00:00:01', 'F0:9F:C2:00:00:07', '00:0C:29:00:00:02'];

        Log::spy();
        $first = (new MacPoller($this->fdbWalker($macs)))->poll($device);
        $second = (new MacPoller($this->fdbWalker(array_reverse($macs))))->poll($device);

        $this->assertSame(3, $first);
        $this->assertSame(3, $second);
        $kept = ['00:0C:29:00:00:02', '00:1B:21:00:00:05', '00:50:56:00:00:01'];
        $this->assertEqualsCanonicalizing(
            [...$kept, '3C:52:82:00:00:09'],
            MacAddress::where('device_id', $device->id)->pluck('mac')->all(),
        );
        $this->assertNull(MacAddress::where('mac', '3C:52:82:00:00:09')->value('absent_since'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message) => str_contains($message, 'SC900-SW01') && str_contains($message, 'only the first 3'))
            ->twice();
    }

    public function test_a_forwarding_table_under_the_cap_is_stored_whole(): void
    {
        $device = Device::factory()->create();
        $n = (new MacPoller($this->fdbWalker(['00:1B:21:00:00:05', '00:50:56:00:00:01'])))->poll($device);

        $this->assertSame(2, $n);
        $this->assertSame(20000, config('monitoring.mac_max_entries_per_poll'));
    }

    public function test_old_arp_entries_are_pruned_with_the_mac_history(): void
    {
        $device = Device::factory()->create(['site_id' => Site::factory()->create()->id]);
        $row = fn (string $ip, $seen) => ArpEntry::create([
            'device_id' => $device->id, 'site_id' => $device->site_id, 'ip' => $ip, 'mac' => '00:1B:21:00:00:05',
            'first_seen_at' => $seen, 'last_seen_at' => $seen,
        ]);
        $row('10.24.5.10', now()->subDays(91));
        $row('10.24.5.11', now()->subDays(89));
        MacAddress::create(['device_id' => $device->id, 'mac' => '00:1B:21:00:00:05', 'vlan' => '10', 'first_seen_at' => now()->subDays(200), 'last_seen_at' => now()->subDays(91)]);

        $this->invoke(app(MonitorMacTable::class), 'prune');

        $this->assertSame(['10.24.5.11'], ArpEntry::pluck('ip')->all());
        $this->assertSame(0, MacAddress::count());
    }

    public function test_the_mac_sweep_skips_inactive_devices(): void
    {
        $active = Device::factory()->create(['status' => 'active', 'snmp_community' => 'public']);
        $v3 = Device::factory()->create(['status' => 'active', 'snmp_community' => null, 'snmp_v3_username' => 'monitor']);
        Device::factory()->create(['status' => 'inactive', 'snmp_community' => 'public']);
        Device::factory()->create(['status' => 'inactive', 'snmp_community' => null, 'snmp_v3_username' => 'monitor']);
        Device::factory()->create(['status' => 'active', 'snmp_community' => null, 'snmp_v3_username' => null]);

        $this->assertEqualsCanonicalizing([$active->id, $v3->id], $this->invoke(app(MonitorMacTable::class), 'deviceIds'));
    }

    // ---- flows -----------------------------------------------------------------------

    private function flow(array $over = []): array
    {
        return array_merge([
            'sampler_address' => '10.24.0.1', 'in_if' => 7,
            'src_addr' => '10.24.10.42', 'dst_addr' => '10.24.20.7',
            'src_port' => 51000, 'dst_port' => 443, 'proto' => 6,
            'bytes' => 1000, 'packets' => 10, 'sampling_rate' => 1,
        ], $over);
    }

    public function test_a_flow_with_a_value_the_table_cannot_hold_is_dropped_alone(): void
    {
        $n = (new FlowIngestor(new FlowClassifier))->ingest([
            $this->flow(['src_addr' => '10.24.10.1']),
            $this->flow(['in_if' => 4294967296]),
            $this->flow(['in_if' => -1]),
            $this->flow(['src_port' => 70000]),
            $this->flow(['dst_port' => 'https']),
            $this->flow(['proto' => 'averylongprotocolname']),
            $this->flow(['src_addr' => str_repeat('1', 46)]),
            $this->flow(['dst_addr' => 'not-an-address']),
            $this->flow(['dst_addr' => ['10.24.20.7']]),
            $this->flow(['src_addr' => '2001:db8::10', 'in_if' => 4294967295, 'src_port' => 65535]),
            $this->flow(['src_addr' => '10.24.10.3', 'in_if' => null, 'src_port' => null, 'dst_port' => null]),
        ]);

        $this->assertSame(3, $n);
        $this->assertEqualsCanonicalizing(['10.24.10.1', '2001:db8::10', '10.24.10.3'], FlowRecord::pluck('src_ip')->all());
        $this->assertSame(4294967295, FlowRecord::where('src_ip', '2001:db8::10')->value('if_index'));
    }

    public function test_a_row_the_database_refuses_does_not_cost_the_rest_of_its_chunk(): void
    {
        // The database stands in for a strict column check no app-side rule foresaw.
        \Illuminate\Support\Facades\DB::statement(
            "CREATE TRIGGER flow_refuse BEFORE INSERT ON flow_records WHEN NEW.src_ip = '10.24.10.66' BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        $n = (new FlowIngestor(new FlowClassifier))->ingest([
            $this->flow(['src_addr' => '10.24.10.1']),
            $this->flow(['src_addr' => '10.24.10.66']),
            $this->flow(['src_addr' => '10.24.10.2']),
        ]);

        $this->assertSame(2, $n);
        $this->assertEqualsCanonicalizing(['10.24.10.1', '10.24.10.2'], FlowRecord::pluck('src_ip')->all());
    }

    public function test_a_failed_store_puts_the_drained_lines_back_then_gives_up(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'flows');
        $lines = [json_encode($this->flow(['src_addr' => '10.24.10.1'])), json_encode($this->flow(['src_addr' => '10.24.10.2']))];
        file_put_contents($file, implode("\n", $lines)."\n");

        $failing = new class(new FlowClassifier) extends FlowIngestor
        {
            public function ingest(array $lines): int
            {
                throw new \RuntimeException('database is away');
            }
        };
        $command = app(IngestFlows::class);

        try {
            for ($pass = 1; $pass <= 3; $pass++) {
                try {
                    $command->pass($file, $failing);
                    $this->fail('the store error must reach the poll loop');
                } catch (\RuntimeException) {
                }
                $this->assertSame($lines, file($file, FILE_IGNORE_NEW_LINES), "pass {$pass} keeps the lines");
            }

            // Stored on the next good pass, nothing twice.
            $command->pass($file, new FlowIngestor(new FlowClassifier));
            $this->assertSame(2, FlowRecord::count());
            $this->assertSame('', file_get_contents($file));

            // A batch that never stores is dropped after the limit, not kept forever.
            file_put_contents($file, implode("\n", $lines)."\n");
            for ($pass = 1; $pass <= 4; $pass++) {
                try {
                    $command->pass($file, $failing);
                } catch (\RuntimeException) {
                }
            }
            $this->assertSame('', file_get_contents($file));
        } finally {
            @unlink($file);
        }
    }
}
