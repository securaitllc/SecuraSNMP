<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\HeaderlessPacketSighting;
use App\Models\LldpNeighbor;
use App\Models\Site;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HeaderlessPacketReportTest extends TestCase
{
    use RefreshDatabase;

    private function sighting(Device $device, string $port, int $ifIndex, string $signature, int $addresses): void
    {
        $iface = DeviceInterface::factory()->create(['device_id' => $device->id, 'if_index' => $ifIndex, 'if_name' => $port]);
        HeaderlessPacketSighting::create([
            'device_id' => $device->id, 'device_interface_id' => $iface->id, 'if_index' => $ifIndex, 'vlan' => 'PRINTERS',
            'signature' => $signature, 'addresses' => $addresses, 'polls' => 3, 'first_seen_at' => now()->subDay(), 'last_seen_at' => now(),
        ]);
    }

    public function test_the_port_with_no_switch_behind_it_is_listed_first_as_the_entry_point(): void
    {
        $hq = Site::factory()->create(['name' => '#893 HQ']);
        $other = Site::factory()->create(['name' => '#001 Other']);
        $access = Device::factory()->create(['site_id' => $hq->id, 'name' => 'HQSWA-FL2', 'role' => 'switch']);
        $core = Device::factory()->create(['site_id' => $hq->id, 'name' => 'HQSWC03', 'role' => 'switch']);
        $far = Device::factory()->create(['site_id' => $other->id, 'name' => 'OTHER-SW', 'role' => 'switch']);

        // The access switch sees many on its uplink; LLDP writes that port with a ".0" unit.
        $this->sighting($access, 'xe-0/1/1', 561, '00:00:40:11', 900);
        LldpNeighbor::create(['device_id' => $access->id, 'local_port' => 'xe-0/1/1.0', 'remote_sysname' => 'HQSWC03', 'neighbor_type' => 'switch', 'last_seen_at' => now()]);
        // The core sees a few on a port with only an endpoint on it.
        $this->sighting($core, 'xe-0/0/13', 13, '40:00:80:06', 40);
        LldpNeighbor::create(['device_id' => $core->id, 'local_port' => 'xe-0/0/13', 'remote_sysname' => '', 'neighbor_type' => 'other', 'last_seen_at' => now()]);
        $this->sighting($far, 'ae0', 700, '00:00:7F:11', 5);

        $report = (new ReportService)->generate('headerless-packets', now()->subDay(), now(), []);
        $rows = $report['rows'];

        $this->assertSame(['xe-0/0/13', 'xe-0/1/1', 'ae0'], array_column($rows, 'port'));
        $this->assertSame('No switch behind it. Packets enter here', $rows[0]['leads_to']);
        $this->assertSame("TCP, TTL 128, don't-fragment", $rows[0]['kind']);
        $this->assertSame('Uplink to HQSWC03', $rows[1]['leads_to']);
        $this->assertSame('UDP, TTL 64', $rows[1]['kind']);
        $this->assertSame('Bundled link. Far end not known', $rows[2]['leads_to']);
        $this->assertSame(['3', '3', '1'], array_slice(array_column($report['summary'], 'value'), 0, 3));

        $one = (new ReportService)->generate('headerless-packets', now()->subDay(), now(), ['site_id' => $other->id]);
        $this->assertSame(['ae0'], array_column($one['rows'], 'port'));
    }

    public function test_it_is_empty_and_harmless_when_nothing_was_seen(): void
    {
        $report = (new ReportService)->generate('headerless-packets', now()->subDay(), now(), []);

        $this->assertSame([], $report['rows']);
        $this->assertSame('0', $report['summary'][0]['value']);
        $this->assertSame('—', $report['summary'][3]['value']);
    }
}
