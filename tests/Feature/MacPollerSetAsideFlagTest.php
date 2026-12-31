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
}
