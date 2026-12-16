<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceNextHop;
use App\Models\IncidentTicket;
use App\Models\Site;
use App\Models\User;
use App\Services\AlarmGroupingService;
use App\Services\IncidentTicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * PROD 2026-12-03, #207 St Cloud FL: one Lumen outage raised three device alarms
 * (next-hop MSTK00071790, IP-SLA 791, tunnels 793). The dashboard showed the circuit
 * with only the ISP ticket, and the NOC had to search the Alarms page for an MSTK to
 * quote. One outage must carry ONE master ticket, the earliest, with the others as
 * its children, on one row.
 */
class IncidentMasterTicketTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private Device $dev;

    private Circuit $lumen;

    private function seed207(): void
    {
        $this->site = Site::factory()->create(['name' => '#207 St Cloud FL']);
        $this->dev = Device::factory()->create(['site_id' => $this->site->id, 'role' => 'edgeconnect', 'name' => 'SC207-ECB01']);
        $this->lumen = Circuit::factory()->create([
            'site_id' => $this->site->id, 'isp_name' => 'Lumen', 'circuit_id' => '448927876', 'wan_interface' => 'wan1',
            'gateway_ip' => '4.28.162.85', 'monitored_ip' => '4.28.162.85', 'status' => 'down', 'monitoring_enabled' => true,
        ]);
        DeviceNextHop::create(['device_id' => $this->dev->id, 'ip_address' => '4.28.162.85', 'interface' => 'wan1']);

        $t0 = now()->subHours(16);
        $this->alarm('ec:196625:gw:4.28.162.85', 'Next-hop unreachable — gw:4.28.162.85', 'critical', 'MSTK00071790', $t0);
        $this->alarm('ec:262189:Ping for sp-ipsla on Port wan1 tunnel N/A label DIA1', 'An IP SLA monitor is in the Down state — Ping for sp-ipsla on Port wan1 tunnel N/A label DIA1', 'warning', 'MSTK00071791', $t0);
        $this->alarm('ec:65537:Tunnel', 'Many tunnels to remote sites are down', 'warning', 'MSTK00071793', $t0->copy()->addMinutes(2));

        CircuitAlert::factory()->create([
            'circuit_id' => $this->lumen->id, 'started_at' => $t0->copy()->addMinutes(4), 'ended_at' => null, 'ticket_number' => '35826358',
        ]);
        $this->lumen->update(['isp_ticket' => '35826358']);
    }

    private function alarm(string $id, string $desc, string $sev, string $ticket, $at): DeviceAlarm
    {
        return DeviceAlarm::factory()->create([
            'device_id' => $this->dev->id, 'alarm_id' => $id, 'description' => $desc, 'severity' => $sev,
            'ticket_number' => $ticket, 'first_seen_at' => $at, 'cleared_at' => null,
        ]);
    }

    private function grouped207(): array
    {
        return (new AlarmGroupingService)->grouped($this->site->id)[0]['groups'];
    }

    public function test_the_grouped_view_shows_one_outage_with_one_master_and_its_children(): void
    {
        $this->seed207();

        $groups = $this->grouped207();

        // The tunnels belong to the Lumen outage, not to a separate Overlay bucket.
        $this->assertCount(1, $groups);
        $g = $groups[0];
        $this->assertSame('circuit', $g['kind']);
        $this->assertCount(4, $g['alarms']);

        $this->assertSame('MSTK00071790', $g['ticket']['master_ticket']);
        $this->assertSame(['MSTK00071791', 'MSTK00071793'], $g['ticket']['child_tickets']);
        $this->assertSame('35826358', $g['ticket']['isp_ticket']);   // ISP ticket untouched

        foreach ($g['alarms'] as $row) {
            if (str_starts_with($row['key'], 'da-')) {
                $this->assertSame('MSTK00071790', $row['master_ticket_number']);
            }
        }
        $this->assertSame(3, DeviceAlarm::where('master_ticket_number', 'MSTK00071790')->count());
        $this->assertSame(1, IncidentTicket::whereNotNull('open_circuit_id')->count());
    }

    public function test_the_dashboard_lists_the_outage_as_one_row_carrying_the_master(): void
    {
        $this->seed207();
        Cache::flush();

        $alerts = collect($this->actingAs(User::factory()->create())->getJson('/api/dashboard')->assertOk()->json('alerts'))
            ->where('site_id', $this->site->id)->values();

        $this->assertCount(1, $alerts, 'circuit row and overlay row must merge: '.json_encode($alerts->pluck('key')));
        $row = $alerts[0];
        $this->assertSame("incident-circuit-{$this->lumen->id}", $row['key']);
        $this->assertSame('MSTK00071790', $row['master_ticket']);
        $this->assertSame(['MSTK00071791', 'MSTK00071793'], $row['child_tickets']);
        $this->assertSame('35826358', $row['isp_ticket']);
        $this->assertSame(4, $row['member_count']);
        $this->assertContains('circuit', array_column($row['members'], 'type'));
    }

    /**
     * PROD #207 later on 2026-12-03: the appliance and the switch went unreachable, so
     * the dashboard folded the Lumen outage into a site-outage row. That row is the one
     * the NOC reads, and it must still carry the outage's master ticket.
     */
    public function test_a_site_outage_row_carries_the_master_of_the_circuit_outage_inside_it(): void
    {
        $this->seed207();
        $t = now()->subMinutes(20);
        $this->alarm(DeviceAlarm::UNREACHABLE, 'Device unreachable', 'critical', 'MSTK00071950', $t);
        $sw = Device::factory()->create(['site_id' => $this->site->id, 'role' => 'switch', 'name' => 'FL0093-SC207SWA001']);
        DeviceAlarm::factory()->create(['device_id' => $sw->id, 'alarm_id' => DeviceAlarm::UNREACHABLE, 'description' => 'Device unreachable',
            'severity' => 'critical', 'ticket_number' => 'MSTK00071958', 'first_seen_at' => $t, 'cleared_at' => null]);
        Cache::flush();

        $rows = collect($this->actingAs(User::factory()->create())->getJson('/api/dashboard')->assertOk()->json('alerts'))
            ->where('site_id', $this->site->id)->values();

        $site = $rows->firstWhere('is_site_outage', true);
        $this->assertNotNull($site, 'expected a site outage: '.json_encode($rows->pluck('key')));
        $this->assertSame('MSTK00071790', $site['master_ticket']);
        $this->assertContains('MSTK00071791', $site['child_tickets']);
        $nested = collect($site['members'])->firstWhere('key', "incident-circuit-{$this->lumen->id}");
        $this->assertSame('MSTK00071790', $nested['master_ticket']);
    }

    public function test_the_master_number_survives_its_own_alarm_clearing_first(): void
    {
        $this->seed207();
        $this->grouped207();

        DeviceAlarm::where('ticket_number', 'MSTK00071790')->update(['cleared_at' => now()]);

        $g = $this->grouped207()[0];
        $this->assertSame('MSTK00071790', $g['ticket']['master_ticket'], 'the number given to the ISP must not change mid-outage');
        $this->assertSame(['MSTK00071791', 'MSTK00071793'], $g['ticket']['child_tickets']);
    }

    public function test_the_incident_closes_when_the_outage_ends_and_the_next_one_gets_its_own_master(): void
    {
        $this->seed207();
        $this->grouped207();

        DeviceAlarm::query()->update(['cleared_at' => now()]);
        CircuitAlert::query()->update(['ended_at' => now()]);
        $this->assertSame(1, (new IncidentTicketService)->sweep());
        $this->assertSame(0, IncidentTicket::whereNotNull('open_circuit_id')->count());

        // Next outage: the alarm rows reopen with fresh tickets.
        foreach (DeviceAlarm::orderBy('id')->get() as $i => $a) {
            $a->update(['ticket_number' => 'MSTK0008000'.$i, 'cleared_at' => null, 'first_seen_at' => now()->addSeconds($i)]);
            $this->assertNull($a->fresh()->master_ticket_number, 'a reopened alarm must drop the old master');
        }
        CircuitAlert::factory()->create(['circuit_id' => $this->lumen->id, 'started_at' => now(), 'ended_at' => null]);

        $this->assertSame('MSTK00080000', $this->grouped207()[0]['ticket']['master_ticket']);
    }

    public function test_tunnels_stay_in_the_overlay_bucket_when_two_circuits_are_down_on_the_appliance(): void
    {
        $this->seed207();
        $att = Circuit::factory()->create([
            'site_id' => $this->site->id, 'isp_name' => 'AT&T', 'wan_interface' => 'wan0',
            'gateway_ip' => '23.1.1.1', 'status' => 'down', 'monitoring_enabled' => true,
        ]);
        DeviceNextHop::create(['device_id' => $this->dev->id, 'ip_address' => '23.1.1.1', 'interface' => 'wan0']);
        $this->alarm('ec:196625:gw:23.1.1.1', 'Next-hop unreachable — gw:23.1.1.1', 'critical', 'MSTK00071800', now()->subHour());
        CircuitAlert::factory()->create(['circuit_id' => $att->id, 'started_at' => now()->subHour(), 'ended_at' => null]);

        $bucket = collect($this->grouped207())->firstWhere('kind', 'site');
        $this->assertNotNull($bucket, 'with two failed WANs the tunnels cannot be pinned on one');
        $this->assertSame('MSTK00071793', $bucket['alarms'][0]['ticket_number']);
    }

    public function test_concurrent_builds_share_one_open_master(): void
    {
        $this->seed207();
        $svc = new IncidentTicketService;
        $alarms = DeviceAlarm::all()->map(fn ($a) => ['id' => $a->id, 'ticket_number' => $a->ticket_number, 'first_seen_at' => $a->first_seen_at]);

        $a = $svc->forCircuit($this->lumen->id, $alarms);
        $b = $svc->forCircuit($this->lumen->id, $alarms->reverse());

        $this->assertSame($a['master'], $b['master']);
        $this->assertSame(1, IncidentTicket::count());
    }

    public function test_searching_the_master_ticket_finds_the_whole_outage(): void
    {
        $this->seed207();
        $this->grouped207();
        $user = User::factory()->create();

        $hits = collect($this->actingAs($user)->getJson('/api/search?q=MSTK00071790')->assertOk()->json())
            ->where('type', 'alarm')->pluck('label')->sort()->values()->all();
        $this->assertSame(['MSTK00071790', 'MSTK00071791', 'MSTK00071793'], $hits);

        $child = collect($this->actingAs($user)->getJson('/api/search?q=MSTK00071793')->json())->firstWhere('label', 'MSTK00071793');
        $this->assertStringContainsString('child of MSTK00071790', $child['sub']);

        $log = $this->actingAs($user)->getJson('/api/alarms/log?q=MSTK00071790')->assertOk()->json('alarms');
        $this->assertCount(3, $log);
    }
}
