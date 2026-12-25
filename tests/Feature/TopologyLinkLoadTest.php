<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\LldpNeighbor;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A link on the map reports the load of ITS port.
 *
 * The map used to colour and label a link with the busiest port of the devices at
 * its ends, which is some other port's traffic. Each LLDP link now carries the port
 * at each end and a reading taken from one of those two ports. Where neither can be
 * read the link says so and carries no numbers.
 */
class TopologyLinkLoadTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private Device $core;

    private Device $access;

    protected function setUp(): void
    {
        parent::setUp();

        $this->site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $this->site->id, 'role' => 'edgeconnect', 'name' => 'ec']);
        $this->core = Device::factory()->create(['site_id' => $this->site->id, 'role' => 'switch', 'name' => 'core']);
        $this->access = Device::factory()->create(['site_id' => $this->site->id, 'role' => 'switch', 'name' => 'access']);

        LldpNeighbor::create(['device_id' => $edge->id, 'local_port' => 'lan0', 'remote_sysname' => 'core', 'remote_port' => 'ge-0/0/47', 'neighbor_type' => 'switch', 'remote_device_id' => $this->core->id, 'last_seen_at' => now()]);
        LldpNeighbor::create(['device_id' => $this->core->id, 'local_port' => 'xe-0/1/0.0', 'remote_sysname' => 'access', 'remote_port' => 'xe-0/1/3', 'neighbor_type' => 'switch', 'remote_device_id' => $this->access->id, 'last_seen_at' => now()]);
    }

    private function port(Device $d, string $name, array $attrs = []): DeviceInterface
    {
        return DeviceInterface::factory()->create(array_merge([
            'device_id' => $d->id, 'if_name' => $name, 'if_canonical_name' => $name, 'status' => 'up', 'admin_status' => 'up',
            'speed_bps' => 10_000_000_000, 'in_util_pct' => 0, 'out_util_pct' => 0, 'last_polled_at' => now(),
        ], $attrs));
    }

    private function link(): array
    {
        $edges = $this->actingAs(User::factory()->create(['role' => 'viewer']))
            ->getJson("/api/sites/{$this->site->id}/topology")->assertOk()->json('edges');

        return collect($edges)->firstOrFail(fn ($e) => ($e['from_port'] ?? null) === 'xe-0/1/0.0' || ($e['to_port'] ?? null) === 'xe-0/1/0.0');
    }

    public function test_a_link_names_the_port_at_each_end_and_reads_its_own_load(): void
    {
        // LLDP reports the logical unit; the interface table stores the port without it.
        $this->port($this->core, 'xe-0/1/0', ['in_util_pct' => 24, 'out_util_pct' => 12.4]);
        // A busier port on the same switch must not be mistaken for this link.
        $this->port($this->core, 'ge-0/0/1', ['in_util_pct' => 91, 'out_util_pct' => 90]);

        $e = $this->link();

        $this->assertSame(['xe-0/1/0.0', 'xe-0/1/3'], [$e['from_port'], $e['to_port']]);
        $this->assertTrue($e['link']['measured']);
        $this->assertSame('xe-0/1/0', $e['link']['if_name']);
        $this->assertEquals(24.0, $e['link']['in_util_pct']);
        $this->assertSame(2_400_000_000, $e['link']['in_bps']);
        $this->assertSame(1_240_000_000, $e['link']['out_bps']);
    }

    public function test_the_far_end_is_read_when_the_near_end_has_no_port_record(): void
    {
        $this->port($this->access, 'xe-0/1/3', ['in_util_pct' => 7, 'out_util_pct' => 3]);

        $e = $this->link();

        $this->assertTrue($e['link']['measured']);
        $this->assertSame('xe-0/1/3', $e['link']['if_name']);
    }

    public function test_a_link_with_no_port_record_or_a_stale_one_carries_no_numbers(): void
    {
        $none = $this->link();
        $this->assertFalse($none['link']['measured']);
        $this->assertNull($none['link']['in_util_pct']);
        $this->assertStringContainsString('neither end reports a port', $none['link']['why']);

        $this->port($this->core, 'xe-0/1/0', ['in_util_pct' => 55, 'last_polled_at' => now()->subHours(3)]);
        $stale = $this->link();
        $this->assertFalse($stale['link']['measured']);
        $this->assertNull($stale['link']['in_bps']);
        $this->assertStringContainsString('not been polled recently', $stale['link']['why']);
    }
}
