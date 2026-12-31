<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceInterface;
use App\Models\DevicePoeGroup;
use App\Models\DevicePoePort;
use App\Models\Site;
use App\Models\User;
use App\Services\PoeWatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A port with power fed into it (an injector cabled backwards) kills the PoE
 * controller over days. The switch says so itself, and names the port; this is
 * about hearing it before the controller dies.
 */
class PoeWatchTest extends TestCase
{
    use RefreshDatabase;

    private const UPTIME = '.1.3.6.1.2.1.1.3.0';

    private const POWER = '.1.3.6.1.2.1.105.1.3.1.1.2';

    private const STATUS = '.1.3.6.1.2.1.105.1.3.1.1.3';

    private const DRAW = '.1.3.6.1.2.1.105.1.3.1.1.4';

    private const ADMIN = '.1.3.6.1.2.1.105.1.1.1.3';

    private const DETECTION = '.1.3.6.1.2.1.105.1.1.1.6';

    private const PD_CLASS = '.1.3.6.1.2.1.105.1.1.1.10';

    private function switch(): Device
    {
        $device = Device::factory()->create([
            'site_id' => Site::factory()->create()->id, 'name' => 'XX0001-SC900SWA001',
            'vendor' => 'juniper', 'role' => 'switch', 'status' => 'active',
        ]);
        foreach ([0, 1, 2, 3] as $n) {
            DeviceInterface::create(['device_id' => $device->id, 'if_index' => 500 + $n, 'if_name' => "ge-0/0/{$n}", 'status' => 'up']);
        }

        return $device;
    }

    /** @param  array<int, int>  $ports  port index => detection status */
    private function snmp(array $ports, int $draw, int $status = 1): array
    {
        $col = fn (string $oid, array $values) => implode("\n", array_map(
            fn ($k, $v) => 'SNMPv2-SMI::mib-2'.substr($oid, strlen('.1.3.6.1.2.1')).".1.{$k} = INTEGER: {$v}", array_keys($values), $values));

        return [
            self::UPTIME => 'DISMAN-EVENT-MIB::sysUpTimeInstance = Timeticks: (100) 0:00:01.00',
            self::POWER => 'SNMPv2-SMI::mib-2.105.1.3.1.1.2.1 = Gauge32: 740',
            self::STATUS => "SNMPv2-SMI::mib-2.105.1.3.1.1.3.1 = INTEGER: {$status}",
            self::DRAW => "SNMPv2-SMI::mib-2.105.1.3.1.1.4.1 = Gauge32: {$draw}",
            self::DETECTION => $col(self::DETECTION, $ports),
            self::ADMIN => $col(self::ADMIN, array_map(fn () => 1, $ports)),
            self::PD_CLASS => $col(self::PD_CLASS, array_map(fn () => 4, $ports)),
        ];
    }

    /** @param  array<string, string>  $snmp */
    private function watch(array $snmp = [], string $alarms = ''): PoeWatch
    {
        return new PoeWatch(
            fn (Device $d, string $oid): string => $snmp[$oid] ?? '',
            fn (Device $d, array $commands): array => [PoeWatch::COMMAND => $alarms],
        );
    }

    private const INJECTION = "1 alarms currently active\nAlarm time               Class  Description\n2026-12-28 08:37:34 EST  Minor  PoE voltage injection in Interface ge-0/0/0\n";

    public function test_the_switchs_own_injection_alarm_names_the_port(): void
    {
        $device = $this->switch();

        $this->watch(alarms: self::INJECTION)->pollChassisAlarms($device);

        $alarm = DeviceAlarm::where('device_id', $device->id)->sole();
        $this->assertSame('poe:alarm:inject:ge-0/0/0', $alarm->alarm_id);
        $this->assertSame('critical', $alarm->severity);
        $this->assertStringContainsString('ge-0/0/0', $alarm->description);
        $this->assertNull($alarm->cleared_at);
    }

    public function test_the_alarm_clears_when_the_switch_stops_raising_it_and_not_on_a_failed_read(): void
    {
        $device = $this->switch();
        $this->watch(alarms: self::INJECTION)->pollChassisAlarms($device);

        // A login that failed, or an answer that is not the alarm list, proves nothing.
        $this->watch(alarms: '')->pollChassisAlarms($device);
        $this->watch(alarms: "error: syntax error\n")->pollChassisAlarms($device);
        $this->assertNull(DeviceAlarm::where('device_id', $device->id)->sole()->cleared_at);

        $this->watch(alarms: "No alarms currently active\n")->pollChassisAlarms($device);
        $this->assertNotNull(DeviceAlarm::where('device_id', $device->id)->sole()->cleared_at);
    }

    public function test_alarms_that_are_not_about_poe_are_left_to_others(): void
    {
        $device = $this->switch();

        $this->watch(alarms: "2 alarms currently active\n2026-12-28 08:00:00 EST  Major  PEM 1 Not Powered\n2026-12-28 08:00:00 EST  Minor  PoE: Failed to read voltage measurements\n")
            ->pollChassisAlarms($device);

        $alarm = DeviceAlarm::where('device_id', $device->id)->sole();
        $this->assertStringStartsWith('poe:alarm:', $alarm->alarm_id);
        $this->assertSame('warning', $alarm->severity);
        $this->assertStringContainsString('Failed to read voltage', $alarm->description);
    }

    public function test_ports_and_budget_are_stored_with_interface_names(): void
    {
        $device = $this->switch();

        // The table counts ports from 1 here: port 1 is ge-0/0/0.
        $this->watch($this->snmp([1 => 3, 2 => 2, 3 => 3, 4 => 4], 31))->pollSnmp($device);

        $group = DevicePoeGroup::where('device_id', $device->id)->sole();
        $this->assertSame([740, 31, 2], [$group->power_w, $group->consumption_w, $group->delivering_ports]);
        $this->assertSame('ge-0/0/0', DevicePoePort::where('device_id', $device->id)->where('port_index', 1)->value('interface_name'));
        $this->assertSame('ge-0/0/3', DevicePoePort::where('device_id', $device->id)->where('port_index', 4)->value('interface_name'));
        $this->assertSame(3, DevicePoePort::where('device_id', $device->id)->where('port_index', 1)->value('power_class'));
        $this->assertSame(0, DeviceAlarm::count());
    }

    public function test_a_table_that_counts_from_zero_maps_the_same_ports(): void
    {
        $device = $this->switch();

        $this->watch($this->snmp([0 => 3, 1 => 2], 7))->pollSnmp($device);

        $this->assertSame('ge-0/0/0', DevicePoePort::where('device_id', $device->id)->where('port_index', 0)->value('interface_name'));
    }

    public function test_a_controller_that_powered_devices_and_now_powers_none_is_an_alarm(): void
    {
        $device = $this->switch();
        $this->watch($this->snmp([1 => 3, 2 => 3, 3 => 3, 4 => 2], 40))->pollSnmp($device);

        // One empty poll can be a reboot.
        $this->watch($this->snmp([1 => 2, 2 => 2, 3 => 2, 4 => 2], 0))->pollSnmp($device);
        $this->assertSame(0, DeviceAlarm::count());

        $this->watch($this->snmp([1 => 2, 2 => 2, 3 => 2, 4 => 2], 0))->pollSnmp($device);
        $alarm = DeviceAlarm::where('device_id', $device->id)->sole();
        $this->assertSame('poe:dead:1', $alarm->alarm_id);
        $this->assertSame('critical', $alarm->severity);
        $this->assertStringContainsString('was powering 3 ports', $alarm->description);

        // Power comes back: the alarm clears.
        $this->watch($this->snmp([1 => 3, 2 => 3, 3 => 2, 4 => 2], 22))->pollSnmp($device);
        $this->assertNotNull($alarm->fresh()->cleared_at);
    }

    public function test_a_switch_that_never_powered_anything_is_not_called_dead(): void
    {
        $device = $this->switch();
        foreach ([1, 2, 3] as $_) {
            $this->watch($this->snmp([1 => 2, 2 => 2], 0))->pollSnmp($device);
        }

        $this->assertSame(0, DeviceAlarm::count());
    }

    public function test_devices_asking_for_power_and_getting_none_is_an_alarm_without_any_history(): void
    {
        $device = $this->switch();
        // Two phones are known on this switch, ports read "other fault" (6), nothing is delivering.
        foreach (['ge-0/0/1', 'ge-0/0/2'] as $port) {
            \App\Models\LldpNeighbor::create(['device_id' => $device->id, 'local_port' => $port, 'remote_sysname' => 'PHONE', 'remote_port' => 'LAN', 'neighbor_type' => 'phone', 'last_seen_at' => now()]);
        }
        $this->watch($this->snmp([1 => 1, 2 => 6, 3 => 6, 4 => 2], 0))->pollSnmp($device);
        $this->assertSame(0, DeviceAlarm::count());

        $this->watch($this->snmp([1 => 1, 2 => 6, 3 => 6, 4 => 2], 0))->pollSnmp($device);

        $text = DeviceAlarm::where('device_id', $device->id)->sole()->description;
        $this->assertStringContainsString('2 access points or phones are known on this switch and none is powered by it', $text);
        $this->assertStringNotContainsString('asking for power', $text);
    }

    public function test_fault_states_alone_do_not_call_a_switch_dead(): void
    {
        $device = $this->switch();
        // Two printers and nothing that needs power: same port states, no alarm.
        foreach ([1, 2, 3] as $_) {
            $this->watch($this->snmp([1 => 1, 2 => 6, 3 => 6, 4 => 2], 0))->pollSnmp($device);
        }

        $this->assertSame(0, DeviceAlarm::count());
    }

    public function test_one_refused_port_on_a_switch_that_powers_others_is_not_an_alarm(): void
    {
        $device = $this->switch();
        foreach ([1, 2, 3] as $_) {
            $this->watch($this->snmp([1 => 3, 2 => 6, 3 => 6, 4 => 2], 15))->pollSnmp($device);
        }

        $this->assertSame(0, DeviceAlarm::count());
    }

    public function test_a_controller_the_switch_calls_faulty_is_an_alarm_at_once(): void
    {
        $device = $this->switch();

        $this->watch($this->snmp([1 => 2, 2 => 2], 0, status: 3))->pollSnmp($device);

        $this->assertStringContainsString('faulty', DeviceAlarm::where('device_id', $device->id)->sole()->description);
    }

    public function test_a_switch_that_does_not_answer_changes_nothing(): void
    {
        $device = $this->switch();
        $this->watch($this->snmp([1 => 3, 2 => 3], 20))->pollSnmp($device);

        $this->watch([])->pollSnmp($device);

        $this->assertSame(2, DevicePoeGroup::where('device_id', $device->id)->sole()->delivering_ports);
        $this->assertSame(2, DevicePoePort::where('device_id', $device->id)->count());
    }

    public function test_the_device_page_reads_the_poe_state(): void
    {
        $device = $this->switch();
        $this->watch($this->snmp([1 => 3, 2 => 2, 3 => 4], 12))->pollSnmp($device);

        $this->actingAs(User::factory()->create(['role' => 'viewer']))
            ->getJson("/api/devices/{$device->id}/poe")
            ->assertOk()
            ->assertJsonPath('groups.0.consumption_w', 12)
            ->assertJsonPath('groups.0.status', 'on')
            ->assertJsonPath('counts.searching', 1)
            ->assertJsonCount(1, 'ports')
            ->assertJsonCount(1, 'findings');
    }

    public function test_each_port_is_said_at_the_grade_its_evidence_supports(): void
    {
        $device = $this->switch();
        // ge-0/0/1: LLDP names an access point, linked, and the switch is not powering it.
        \App\Models\LldpNeighbor::create(['device_id' => $device->id, 'local_port' => 'ge-0/0/1', 'remote_sysname' => 'XX0001-SC900-AP1', 'remote_port' => 'ETH0', 'neighbor_type' => 'ap', 'last_seen_at' => now()]);
        // ge-0/0/2: faces another managed switch.
        $other = Device::factory()->create(['site_id' => $device->site_id, 'name' => 'XX0001-SC900SWA002', 'vendor' => 'juniper', 'role' => 'switch']);
        \App\Models\LldpNeighbor::create(['device_id' => $device->id, 'local_port' => 'ge-0/0/2', 'remote_sysname' => $other->name, 'remote_port' => 'ge-0/0/47', 'neighbor_type' => 'switch', 'remote_device_id' => $other->id, 'last_seen_at' => now()]);
        DeviceInterface::where('device_id', $device->id)->where('if_name', 'ge-0/0/3')->update(['status' => 'down']);

        $this->watch($this->snmp([1 => 3, 2 => 6, 3 => 6, 4 => 6], 9))->pollSnmp($device);

        $res = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk();
        $res->assertJsonPath('counts.devices', 1)->assertJsonPath('counts.external', 1)->assertJsonPath('counts.critical', 0)
            ->assertJsonPath('devices.0.worst', 'two_sources')
            ->assertJsonPath('devices.0.findings.0.neighbour', $other->name)
            ->assertJsonPath('devices.0.findings.1.kind', 'external_power')
            ->assertJsonPath('devices.0.findings.1.grade', 'measured')
            ->assertJsonPath('devices.0.findings.1.neighbour', 'XX0001-SC900-AP1')
            ->assertJsonPath('devices.0.findings.2.kind', 'port_fault');
        $text = $res->json('devices.0.findings.1.text');
        $this->assertStringContainsString('Which one is not known from here', $text);
        $this->assertStringContainsString('does not say a device was ever connected', $res->json('devices.0.findings.2.text'));
    }

    public function test_a_printer_on_a_faulted_port_is_not_called_externally_powered(): void
    {
        $device = $this->switch();
        // Linked, fault state, and LLDP names no access point or phone: a printer reads this way.
        $this->watch($this->snmp([1 => 3, 2 => 6, 3 => 2, 4 => 2], 9))->pollSnmp($device);

        $res = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk();
        $res->assertJsonPath('counts.external', 0)->assertJsonPath('devices.0.worst', 'port_fault')
            ->assertJsonPath('devices.0.findings.0.grade', 'status');
        $this->assertStringContainsString('not a sign of an injector', $res->json('devices.0.findings.0.text'));
    }

    public function test_an_access_point_on_a_port_that_is_only_searching_is_still_found(): void
    {
        $device = $this->switch();
        // An injector that isolates the switch side leaves the port "searching" (2), not in fault.
        \App\Models\LldpNeighbor::create(['device_id' => $device->id, 'local_port' => 'ge-0/0/1', 'remote_sysname' => 'XX0001-SC900-AP1', 'remote_port' => 'ETH0', 'neighbor_type' => 'ap', 'last_seen_at' => now()]);
        $this->watch($this->snmp([1 => 3, 2 => 2, 3 => 2, 4 => 2], 9))->pollSnmp($device);

        $res = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk();
        $res->assertJsonPath('devices.0.findings.0.kind', 'external_power')->assertJsonPath('devices.0.findings.0.port', 'ge-0/0/1');
        $this->assertStringContainsString('port PoE state: searching', $res->json('devices.0.findings.0.text'));
    }

    public function test_an_access_point_the_switch_powers_is_not_a_finding(): void
    {
        $device = $this->switch();
        \App\Models\LldpNeighbor::create(['device_id' => $device->id, 'local_port' => 'ge-0/0/1', 'remote_sysname' => 'XX0001-SC900-AP1', 'remote_port' => 'ETH0', 'neighbor_type' => 'ap', 'last_seen_at' => now()]);
        $this->watch($this->snmp([1 => 3, 2 => 3, 3 => 2, 4 => 2], 20))->pollSnmp($device);

        $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk()->assertJsonPath('counts.devices', 0);
    }

    public function test_no_port_is_named_when_powered_ports_read_as_unlinked(): void
    {
        $device = $this->switch();
        // The switch powers three ports, and all three read as link down: the numbering is off.
        DeviceInterface::where('device_id', $device->id)->whereIn('if_name', ['ge-0/0/0', 'ge-0/0/1', 'ge-0/0/2'])->update(['status' => 'down']);
        $this->watch($this->snmp([1 => 3, 2 => 3, 3 => 3, 4 => 6], 30))->pollSnmp($device);

        $res = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk();
        $res->assertJsonPath('devices.0.findings.0.port', null)->assertJsonCount(1, 'devices.0.findings');
        $this->assertStringContainsString('none is named', $res->json('devices.0.findings.0.text'));
    }

    public function test_refresh_reads_the_switch_again_and_answers_with_the_new_state(): void
    {
        $device = $this->switch();
        $this->watch($this->snmp([1 => 3, 2 => 6, 3 => 2], 9))->pollSnmp($device);
        $this->travel(5)->minutes();
        // PoE was switched off on the faulted port.
        $this->app->bind(PoeWatch::class, fn () => $this->watch($this->snmp([1 => 3, 2 => 1, 3 => 2], 9)));

        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))->postJson("/api/devices/{$device->id}/poe/refresh")
            ->assertOk()->assertJsonCount(0, 'findings')->assertJsonPath('counts.disabled', 1);
        $this->actingAs(User::factory()->create(['role' => 'viewer']))->postJson("/api/devices/{$device->id}/poe/refresh")->assertForbidden();
    }

    public function test_refresh_says_so_when_the_switch_does_not_answer(): void
    {
        $device = $this->switch();
        $this->watch($this->snmp([1 => 3, 2 => 6], 9))->pollSnmp($device);
        $this->travel(5)->minutes();
        $this->app->bind(PoeWatch::class, fn () => $this->watch());

        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/devices/{$device->id}/poe/refresh")->assertStatus(504);
        $this->assertSame(1, DevicePoePort::where('device_id', $device->id)->where('detection', 6)->count());
    }

    public function test_an_open_injection_alarm_leads_the_fleet_list(): void
    {
        $device = $this->switch();
        $this->watch(alarms: self::INJECTION)->pollChassisAlarms($device);

        $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk()
            ->assertJsonPath('counts.injection', 1)->assertJsonPath('counts.critical', 1)
            ->assertJsonPath('devices.0.findings.0.kind', 'injection')
            ->assertJsonPath('devices.0.findings.0.port', 'ge-0/0/0');
    }

    private function apOnPortOne(Device $device): void
    {
        \App\Models\LldpNeighbor::create(['device_id' => $device->id, 'local_port' => 'ge-0/0/1', 'remote_sysname' => 'XX0001-SC900-AP1', 'remote_port' => 'ETH0', 'neighbor_type' => 'ap', 'last_seen_at' => now()]);
        $this->watch($this->snmp([1 => 3, 2 => 6, 3 => 2, 4 => 2], 9))->pollSnmp($device);
    }

    private function mist(array $aps): void
    {
        config(['services.mist.token' => 'test-token', 'services.mist.org_id' => '11111111-2222-3333-4444-555555555555', 'services.mist.host' => 'api.mist.com']);
        \Illuminate\Support\Facades\Http::fake(['api.mist.com/*' => \Illuminate\Support\Facades\Http::response($aps, 200)]);
        $this->assertSame(count($aps), (new \App\Services\MistApPower)->refresh());
    }

    public function test_an_access_point_on_poe_that_its_switch_port_does_not_power_is_an_injector(): void
    {
        $device = $this->switch();
        $this->apOnPortOne($device);
        $this->mist([['mac' => 'aabbccddeeff', 'name' => 'XX0001-SC900-AP1', 'power_src' => 'PoE 802.3af', 'power_constrained' => true,
            'lldp_stat' => ['system_name' => 'xx0001-sc900swa001.example.test', 'port_id' => 'ge-0/0/1', 'power_allocated' => 0, 'power_requested' => 19400]]]);

        $f = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk()->json('devices.0.findings.0');
        $this->assertSame('two_readings', $f['grade']);
        $this->assertStringContainsString('reports it runs on PoE (PoE 802.3af, with 0 W allocated', $f['text']);
        $this->assertStringContainsString('a PoE injector', $f['text']);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Token test-token') && $r->method() === 'GET');
    }

    public function test_a_reading_that_names_another_port_or_switch_adds_nothing(): void
    {
        $device = $this->switch();
        $this->apOnPortOne($device);
        $this->mist([['mac' => 'aabbccddeeff', 'name' => 'XX0001-SC900-AP1', 'power_src' => 'PoE 802.3af',
            'lldp_stat' => ['system_name' => 'XX0001-SC900SWA001', 'port_id' => 'ge-0/0/7', 'power_allocated' => 0]]]);

        $f = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk()->json('devices.0.findings.0');
        $this->assertSame('measured', $f['grade']);
        $this->assertStringContainsString('Which one is not known from here', $f['text']);
    }

    public function test_an_access_point_on_a_dc_adapter_is_not_called_an_injector(): void
    {
        $device = $this->switch();
        $this->apOnPortOne($device);
        $this->mist([['mac' => 'aabbccddeeff', 'name' => 'XX0001-SC900-AP1', 'power_src' => 'DC Input',
            'lldp_stat' => ['system_name' => 'XX0001-SC900SWA001', 'port_id' => 'ge-0/0/1']]]);

        $res = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk();
        $res->assertJsonPath('counts.external', 0);
        $this->assertStringContainsString('not a PoE injector', $res->json('devices.0.findings.0.text'));
    }

    public function test_a_failed_mist_read_keeps_the_last_readings_and_the_token_goes_to_mist_only(): void
    {
        $this->mist([['mac' => 'aabbccddeeff', 'name' => 'XX0001-SC900-AP1', 'power_src' => 'PoE 802.3af']]);
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['detail' => 'no'], 401)]);
        $this->assertNull((new \App\Services\MistApPower)->refresh());
        $this->assertSame(1, \App\Models\ApPowerReading::count());

        config(['services.mist.host' => 'api.mist.com.evil.example']);
        $this->assertFalse(\App\Services\MistApPower::configured());
    }

    public function test_a_reading_that_names_the_port_by_its_interface_index_matches(): void
    {
        $device = $this->switch();
        $this->apOnPortOne($device);
        \App\Models\DeviceInterface::where('device_id', $device->id)->where('if_name', 'ge-0/0/1')->update(['if_index' => 517]);
        $this->mist([['mac' => 'aabbccddeeff', 'name' => 'XX0001-SC900-AP1', 'power_src' => 'PoE 802.3af',
            'lldp_stat' => ['system_name' => 'XX0001-SC900SWA001.example.test', 'port_id' => '517', 'power_allocated' => 0]]]);
        $f = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/poe/issues')->assertOk()->json('devices.0.findings.0');
        $this->assertSame('two_readings', $f['grade']);

        $this->assertNull(\App\Services\MistApPower::forPort('XX0001-SC900-AP1', 'XX0001-SC900SWA001', 'ge-0/0/1', 518));
    }
}
