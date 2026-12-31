<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\NextHopAlert;
use App\Models\Site;
use App\Models\Tunnel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TopologyControllerTest extends TestCase
{
    use RefreshDatabase;

    private function ispOutageSite(): Site
    {
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'down', 'isp_name' => 'AT&T', 'circuit_id' => 'CKT-JAX-9032']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'next_hop_ip' => '99.12.40.9', 'name' => 'jax-ec01']);
        Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'down']);
        NextHopAlert::factory()->create(['device_id' => $edge->id, 'ended_at' => null]);
        Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'jax-sw01']);

        return $site;
    }

    public function test_a_fully_unreachable_site_shows_the_edge_and_switch_down_not_connected(): void
    {
        // #165: both the SD-WAN appliance and the switch went unreachable (device-
        // unreachable), but the appliance's last poll said tunnels up and the ISP gateway
        // still pings, so the map drew the edge "up · 15 tunnels up" and an amber switch —
        // a dead site looking connected. The unreachable appliance must read DOWN with no
        // stale tunnel claim, and a standalone unreachable switch must read DOWN.
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'isp_name' => 'Comcast', 'circuit_id' => 'CKT-165']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sc165-sdw', 'status' => 'active']);
        $switch = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'sc165-sw', 'status' => 'active']);
        Tunnel::factory()->count(3)->create(['device_id' => $edge->id, 'status' => 'up']); // stale "all up"
        // Stale next-hop, frozen "reachable" from before the appliance went dark.
        $nh = \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '173.8.45.6', 'interface' => 'wan0', 'status' => 'up']);
        foreach ([$edge, $switch] as $d) {
            DeviceAlarm::factory()->create(['device_id' => $d->id, 'alarm_id' => 'device-unreachable', 'severity' => 'critical', 'cleared_at' => null]);
        }

        $user = User::factory()->create();
        $body = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->assertOk()->json();

        $byId = collect($body['nodes'])->keyBy('id');
        $this->assertSame('down', $byId["ec-{$edge->id}"]['status'], 'unreachable appliance must read down, not up');
        $this->assertSame('appliance unreachable', $byId["ec-{$edge->id}"]['tunnels'], 'no stale tunnel count on an unreachable appliance');
        $this->assertSame('down', $byId["sw-{$switch->id}"]['status'], 'a standalone unreachable switch must read down, not warn');
        $this->assertSame('down', $byId["nh-{$nh->id}"]['status'], 'a stale next-hop on an unreachable appliance must read down, not up');

        // The overlay is drawn either as its own arc, or — where the underlay is
        // already on the map — carried by that underlay link. Either way it must not
        // read as up while the appliance is unreachable.
        $overlay = array_filter($body['edges'], fn ($e) => ($e['overlay'] ?? false) || ($e['carries_overlay'] ?? false));
        $this->assertNotEmpty($overlay);
        foreach ($overlay as $e) {
            $this->assertNotSame('up', $e['status'], 'SD-WAN overlay must not read up when the appliance is unreachable');
        }
    }

    public function test_isp_outage_correlates_to_one_incident_with_the_circuit_as_root(): void
    {
        $site = $this->ispOutageSite();
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");

        $res->assertOk();
        $res->assertJsonPath('incident.active', true);
        $res->assertJsonPath('incident.root_type', 'circuit');

        $body = $res->json();
        // Root cause is the ISP circuit; next-hop + tunnels are named symptoms.
        $this->assertStringContainsString('ISP outage', $body['incident']['summary']);
        $symptoms = implode(' ', $body['incident']['symptoms']);
        $this->assertStringContainsString('tunnels down', $symptoms);
        $this->assertStringContainsString('next-hop', $symptoms);

        // The circuit → gateway link is flagged as the root-cause edge.
        $rootEdges = array_filter($body['edges'], fn ($e) => $e['root'] ?? false);
        $this->assertCount(1, $rootEdges);

        // Node states: cloud down, next-hop down, edge degraded, switch up.
        $byType = collect($body['nodes'])->keyBy('type');
        $this->assertSame('down', $byType['cloud']['status']);
        $this->assertSame('down', $byType['nexthop']['status']);
        $this->assertSame('warn', $byType['edge']['status']);
        $this->assertSame('up', $byType['switch']['status']);
    }

    public function test_wan_nexthop_down_with_circuit_up_advises_cable_interface_then_isp_ticket(): void
    {
        // Circuit still pings up (SD-WAN failover), but a WAN next-hop is
        // unreachable — the local access link, not the appliance.
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'hub-lab-sdw']);
        \App\Models\DeviceNextHop::create([
            'device_id' => $edge->id, 'ip_address' => '71.46.241.33', 'interface' => 'wan0',
            'reachability' => 'unreachable', 'status' => 'down', 'last_checked_at' => now(),
        ]);
        NextHopAlert::factory()->create(['device_id' => $edge->id, 'ended_at' => null]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");

        $res->assertOk();
        $res->assertJsonPath('incident.active', true);
        $res->assertJsonPath('incident.root_type', 'access');
        $body = $res->json();
        $this->assertStringContainsString('WAN uplink down', $body['incident']['summary']);
        $this->assertStringContainsString('71.46.241.33', $body['incident']['summary']);
        // Action: check cable/interface first, then ISP ticket for the modem/fiber.
        $this->assertStringContainsString('cable', $body['incident']['action']);
        $this->assertStringContainsString('ISP ticket', $body['incident']['action']);
    }

    public function test_stale_ssh_nexthop_alert_clears_when_the_snmp_wan_alarm_already_recovered(): void
    {
        // A WAN went down (SNMP gw alarm + SSH next-hop alert both opened), then
        // recovered: the fast 90s SNMP loop cleared its gw alarm, but the slow SSH
        // sweep hasn't closed its NextHopAlert yet. The site must read HEALTHY —
        // the SSH straggler must not keep it critical for minutes.
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'hqlab-sdw', 'status' => 'active']);
        \App\Models\DeviceNextHop::create([
            'device_id' => $edge->id, 'ip_address' => '71.46.241.33', 'interface' => 'wan0',
            'reachability' => 'unreachable', 'status' => 'down', 'last_checked_at' => now()->subMinutes(4),
        ]);
        NextHopAlert::factory()->create(['device_id' => $edge->id, 'started_at' => now()->subMinutes(20), 'ended_at' => null]);
        // The gw SNMP alarm that co-fired, now cleared AFTER the SSH alert opened.
        DeviceAlarm::factory()->create([
            'device_id' => $edge->id, 'alarm_id' => 'ec:5:gw:71.46.241.33',
            'first_seen_at' => now()->subMinutes(20), 'cleared_at' => now()->subMinutes(2),
        ]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->assertOk();
        $res->assertJsonPath('incident.active', false);
        // The next-hop pill reads up, not down.
        $nexthop = collect($res->json('nodes'))->firstWhere('type', 'nexthop');
        $this->assertSame('up', $nexthop['status']);
    }

    public function test_one_circuit_down_with_failover_working_is_degraded_not_an_outage(): void
    {
        // 1 of 2 WAN circuits down, but the SD-WAN still has up tunnels (failover).
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'down', 'isp_name' => 'AT&T', 'circuit_id' => 'CKT-1']);
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up', 'isp_name' => 'Lumen', 'circuit_id' => 'CKT-2']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'up']);   // still passing traffic
        \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '1.1.1.1', 'interface' => 'wan0', 'reachability' => 'unreachable', 'status' => 'down', 'last_checked_at' => now()]);
        NextHopAlert::factory()->create(['device_id' => $edge->id, 'ended_at' => null]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");
        // A WAN down is CRITICAL even with failover (no redundancy left), but the
        // summary makes clear traffic still flows on the backup.
        $res->assertOk()->assertJsonPath('incident.root_type', 'degraded')->assertJsonPath('incident.severity', 'critical');
        $this->assertStringContainsString('backup WAN', $res->json('incident.summary'));
    }

    public function test_all_circuits_down_reads_as_site_isolated(): void
    {
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'down', 'isp_name' => 'AT&T', 'circuit_id' => 'C1']);
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'down', 'isp_name' => 'Lumen', 'circuit_id' => 'C2']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'down']);   // no working path
        NextHopAlert::factory()->create(['device_id' => $edge->id, 'ended_at' => null]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");
        $res->assertOk()->assertJsonPath('incident.root_type', 'circuit')->assertJsonPath('incident.severity', 'critical');
        $this->assertStringContainsString('Site isolated', $res->json('incident.summary'));
    }

    public function test_ip_sla_down_on_a_wan_is_a_degraded_incident_even_though_the_next_hop_is_reachable(): void
    {
        // wan0's gateway ARPs fine ("reachable") but the appliance's IP-SLA (ping
        // 8.8.8.8 out wan0) is DOWN — the WAN can't pass traffic. wan1 is fine, so
        // the site is degraded (running on backup), not a full outage.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sc186-sdw']);
        \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '64.203.210.1', 'interface' => 'wan0', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '4.96.80.1', 'interface' => 'wan1', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'up']); // still passing traffic on wan1
        DeviceAlarm::factory()->create([
            'device_id' => $edge->id,
            'alarm_id' => 'ec:262189:Ping for sp-ipsla.silverpeak.cloud,8.8.8.8,8.8.4.4 on Port wan0 tunnel N/A label Broadband1',
            'severity' => 'warning', 'first_seen_at' => now(),
        ]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->assertOk();
        $res->assertJsonPath('incident.active', true);
        $res->assertJsonPath('incident.root_type', 'degraded');
        $res->assertJsonPath('incident.severity', 'critical');
        $this->assertStringContainsString('WAN0', $res->json('incident.summary'));
        $this->assertStringContainsString('backup WAN', $res->json('incident.summary'));
        // Remediation must be modem-reboot-then-ISP, NOT "check the SilverPeak→modem
        // cable" — the link is up and the gateway (often at the ISP head-end) ARPs.
        $action = $res->json('incident.action');
        $this->assertStringContainsString('Reboot the cable modem', $action);
        $this->assertStringContainsString('ISP ticket', $action);
        $this->assertStringNotContainsString('WAN port', $action);
        // The wan0 next hop answers, so it reads up and says the break is beyond it.
        $nodes = collect($res->json('nodes'));
        $this->assertSame('up', $nodes->firstWhere('ip', '64.203.210.1')['status']);
        $this->assertSame('wan0 · answers, nothing passes beyond it', $nodes->firstWhere('ip', '64.203.210.1')['sub']);
        $this->assertSame('up', $res->json('incident.layers.next_hop.state'));
        $this->assertStringContainsString('WAN0: next hop 64.203.210.1 answers, but nothing passes beyond it', $res->json('incident.layers.next_hop.label'));
        $this->assertStringNotContainsString('unreachable', implode(' ', $res->json('incident.symptoms')));
        $this->assertSame('up', $nodes->firstWhere('ip', '4.96.80.1')['status']);
    }

    public function test_snmp_tunnel_alarm_surfaces_even_when_the_ssh_table_shows_all_up(): void
    {
        // SNMP is the TOP signal: a live ec:65537:Tunnel alarm means the site has a
        // tunnel problem NOW, even though the (slow, possibly hours-stale) SSH
        // per-tunnel table still shows every tunnel up. Previously this read
        // "Healthy" and hid the alarm.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        foreach (range(1, 3) as $i) {
            Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'up', 'hub' => 'HQ', 'last_checked_at' => now()->subHours(3)]);
        }
        \App\Models\DeviceAlarm::create(['device_id' => $edge->id, 'alarm_id' => 'ec:65537:Tunnel', 'severity' => 'critical', 'description' => 'tunnels down', 'first_seen_at' => now()]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");
        $res->assertOk();
        // Site flags the overlay problem from the SNMP alarm...
        $res->assertJsonPath('incident.active', true);
        $res->assertJsonPath('incident.root_type', 'edge');
        // ...and the edge node labels it honestly (SSH shows none down, so no fake
        // "1/3 down" fraction — it's the appliance's own alarm).
        $edgeNode = collect($res->json('nodes'))->firstWhere('type', 'edge');
        // The label stays short — it sits inside a node card and was being clipped.
        $this->assertSame('tunnel alarm, count not known', $edgeNode['tunnels']);
    }

    public function test_a_per_tunnel_snmp_alarm_names_the_hub_that_is_down(): void
    {
        // The per-tunnel alarm carries the peer, so the count and the hub row are both
        // knowable. Matching only the ':Tunnel' rollup missed these entirely: an
        // appliance with a live critical tunnel alarm drew an all-green hub grid and an
        // 'up' SD-WAN overlay line.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        foreach (range(1, 5) as $i) {
            Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'up', 'hub' => 'AZURE', 'last_checked_at' => now()->subHours(3)]);
        }
        \App\Models\DeviceAlarm::create([
            'device_id' => $edge->id,
            'alarm_id' => 'ec:65537:to_AZURE-PRI_Broadband1-DIA1',
            'severity' => 'critical',
            'description' => 'Tunnel state is Down — to_AZURE-PRI_Broadband1-DIA1',
            'first_seen_at' => now(),
        ]);

        $res = $this->actingAs(User::factory()->create())->getJson("/api/sites/{$site->id}/topology");
        $res->assertOk();

        $edgeNode = collect($res->json('nodes'))->firstWhere('type', 'edge');
        // AZURE-PRI rolls up to the AZURE hub row the SSH sweep built.
        // Domain fields plus provenance — not the literal array, which now also carries
        // the source and the time of the reading.
        $this->assertCount(1, $edgeNode['tunnel_hubs']);
        $this->assertSame(
            ['hub' => 'AZURE', 'total' => 5, 'down' => 1, 'measured' => true],
            array_intersect_key($edgeNode['tunnel_hubs'][0], array_flip(['hub', 'total', 'down', 'measured'])),
        );
        $this->assertSame('1/5 tunnels down', $edgeNode['tunnels']);
        // Detail is known, so there is nothing to caveat as pending refresh.
        $this->assertFalse($edgeNode['tunnels_stale']);
    }

    public function test_a_latency_breach_does_not_paint_a_hub_down(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'up', 'hub' => 'AZURE', 'last_checked_at' => now()]);
        \App\Models\DeviceAlarm::create([
            'device_id' => $edge->id,
            'alarm_id' => 'ec:327686:to_AZURE-PRI_Managment',
            'severity' => 'warning',
            'description' => 'The second-sampled average latency exceeds the threshold of 1000ms',
            'first_seen_at' => now(),
        ]);

        $res = $this->actingAs(User::factory()->create())->getJson("/api/sites/{$site->id}/topology");

        $edgeNode = collect($res->json('nodes'))->firstWhere('type', 'edge');
        // Degraded-but-up. These are open constantly; treating them as outages would
        // paint every hub red permanently.
        $this->assertCount(1, $edgeNode['tunnel_hubs']);
        $this->assertSame(
            ['hub' => 'AZURE', 'total' => 1, 'down' => 0, 'measured' => true],
            array_intersect_key($edgeNode['tunnel_hubs'][0], array_flip(['hub', 'total', 'down', 'measured'])),
        );
        $this->assertSame('1 tunnels up', $edgeNode['tunnels']);
    }

    public function test_a_down_switch_with_no_wan_fault_is_the_incident(): void
    {
        $site = Site::factory()->create();
        $sw = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'acc-sw07']);
        \App\Models\DeviceAlarm::create(['device_id' => $sw->id, 'alarm_id' => 'device-unreachable', 'severity' => 'critical', 'description' => 'down', 'first_seen_at' => now()]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");
        $res->assertOk()->assertJsonPath('incident.root_type', 'switch');
        $this->assertStringContainsString('acc-sw07', $res->json('incident.summary'));
    }

    public function test_a_wan_alarm_alone_surfaces_the_wan_uplink_as_root_not_the_overlay(): void
    {
        // wan0 shut down: the appliance raises the gateway/next-hop alarm over SNMP,
        // but the SSH next-hop poller hasn't flagged it yet. The topology must still
        // call the WAN uplink the root cause (not "overlay degraded"), and name the
        // gateway from the alarm — otherwise troubleshooting is misled to the tunnels.
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up']);
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'hq-lab-sdw']);
        \App\Models\DeviceAlarm::create([
            'device_id' => $edge->id, 'alarm_id' => 'ec:196625:gw:71.46.241.33',
            'severity' => 'critical', 'description' => 'Next-hop unreachable — gw:71.46.241.33',
            'first_seen_at' => now(),
        ]);
        // A downstream tunnel alarm exists too — it must NOT win over the WAN cause.
        \App\Models\DeviceAlarm::create([
            'device_id' => $edge->id, 'alarm_id' => 'ec:65537:Tunnel',
            'severity' => 'critical', 'description' => 'Many tunnels down', 'first_seen_at' => now(),
        ]);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");

        $res->assertOk()->assertJsonPath('incident.root_type', 'access');
        $body = $res->json();
        $this->assertStringContainsString('WAN uplink down', $body['incident']['summary']);
        $this->assertStringContainsString('71.46.241.33', $body['incident']['summary']);
    }

    public function test_ha_pair_collapses_to_one_node_and_holds_redundancy(): void
    {
        // Two firewalls in the same HA group render as ONE node; one member down
        // while its peer is up is degraded (warn), not a full outage.
        $site = Site::factory()->create();
        $active = Device::factory()->create(['site_id' => $site->id, 'role' => 'firewall', 'name' => 'CORP-FW-A', 'ha_group' => 'corp-fw', 'ha_role' => 'active', 'status' => 'active']);
        $standby = Device::factory()->create(['site_id' => $site->id, 'role' => 'firewall', 'name' => 'CORP-FW-B', 'ha_group' => 'corp-fw', 'ha_role' => 'standby', 'status' => 'inactive']);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");

        $res->assertOk();
        $fw = collect($res->json('nodes'))->where('type', 'fw');
        $this->assertCount(1, $fw, 'HA firewalls should collapse to a single node');
        $node = $fw->first();
        $this->assertTrue($node['ha']);
        $this->assertSame('warn', $node['status']); // one up, one down → redundancy holds
        $this->assertCount(2, $node['ha_members']);
        $this->assertStringContainsString('CORP-FW-A', $node['label']);
        $this->assertStringContainsString('CORP-FW-B', $node['label']);
    }

    public function test_a_switch_with_lldp_uplink_is_not_also_wired_to_the_sdwan(): void
    {
        // Multi-switch site: sw2 uplinks to sw1 per LLDP (not the SD-WAN). The
        // topology must NOT also draw an inferred edge→sw2 link.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $sw1 = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'sw1']);
        $sw2 = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'sw2']);
        // sw2 ↔ sw1 discovered via LLDP.
        \App\Models\LldpNeighbor::create(['device_id' => $sw2->id, 'local_port' => 'ge-0/0/48', 'remote_sysname' => 'sw1', 'remote_port' => 'ge-0/0/47', 'remote_device_id' => $sw1->id, 'last_seen_at' => now()]);
        $user = User::factory()->create();

        $body = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json();
        $edges = collect($body['edges']);

        $this->assertFalse(
            $edges->contains(fn ($e) => $e['from'] === "ec-{$edge->id}" && $e['to'] === "sw-{$sw2->id}"),
            'sw2 has an LLDP uplink, so it must not be inferred-wired to the SD-WAN',
        );
        // The real sw1 ↔ sw2 LLDP link is present.
        $this->assertTrue($edges->contains(fn ($e) => ($e['lldp'] ?? false)));
    }

    public function test_multi_switch_fabric_attaches_only_its_core_to_the_sdwan(): void
    {
        // #001 shape: a core switch (sw1) with three access switches chaining off
        // it via LLDP. The SD-WAN doesn't advertise LLDP, so it can't be resolved
        // from either side — but the fabric must still attach to the edge through
        // exactly ONE inferred uplink: the core (highest LLDP degree), not all four
        // switches, and not zero (a floating island).
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $core = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'SWA001']);
        $acc = collect(['SWA002', 'SWA003', 'SWA004'])->map(
            fn ($n) => Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => $n])
        );
        // Each access switch uplinks to the core via LLDP (star fabric).
        foreach ($acc as $i => $a) {
            \App\Models\LldpNeighbor::create(['device_id' => $a->id, 'local_port' => 'ge-0/0/48', 'remote_sysname' => 'SWA001', 'remote_port' => 'ge-0/0/'.$i, 'remote_device_id' => $core->id, 'last_seen_at' => now()]);
        }
        $user = User::factory()->create();

        $edges = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('edges'));

        // Exactly one SD-WAN → switch uplink, and it lands on the core.
        $uplinks = $edges->filter(fn ($e) => $e['from'] === "ec-{$edge->id}" && str_starts_with($e['to'], 'sw-'));
        $this->assertCount(1, $uplinks, 'the fabric must attach to the SD-WAN through a single uplink');
        $this->assertSame("sw-{$core->id}", $uplinks->first()['to'], 'the uplink must land on the core switch');
        // No access switch is wired directly to the SD-WAN.
        foreach ($acc as $a) {
            $this->assertFalse($edges->contains(fn ($e) => $e['from'] === "ec-{$edge->id}" && $e['to'] === "sw-{$a->id}"));
        }
    }

    public function test_analyst_can_save_and_reset_topology_positions_and_everyone_sees_them(): void
    {
        $site = Site::factory()->create();
        $sw = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch']);
        $analyst = User::factory()->create(['role' => 'analyst']);
        $viewer = User::factory()->create(['role' => 'viewer']);

        // Analyst saves an arrangement.
        $this->actingAs($analyst)->postJson("/api/sites/{$site->id}/topology/positions", [
            'positions' => ["sw-{$sw->id}" => ['x' => 420.5, 'y' => 88], 'bad key' => ['x' => 1, 'y' => 1]],
        ])->assertOk();

        // Everyone (even a viewer) gets the saved positions; the malformed key is dropped.
        $positions = $this->actingAs($viewer)->getJson("/api/sites/{$site->id}/topology")->json('positions');
        $this->assertSame(420.5, $positions["sw-{$sw->id}"]['x']);
        $this->assertArrayNotHasKey('bad key', $positions);

        // Viewer cannot save.
        $this->actingAs($viewer)->postJson("/api/sites/{$site->id}/topology/positions", [
            'positions' => ["sw-{$sw->id}" => ['x' => 1, 'y' => 2]],
        ])->assertStatus(403);

        // Reset clears them.
        $this->actingAs($analyst)->deleteJson("/api/sites/{$site->id}/topology/positions")->assertOk();
        $this->assertEmpty($this->actingAs($viewer)->getJson("/api/sites/{$site->id}/topology")->json('positions'));
    }

    public function test_switches_are_tiered_by_hop_distance_from_the_core(): void
    {
        // core (col 3) → floor switch (col 4) → access switch (col 5), so a big fabric
        // reads cores → floors → access instead of piling every switch in one column.
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $core = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'CORE']);
        $floor = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'FLOOR']);
        $access = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'ACCESS']);
        // The core is the fabric root: it uplinks to the SD-WAN (router LLDP).
        \App\Models\LldpNeighbor::create(['device_id' => $core->id, 'local_port' => 'ge-0/0/47', 'remote_sysname' => 'sdw', 'remote_port' => 'tlan0', 'neighbor_type' => 'router', 'remote_device_id' => null, 'last_seen_at' => now()]);
        // core ← floor ← access, each resolved by LLDP.
        \App\Models\LldpNeighbor::create(['device_id' => $floor->id, 'local_port' => 'xe-0/1/0', 'remote_sysname' => 'CORE', 'remote_port' => 'xe-0/0/1', 'remote_device_id' => $core->id, 'last_seen_at' => now()]);
        \App\Models\LldpNeighbor::create(['device_id' => $access->id, 'local_port' => 'ge-0/0/48', 'remote_sysname' => 'FLOOR', 'remote_port' => 'ge-0/0/1', 'remote_device_id' => $floor->id, 'last_seen_at' => now()]);
        $user = User::factory()->create();

        $nodes = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('nodes'))->keyBy('device_id');

        $this->assertSame(3, $nodes[$core->id]['col']);
        $this->assertSame(4, $nodes[$floor->id]['col']);
        $this->assertSame(5, $nodes[$access->id]['col']);
    }

    public function test_a_switch_with_no_lldp_is_not_falsely_wired_to_the_sdwan_and_firewall(): void
    {
        // HQ #893 shape: cores are LLDP-connected, but an access switch has LLDP
        // disabled (empty neighbours). It used to be treated as its own cluster core
        // and wired to BOTH the SD-WAN and the firewall — false links. It must instead
        // get a single dashed "uplink unknown" link to the real fabric core.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $fw = Device::factory()->create(['site_id' => $site->id, 'role' => 'firewall', 'name' => 'fw']);
        $core = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'CORE']);
        $orphan = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'ORPHAN']);
        // The core sees the SD-WAN router over LLDP → it's the real fabric core.
        \App\Models\LldpNeighbor::create(['device_id' => $core->id, 'local_port' => 'ge-0/0/47', 'remote_sysname' => 'sdw', 'remote_port' => 'tlan0', 'neighbor_type' => 'router', 'remote_device_id' => null, 'last_seen_at' => now()]);
        // $orphan has NO LldpNeighbor rows at all.
        $user = User::factory()->create();

        $edges = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('edges'));

        // No false SD-WAN or firewall link to the orphan.
        $this->assertFalse($edges->contains(fn ($e) => $e['from'] === "ec-{$edge->id}" && $e['to'] === "sw-{$orphan->id}"), 'orphan must not link to the SD-WAN');
        $this->assertFalse($edges->contains(fn ($e) => $e['from'] === "sw-{$orphan->id}" && $e['to'] === "fw-{$fw->id}"), 'orphan must not trunk to the firewall');
        // One dashed, uncertain uplink to the core instead.
        $uplink = $edges->first(fn ($e) => $e['from'] === "sw-{$orphan->id}" && $e['to'] === "sw-{$core->id}");
        $this->assertNotNull($uplink, 'orphan must get a dashed uplink to the fabric core');
        $this->assertTrue($uplink['dashed'] ?? false);
    }

    public function test_a_lone_switch_with_no_resolved_core_is_not_left_floating(): void
    {
        // Regression: when NO switch has a resolved uplink there's no core to anchor an
        // orphan to. The lone switch must still get an inferred edge uplink, not render
        // with zero edges (a floating, disconnected node).
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $sw = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'LONE']);
        // No LLDP at all on the switch → no resolved uplink → primaryCore stays null.
        $user = User::factory()->create();

        $edges = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('edges'));

        $touchesSwitch = $edges->contains(fn ($e) => $e['from'] === "sw-{$sw->id}" || $e['to'] === "sw-{$sw->id}");
        $this->assertTrue($touchesSwitch, 'a lone switch must not float — it falls back to an inferred uplink');
    }

    public function test_a_firewall_cabled_switch_is_not_treated_as_an_uplink_unknown_orphan(): void
    {
        // Regression: a switch whose only resolved managed LLDP neighbour is the firewall
        // has a real uplink. It must NOT also get a contradictory dashed "no LLDP" line.
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $fw = Device::factory()->create(['site_id' => $site->id, 'role' => 'firewall', 'name' => 'fw']);
        $core = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'CORE']);
        $sw = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'FWSW']);
        // Core uplinks to the SD-WAN → it's the primary core.
        \App\Models\LldpNeighbor::create(['device_id' => $core->id, 'local_port' => 'ge-0/0/47', 'remote_sysname' => 'sdw', 'remote_port' => 'tlan0', 'neighbor_type' => 'router', 'remote_device_id' => null, 'last_seen_at' => now()]);
        // FWSW's only resolved managed neighbour is the firewall.
        \App\Models\LldpNeighbor::create(['device_id' => $sw->id, 'local_port' => 'ge-0/0/1', 'remote_sysname' => 'fw', 'remote_port' => 'port5', 'remote_device_id' => $fw->id, 'last_seen_at' => now()]);
        $user = User::factory()->create();

        $edges = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('edges'));

        $dashedToCore = $edges->contains(fn ($e) => $e['from'] === "sw-{$sw->id}" && $e['to'] === "sw-{$core->id}" && ($e['dashed'] ?? false));
        $this->assertFalse($dashedToCore, 'a firewall-cabled switch is not an uplink-unknown orphan');
    }

    public function test_a_leaf_switch_with_only_endpoint_lldp_is_still_not_a_core(): void
    {
        // The real "Ross" bug: the access switch advertises LLDP to a phone/AP but its
        // uplink to a managed switch hasn't resolved. It has LLDP, so it's not "silent",
        // yet it's still a leaf — it must NOT be wired to the SD-WAN or firewall.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $fw = Device::factory()->create(['site_id' => $site->id, 'role' => 'firewall', 'name' => 'fw']);
        $core = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'CORE']);
        $ross = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'ROSS']);
        // Core is the real fabric core (SD-WAN router uplink).
        \App\Models\LldpNeighbor::create(['device_id' => $core->id, 'local_port' => 'ge-0/0/47', 'remote_sysname' => 'sdw', 'remote_port' => 'tlan0', 'neighbor_type' => 'router', 'remote_device_id' => null, 'last_seen_at' => now()]);
        // Ross only sees a phone — LLDP present, but no resolved switch/edge uplink.
        \App\Models\LldpNeighbor::create(['device_id' => $ross->id, 'local_port' => 'ge-0/0/5', 'remote_sysname' => 'Polycom-1234', 'remote_port' => 'port1', 'neighbor_type' => 'other', 'remote_device_id' => null, 'last_seen_at' => now()]);
        $user = User::factory()->create();

        $edges = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('edges'));

        $this->assertFalse($edges->contains(fn ($e) => $e['from'] === "ec-{$edge->id}" && $e['to'] === "sw-{$ross->id}"), 'a leaf must not link to the SD-WAN');
        $this->assertFalse($edges->contains(fn ($e) => $e['from'] === "sw-{$ross->id}" && $e['to'] === "fw-{$fw->id}"), 'a leaf must not trunk to the firewall');
        $this->assertTrue($edges->contains(fn ($e) => $e['from'] === "sw-{$ross->id}" && $e['to'] === "sw-{$core->id}" && ($e['dashed'] ?? false)), 'a leaf gets a dashed uplink to the core');
    }

    public function test_circuits_pair_to_the_correct_wan_next_hop_without_colliding(): void
    {
        // #001 shape: wan0 = private cable gateway (DHCP/NAT), wan1 = fiber public
        // gateway. The cable circuit's public IP never equals the private gateway,
        // so it must bind by its wan_interface; the fiber binds by monitored IP.
        // Neither may collide onto the other's next-hop.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $wan0 = \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '192.168.1.1', 'interface' => 'wan0', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        $wan1 = \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '4.42.61.237', 'interface' => 'wan1', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        $cable = Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Spectrum', 'circuit_type' => 'cable', 'wan_interface' => 'wan0', 'monitored_ip' => '131.148.59.234', 'status' => 'up']);
        $fiber = Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Lumen', 'circuit_type' => 'fiber', 'wan_interface' => null, 'monitored_ip' => '4.42.61.237', 'status' => 'up']);
        $user = User::factory()->create();

        $edges = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('edges'));
        $cableTo = $edges->firstWhere('from', "isp-{$cable->id}")['to'];
        $fiberTo = $edges->firstWhere('from', "isp-{$fiber->id}")['to'];

        $this->assertSame("nh-{$wan0->id}", $cableTo, 'cable circuit must pair to wan0 by interface');
        $this->assertSame("nh-{$wan1->id}", $fiberTo, 'fiber circuit must pair to wan1 by monitored IP');
        $this->assertNotSame($cableTo, $fiberTo, 'the two circuits must not collide on one next-hop');
    }

    public function test_a_paused_old_circuit_does_not_take_the_wan_the_live_one_runs_on(): void
    {
        // SC181: the retired Spectrum line (paused, lower id) and its replacement both
        // say wan0. The live one must own wan0; the old one must not push it to wan1.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $wan0 = \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '24.142.200.225', 'interface' => 'wan0', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '4.7.226.245', 'interface' => 'wan1', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        $old = Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Spectrum', 'wan_interface' => 'wan0', 'monitored_ip' => '74.218.166.93', 'monitoring_enabled' => false, 'status' => 'up']);
        $live = Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Spectrum', 'wan_interface' => 'wan0', 'monitored_ip' => '24.142.200.225', 'status' => 'up']);
        Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Lumen', 'wan_interface' => 'wan1', 'monitored_ip' => '4.7.226.245', 'status' => 'up']);

        $body = $this->actingAs(User::factory()->create())->getJson("/api/sites/{$site->id}/topology")->json();
        $edges = collect($body['edges']);

        $this->assertSame("nh-{$wan0->id}", $edges->firstWhere('from', "isp-{$live->id}")['to']);
        // #087 / SC181: a paused circuit is not in service, so it is not drawn at all.
        $this->assertNull(collect($body['nodes'])->firstWhere('id', "isp-{$old->id}"));
        $this->assertNull($edges->firstWhere('from', "isp-{$old->id}"));
    }

    public function test_a_circuit_without_a_definite_wan_port_is_not_guessed_onto_one(): void
    {
        // Two in-service circuits, no WAN port set, monitored IPs matching no next-hop:
        // which one is on wan0 is unknown. Neither may be drawn onto a WAN port; both
        // hang off the appliance, flagged so the operator sets the port.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        foreach (['wan0' => '10.1.1.1', 'wan1' => '10.2.2.1'] as $wan => $ip) {
            \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => $ip, 'interface' => $wan, 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        }
        $a = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => null, 'monitored_ip' => '8.8.8.8', 'status' => 'up']);
        $b = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => null, 'monitored_ip' => '8.8.4.4', 'status' => 'up']);

        $edges = collect($this->actingAs(User::factory()->create())->getJson("/api/sites/{$site->id}/topology")->json('edges'));

        foreach ([$a, $b] as $c) {
            $e = $edges->firstWhere('from', "isp-{$c->id}");
            $this->assertSame("ec-{$edge->id}", $e['to']);
            $this->assertTrue($e['wan_unknown'] ?? false);
        }
    }

    public function test_the_last_circuit_takes_the_last_next_hop_by_deduction(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '10.1.1.1', 'interface' => 'wan0', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        $wan1 = \App\Models\DeviceNextHop::create(['device_id' => $edge->id, 'ip_address' => '10.2.2.1', 'interface' => 'wan1', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => 'wan0', 'monitored_ip' => '10.1.1.1', 'status' => 'up']);
        $other = Circuit::factory()->create(['site_id' => $site->id, 'wan_interface' => null, 'monitored_ip' => '8.8.8.8', 'status' => 'up']);

        $edges = collect($this->actingAs(User::factory()->create())->getJson("/api/sites/{$site->id}/topology")->json('edges'));

        $this->assertSame("nh-{$wan1->id}", $edges->firstWhere('from', "isp-{$other->id}")['to']);
    }

    public function test_ha_sdwan_shows_next_hops_only_for_the_active_member(): void
    {
        $site = Site::factory()->create();
        $active = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'SDW1', 'ha_group' => 'cc', 'ha_role' => 'active']);
        $standby = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'SDW2', 'ha_group' => 'cc', 'ha_role' => 'standby']);
        // Even though the standby also reports an up next-hop, it stays hidden while
        // the active is carrying traffic — a passive appliance has no live gateways.
        \App\Models\DeviceNextHop::create(['device_id' => $active->id, 'ip_address' => '4.4.4.4', 'interface' => 'wan0', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        \App\Models\DeviceNextHop::create(['device_id' => $standby->id, 'ip_address' => '5.5.5.5', 'interface' => 'wan0', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        $user = User::factory()->create();

        $body = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json();
        $nh = collect($body['nodes'])->where('type', 'nexthop');

        $this->assertTrue($nh->contains(fn ($n) => ($n['device_id'] ?? null) === $active->id), 'the active member shows its next-hops');
        $this->assertFalse($nh->contains(fn ($n) => ($n['device_id'] ?? null) === $standby->id), 'the passive standby must not show next-hops');
        $this->assertSame('standby', collect($body['nodes'])->firstWhere('id', "ec-{$standby->id}")['ha_role']);
    }

    public function test_ha_sdwan_fails_over_to_the_standby_when_the_active_goes_down(): void
    {
        // The active's only next-hop is down (appliance down); the standby still has
        // an up next-hop → the standby has taken over and becomes effective-active.
        $site = Site::factory()->create();
        $active = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'SDW1', 'ha_group' => 'cc', 'ha_role' => 'active']);
        $standby = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'SDW2', 'ha_group' => 'cc', 'ha_role' => 'standby']);
        \App\Models\DeviceNextHop::create(['device_id' => $active->id, 'ip_address' => '4.4.4.4', 'interface' => 'wan0', 'reachability' => 'unreachable', 'status' => 'down', 'last_checked_at' => now()]);
        \App\Models\DeviceNextHop::create(['device_id' => $standby->id, 'ip_address' => '5.5.5.5', 'interface' => 'wan0', 'reachability' => 'reachable', 'status' => 'up', 'last_checked_at' => now()]);
        $user = User::factory()->create();

        $body = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json();
        $nh = collect($body['nodes'])->where('type', 'nexthop');

        $this->assertTrue($nh->contains(fn ($n) => ($n['device_id'] ?? null) === $standby->id), 'the standby (now effective-active) shows its next-hops');
        $this->assertFalse($nh->contains(fn ($n) => ($n['device_id'] ?? null) === $active->id), 'the down active no longer shows next-hops');
        $this->assertSame('standby', collect($body['nodes'])->firstWhere('id', "ec-{$active->id}")['ha_role']);
    }

    public function test_isp_cloud_node_carries_the_lec_details(): void
    {
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Spectrum', 'lec_name' => 'AT&T', 'lec_circuit_id' => 'LEC-8891']);
        $user = User::factory()->create();

        $cloud = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('nodes'))
            ->firstWhere('type', 'cloud');

        $this->assertSame('AT&T', $cloud['lec_name']);
        $this->assertSame('LEC-8891', $cloud['lec_circuit_id']);
    }

    public function test_an_stp_blocked_lldp_link_is_flagged(): void
    {
        // sw2 has an alternate LLDP path to sw1 that spanning tree has BLOCKED
        // (stp_state = 2). The topology must flag that edge so it can be drawn as a
        // standby link, not an active one.
        $site = Site::factory()->create();
        $sw1 = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'sw1']);
        $sw2 = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'sw2']);
        \App\Models\LldpNeighbor::create([
            'device_id' => $sw2->id, 'local_port' => 'ge-0/0/48', 'remote_sysname' => 'sw1',
            'remote_port' => 'ge-0/0/47', 'remote_device_id' => $sw1->id, 'stp_state' => 2, 'last_seen_at' => now(),
        ]);
        $user = User::factory()->create();

        $edges = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('edges'));
        $link = $edges->first(fn ($e) => $e['lldp'] ?? false);

        $this->assertNotNull($link);
        $this->assertTrue($link['stp_blocked']);
    }

    public function test_an_lldp_edge_label_shows_only_the_interface_never_the_port_description(): void
    {
        // A neighbour advertises a free-text port description alongside the port
        // ("xe-0/1/3 : UPLINK-TO-CORE"). The edge label must be the interface
        // token only — whatever a poll happened to store.
        $site = Site::factory()->create();
        $sw1 = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'sw1']);
        $sw2 = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'sw2']);
        \App\Models\LldpNeighbor::create([
            'device_id' => $sw2->id, 'local_port' => 'xe-0/1/1', 'remote_sysname' => 'sw1',
            'remote_port' => 'xe-0/1/3 : UPLINK-TO-CORE', 'remote_device_id' => $sw1->id, 'last_seen_at' => now(),
        ]);
        $user = User::factory()->create();

        $edges = collect($this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json('edges'));
        $link = $edges->first(fn ($e) => $e['lldp'] ?? false);

        $this->assertNotNull($link);
        $this->assertStringNotContainsString('UPLINK', $link['label']);
        $this->assertStringContainsString('xe-0/1/3', $link['label']);
    }

    public function test_a_switch_that_sees_the_sdwan_router_over_lldp_is_the_uplink(): void
    {
        // Branch pattern: the switch cabled to the Silver Peak sees it as an
        // unmanaged 'router' LLDP neighbour on ge-0/0/47. That port IS the SD-WAN
        // uplink — drawn as the switch→SD-WAN link with the real port, and the
        // router is not listed as a plugged-in endpoint.
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'sdw']);
        $sw = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'sw1']);
        \App\Models\LldpNeighbor::create([
            'device_id' => $sw->id, 'local_port' => 'ge-0/0/47', 'remote_sysname' => 'silverpeak',
            'remote_port' => 'lan0', 'remote_device_id' => null, 'neighbor_type' => 'router', 'last_seen_at' => now(),
        ]);
        $user = User::factory()->create();

        $body = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->json();
        $uplink = collect($body['edges'])->first(fn ($e) => $e['from'] === "ec-{$edge->id}" && $e['to'] === "sw-{$sw->id}");

        $this->assertNotNull($uplink);
        $this->assertStringContainsString('ge-0/0/47', $uplink['label']);
        $this->assertStringContainsString('SD-WAN', $uplink['label']);
        $swNode = collect($body['nodes'])->firstWhere('id', "sw-{$sw->id}");
        $this->assertEmpty(array_filter($swNode['lldp_endpoints'], fn ($e) => $e['type'] === 'router'));
    }

    public function test_healthy_site_reports_no_incident(): void
    {
        $site = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $site->id, 'status' => 'up']);
        Device::factory()->create(['site_id' => $site->id, 'role' => 'switch']);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology");

        $res->assertOk();
        $res->assertJsonPath('incident.active', false);
    }

    public function test_the_org_rollup_does_not_query_once_per_site(): void
    {
        // The roll-up used to load every relation site by site (about 20 queries per
        // site). It now eager-loads the fleet, so more sites must not mean more queries.
        $count = function (int $sites): int {
            Site::query()->delete();
            Site::factory()->count($sites)->create()->each(function (Site $site) {
                Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
                Device::factory()->create(['site_id' => $site->id, 'role' => 'switch']);
            });
            \Illuminate\Support\Facades\Cache::flush();

            $queries = 0;
            \Illuminate\Support\Facades\DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->actingAs(User::factory()->create())->getJson('/api/topology')
                ->assertOk()->assertJsonCount($sites, 'sites');

            return $queries;
        };

        $few = $count(2);
        $many = $count(8) - $few;   // the listener from the first run is still attached

        $this->assertLessThanOrEqual($few + 3, $many, "2 sites took {$few} queries, 8 sites took {$many}");
    }

    public function test_organization_rollup_flags_impacted_sites(): void
    {
        $this->ispOutageSite();
        $healthy = Site::factory()->create();
        Circuit::factory()->create(['site_id' => $healthy->id, 'status' => 'up']);
        $user = User::factory()->create();

        $res = $this->actingAs($user)->getJson('/api/topology');

        $res->assertOk();
        $states = collect($res->json('sites'))->pluck('state');
        $this->assertTrue($states->contains('crit'));
        $this->assertTrue($states->contains('up'));
    }

    public function test_topology_draws_the_real_lldp_link_over_the_inferred_one(): void
    {
        $site = Site::factory()->create();
        $edge = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'name' => 'jax-ec01']);
        $switch = Device::factory()->create(['site_id' => $site->id, 'role' => 'switch', 'name' => 'jax-sw01']);
        \App\Models\LldpNeighbor::create([
            'device_id' => $switch->id, 'local_port' => 'ge-0/0/5',
            'remote_sysname' => 'jax-ec01', 'remote_port' => 'wan0',
            'remote_device_id' => $edge->id, 'last_seen_at' => now(),
        ]);
        $user = User::factory()->create();

        $body = $this->actingAs($user)->getJson("/api/sites/{$site->id}/topology")->assertOk()->json();

        $ecSw = collect($body['edges'])->first(fn ($e) => $e['from'] === "ec-{$edge->id}" && $e['to'] === "sw-{$switch->id}");
        $this->assertNotNull($ecSw);
        $this->assertTrue($ecSw['lldp'] ?? false);
        $this->assertStringContainsString('ge-0/0/5', $ecSw['label']);

        // The inferred generic "LAN" link for the same pair is suppressed.
        $inferred = collect($body['edges'])->filter(fn ($e) => $e['from'] === "ec-{$edge->id}" && $e['to'] === "sw-{$switch->id}" && ($e['label'] ?? '') === 'LAN');
        $this->assertCount(0, $inferred);
    }

    public function test_guest_cannot_read_topology(): void
    {
        $site = Site::factory()->create();
        $this->getJson("/api/sites/{$site->id}/topology")->assertStatus(401);
        $this->getJson('/api/topology')->assertStatus(401);
    }

    public function test_org_roll_up_infers_a_branch_hub_from_its_tunnels_when_none_is_set(): void
    {
        // A branch with no hub_site_id/hub relation used to fall into "Unassigned", even
        // though its EdgeConnect builds tunnels to the hub. Infer the hub from those
        // tunnels so the branch groups under it and is flagged as inferred.
        \Illuminate\Support\Facades\Cache::flush();
        $user = User::factory()->create();

        $hub = Site::factory()->create(['name' => '#893 HQ Orlando FL', 'site_type' => 'hub']);
        Device::factory()->create(['site_id' => $hub->id, 'role' => 'edgeconnect', 'name' => 'FL0001-HQ-PRI_SDW']);

        $branch = Site::factory()->create(['name' => '#052 North Tallahassee FL', 'site_type' => 'branch', 'hub_site_id' => null]);
        $edge = Device::factory()->create(['site_id' => $branch->id, 'role' => 'edgeconnect', 'name' => 'FL0036-SC052_SDW']);
        // The bonded tunnels to the hub carry its label (suffix already stripped).
        Tunnel::factory()->count(4)->create(['device_id' => $edge->id, 'status' => 'up', 'hub' => 'FL0001-HQ']);

        $sites = $this->actingAs($user)->getJson('/api/topology')->assertOk()->json('sites');
        $row = collect($sites)->firstWhere('id', $branch->id);

        $this->assertSame([$hub->id], $row['hub_site_ids'], 'branch should be homed to the inferred hub');
        $this->assertTrue($row['hub_inferred'], 'the branch is flagged as hub-inferred');
    }

    public function test_org_roll_up_does_not_infer_a_hub_for_a_mesh_only_branch(): void
    {
        // Tunnels to non-hub peers (mesh) must NOT resolve to a hub — the branch stays
        // genuinely unassigned rather than being homed to a random peer.
        \Illuminate\Support\Facades\Cache::flush();
        $user = User::factory()->create();

        Site::factory()->create(['name' => '#893 HQ Orlando FL', 'site_type' => 'hub'])
            ->devices()->create(['name' => 'FL0001-HQ-PRI_SDW', 'role' => 'edgeconnect', 'vendor' => 'silverpeak', 'model' => 'EC', 'ip_address' => '10.0.0.9', 'snmp_version' => 'v2c']);

        $branch = Site::factory()->create(['site_type' => 'branch', 'hub_site_id' => null]);
        $edge = Device::factory()->create(['site_id' => $branch->id, 'role' => 'edgeconnect', 'name' => 'branch-sdw']);
        Tunnel::factory()->create(['device_id' => $edge->id, 'status' => 'up', 'hub' => 'GA0001-SC34']); // a mesh peer, not the hub

        $sites = $this->actingAs($user)->getJson('/api/topology')->assertOk()->json('sites');
        $row = collect($sites)->firstWhere('id', $branch->id);

        $this->assertSame([], $row['hub_site_ids']);
        $this->assertFalse($row['hub_inferred']);
    }
}
