<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\DevicePollHealth;
use App\Models\User;
use App\Services\MacPoller;
use App\Services\PollHealthMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MacPollerSetAsideFlagTest extends TestCase
{
    use RefreshDatabase;

    /** A walker for a switch with 25 ordinary addresses on port 503, plus a flood on port 509 when asked. */
    private function walker(bool $flood): \Closure
    {
        $lines = [];
        for ($i = 1; $i <= 25; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.2.36.%d.%d.%d.%d = INTEGER: 503', $i, $i * 3, $i * 5, $i);
        }
        for ($i = 1; $flood && $i <= 30; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.2.36.170.187.204.%d = INTEGER: 509', $i);
        }

        return fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';
    }

    public function test_a_port_set_aside_is_noted_on_the_device_and_cleared_by_the_next_clean_poll(): void
    {
        $device = Device::factory()->create(['name' => 'SC900SWA001']);
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 503, 'if_name' => 'ge-0/0/3']);
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 509, 'if_name' => 'ge-0/0/9']);
        $note = fn () => DevicePollHealth::where('device_id', $device->id)->where('transport', DevicePollHealth::MAC_TABLE)->first();

        // A clean poll leaves no row behind.
        $this->assertSame(25, (new MacPoller($this->walker(false)))->poll($device));
        $this->assertNull($note());

        $this->assertSame(25, (new MacPoller($this->walker(true)))->poll($device));
        $this->assertSame('MAC table: port(s) ge-0/0/9 set aside, entries looked forged or corrupt', $note()->last_error);

        // The device record carries it for anyone who opens the device.
        $admin = User::factory()->create(['role' => 'admin']);
        $body = $this->actingAs($admin)->getJson("/api/devices/{$device->id}")->assertOk()->json();
        $health = collect($body['data']['poll_health'] ?? $body['poll_health']);
        $this->assertSame('MAC table: port(s) ge-0/0/9 set aside, entries looked forged or corrupt', $health->firstWhere('transport', 'mac-table')['last_error']);

        // It is a note, not a poller that stopped: the staleness sweep raises nothing for it.
        $this->travel(2)->days();
        $this->assertSame(0, (new PollHealthMonitor)->sweep()['opened']);

        (new MacPoller($this->walker(false)))->poll($device);
        $this->assertNull($note()->last_error);
        $this->assertSame(0, $note()->consecutive_failures);
    }

    public function test_the_note_fits_the_column_when_many_ports_are_set_aside(): void
    {
        $device = Device::factory()->create();
        PollHealthMonitor::failure($device, DevicePollHealth::MAC_TABLE, 'MAC table: port(s) '.implode(', ', array_fill(0, 60, 'ge-0/0/47')).' set aside');

        $row = DevicePollHealth::where('device_id', $device->id)->first();
        $this->assertLessThanOrEqual(255, mb_strlen($row->last_error));
        $this->assertLessThanOrEqual(DevicePollHealth::TRANSPORT_MAX, strlen(DevicePollHealth::MAC_TABLE));
    }

    public function test_a_port_that_stays_under_twenty_forged_addresses_cannot_veto_the_read(): void
    {
        $device = Device::factory()->create();
        DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => 509, 'if_name' => 'ge-0/0/9']);
        $lines = [];
        for ($i = 1; $i <= 40; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.2.36.%d.%d.%d.%d = INTEGER: 503', $i, $i * 3, $i * 5, $i);
        }
        for ($i = 1; $i <= 19; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.0.0.9.9.9.%d = INTEGER: 509', $i);
        }
        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';

        $this->assertSame(40, (new MacPoller($walker))->poll($device));
        $this->assertStringContainsString('ge-0/0/9 set aside', DevicePollHealth::where('device_id', $device->id)->value('last_error'));
    }

    public function test_a_read_rejected_whole_is_said_on_the_device(): void
    {
        $device = Device::factory()->create();
        $lines = [];
        for ($i = 1; $i <= 30; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.0.0.9.9.9.%d = INTEGER: 503', $i);
        }
        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';

        $this->assertSame(0, (new MacPoller($walker))->poll($device));
        $this->assertStringContainsString('whole read rejected', DevicePollHealth::where('device_id', $device->id)->value('last_error'));
    }

    public function test_a_flood_past_the_cap_does_not_push_out_addresses_already_on_record(): void
    {
        config(['monitoring.mac_max_entries_per_poll' => 30]);
        $device = Device::factory()->create();
        $real = [];
        for ($i = 1; $i <= 25; $i++) {
            $real[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.200.36.%d.%d.%d.%d = INTEGER: 503', $i, $i * 3, $i * 5, $i);
        }
        $walk = fn (array $lines) => fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';
        $this->assertSame(25, (new MacPoller($walk($real)))->poll($device));

        // 200 new addresses that sort ahead of every real one.
        $flood = [];
        for ($i = 1; $i <= 200; $i++) {
            $flood[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.2.%d.%d.%d.%d.%d = INTEGER: 5%02d', $i % 250, ($i * 7) % 250, ($i * 11) % 250, ($i * 13) % 250, $i % 250, $i % 40);
        }
        $this->travel(10)->minutes();
        (new MacPoller($walk([...$flood, ...$real])))->poll($device);

        $this->assertSame(25, \App\Models\MacAddress::where('device_id', $device->id)->where('mac', 'like', 'C8:%')->where('last_seen_at', '>=', now()->subMinute())->count());
        $this->assertStringContainsString('only 30 stored', DevicePollHealth::where('device_id', $device->id)->value('last_error'));
    }

    public function test_rows_a_flood_created_earn_no_place_and_one_port_cannot_take_every_free_slot(): void
    {
        config(['monitoring.mac_max_entries_per_poll' => 30]);
        $device = Device::factory()->create();
        $walk = fn (array $lines) => fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';
        $real = [];
        for ($i = 1; $i <= 25; $i++) {
            $real[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.200.36.%d.%d.%d.%d = INTEGER: 503', $i, $i * 3, $i * 5, $i);
        }
        (new MacPoller($walk($real)))->poll($device);

        // One port floods 200 addresses that sort ahead of everything, for two days.
        $flood = [];
        for ($i = 1; $i <= 200; $i++) {
            $flood[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.2.%d.%d.%d.%d.%d = INTEGER: 509', $i % 250, ($i * 7) % 250, ($i * 11) % 250, ($i * 13) % 250, $i % 250);
        }
        $this->travel(10)->minutes();
        (new MacPoller($walk([...$flood, ...$real])))->poll($device);
        $this->travel(2)->days();

        // Three new devices appear on another port while the flood goes on.
        $new = [];
        for ($i = 1; $i <= 3; $i++) {
            $new[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.240.77.%d.%d.%d.%d = INTEGER: 504', $i, $i * 3, $i * 5, $i);
        }
        (new MacPoller($walk([...$flood, ...$real, ...$new])))->poll($device);

        $fresh = fn (string $like) => \App\Models\MacAddress::where('device_id', $device->id)->where('mac', 'like', $like)->where('last_seen_at', '>=', now()->subMinute())->count();
        $this->assertSame(25, $fresh('C8:%'), 'the devices on record before the flood are all still stored');
        $this->assertGreaterThanOrEqual(2, $fresh('F0:4D:%'), 'new devices on another port still get in');
    }

    public function test_a_flooding_port_does_not_cost_a_small_switch_its_two_real_addresses(): void
    {
        $device = Device::factory()->create();
        $lines = [
            '.1.3.6.1.2.1.17.7.1.2.2.1.2.4.200.36.1.3.5.1 = INTEGER: 503',
            '.1.3.6.1.2.1.17.7.1.2.2.1.2.4.200.36.2.6.10.2 = INTEGER: 503',
        ];
        for ($i = 1; $i <= 30; $i++) {
            $lines[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.0.0.9.9.9.%d = INTEGER: 509', $i);
        }
        $walker = fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';

        $this->assertSame(2, (new MacPoller($walker))->poll($device));
    }

    public function test_one_short_read_does_not_reset_the_mark_a_flood_is_measured_from(): void
    {
        config(['monitoring.mac_max_entries_per_poll' => 30]);
        $device = Device::factory()->create();
        $walk = fn (array $lines) => fn (Device $d, string $oid) => str_contains($oid, '17.7.1.2.2.1.2') ? implode("\n", $lines) : '';
        $real = [];
        for ($i = 1; $i <= 25; $i++) {
            $real[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.200.36.%d.%d.%d.%d = INTEGER: 503', $i, $i * 3, $i * 5, $i);
        }
        $flood = [];
        for ($i = 1; $i <= 200; $i++) {
            $flood[] = sprintf('.1.3.6.1.2.1.17.7.1.2.2.1.2.4.2.%d.%d.%d.%d.%d = INTEGER: 509', $i % 250, ($i * 7) % 250, ($i * 11) % 250, ($i * 13) % 250, $i % 250);
        }
        (new MacPoller($walk($real)))->poll($device);
        $this->travel(10)->minutes();
        (new MacPoller($walk([...$flood, ...$real])))->poll($device);   // flood begins
        $this->travel(10)->minutes();
        (new MacPoller($walk($real)))->poll($device);                    // sender pauses for one poll
        $this->travel(10)->minutes();
        (new MacPoller($walk([...$flood, ...$real])))->poll($device);   // and resumes

        $this->assertSame(25, \App\Models\MacAddress::where('device_id', $device->id)->where('mac', 'like', 'C8:%')->where('last_seen_at', '>=', now()->subMinute())->count());
    }
}
