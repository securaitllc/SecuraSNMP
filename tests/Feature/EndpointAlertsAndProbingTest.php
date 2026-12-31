<?php

namespace Tests\Feature;

use App\Jobs\DeliverAlertNotification;
use App\Jobs\ProbeSiteEndpoints;
use App\Models\ArpEntry;
use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\EndpointAlert;
use App\Models\EndpointBaseline;
use App\Models\EndpointProbe;
use App\Models\EndpointVerdict;
use App\Models\InterfaceAddress;
use App\Models\MacAddress;
use App\Models\Site;
use App\Models\User;
use App\Services\EndpointAlerts;
use App\Services\EndpointProber;
use App\Services\EndpointWatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class EndpointAlertsAndProbingTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private Device $switch;

    /** Every address the fake transports were asked to touch. */
    private array $pinged = [];

    private array $connected = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = Site::factory()->create(['name' => '#024 Orlando']);
        $this->switch = Device::factory()->create(['site_id' => $this->site->id, 'name' => 'SC024SWA001']);
        Bus::fake([DeliverAlertNotification::class]);
        // The site's own LAN: the only range the prober may touch.
        $lan = DeviceInterface::factory()->create(['device_id' => $this->switch->id, 'if_name' => 'irb.10']);
        InterfaceAddress::create(['device_id' => $this->switch->id, 'device_interface_id' => $lan->id, 'ip' => '10.24.10.1', 'prefix_len' => 24, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    }

    private function seen(string $mac, string $port, ?string $ip = null): void
    {
        $if = DeviceInterface::factory()->create(['device_id' => $this->switch->id, 'if_name' => $port]);
        MacAddress::create([
            'device_id' => $this->switch->id, 'device_interface_id' => $if->id, 'mac' => $mac, 'vlan' => 'ENDPOINTS',
            'oui_vendor' => 'Dell Inc.', 'first_seen_at' => now()->subDay(), 'last_seen_at' => now(),
        ]);
        if ($ip) {
            ArpEntry::create(['device_id' => $this->switch->id, 'site_id' => $this->site->id, 'ip' => $ip, 'mac' => $mac, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }
    }

    private function baselined(): void
    {
        EndpointBaseline::create(['site_id' => $this->site->id, 'endpoints' => 0, 'baselined_at' => now()]);
    }

    /** A prober whose network is this array: ip => [rtt, hostname, open ports]. */
    private function prober(array $network): EndpointProber
    {
        return new EndpointProber(
            function (array $ips, int $concurrency) use ($network) {
                $this->pinged = array_merge($this->pinged, $ips);

                return array_filter(array_map(fn ($ip) => $network[$ip][0] ?? null, array_combine($ips, $ips)), fn ($v) => $v !== null);
            },
            fn (string $ip) => $network[$ip][1] ?? null,
            function (string $ip, int $port) use ($network) {
                $this->connected[] = "{$ip}:{$port}";

                return in_array($port, $network[$ip][2] ?? [], true);
            },
            app(EndpointWatch::class),
        );
    }

    public function test_a_site_with_no_baseline_raises_nothing(): void
    {
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1');

        $this->assertSame(['opened' => 0, 'resolved' => 0, 'notified' => 0], app(EndpointAlerts::class)->reconcile());
        Bus::assertNotDispatched(DeliverAlertNotification::class);
    }

    public function test_arrivals_after_a_baseline_are_one_warning_per_site(): void
    {
        $this->baselined();
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1', '10.24.10.50');
        $this->seen('00:11:22:00:00:02', 'ge-0/0/2');

        $r = app(EndpointAlerts::class)->reconcile();

        $this->assertSame(['opened' => 2, 'resolved' => 0, 'notified' => 1], $r);
        Bus::assertDispatchedTimes(DeliverAlertNotification::class, 1);
        Bus::assertDispatched(DeliverAlertNotification::class, fn ($job) => $job->severity === 'warning'
            && str_contains($job->subject, '2 new devices appeared at #024 Orlando')
            && str_contains($job->body, '10.24.10.50')
            && $job->siteId === $this->site->id);

        // The next pass finds them still open and says nothing more.
        $this->assertSame(['opened' => 0, 'resolved' => 0, 'notified' => 0], app(EndpointAlerts::class)->reconcile());
        Bus::assertDispatchedTimes(DeliverAlertNotification::class, 1);
    }

    public function test_an_unauthorized_endpoint_on_the_network_is_critical_and_closes_when_it_leaves(): void
    {
        $this->seen('00:11:22:00:00:09', 'ge-0/0/9');
        EndpointVerdict::create(['mac' => '00:11:22:00:00:09', 'scope_site_id' => 0, 'verdict' => 'unauthorized']);

        app(EndpointAlerts::class)->reconcile();

        Bus::assertDispatched(DeliverAlertNotification::class, fn ($job) => $job->severity === 'critical'
            && str_contains($job->subject, 'An unauthorized device is on the network at #024 Orlando'));
        $this->assertSame(1, EndpointAlert::whereNull('resolved_at')->count());

        MacAddress::query()->update(['absent_since' => now()]);
        $this->assertSame(1, app(EndpointAlerts::class)->reconcile()['resolved']);
        $this->assertSame(0, EndpointAlert::whereNull('resolved_at')->count());
    }

    public function test_an_endpoint_that_leaves_and_returns_reopens_without_a_second_message_until_the_quiet_spell_passes(): void
    {
        $this->baselined();
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1');
        $alerts = app(EndpointAlerts::class);

        $alerts->reconcile(now());
        MacAddress::query()->update(['absent_since' => now()]);
        $alerts->reconcile(now()->addHour());
        MacAddress::query()->update(['absent_since' => null, 'last_seen_at' => now()->addHours(20)]);

        $back = $alerts->reconcile(now()->addHours(20));
        $this->assertSame(['opened' => 1, 'resolved' => 0, 'notified' => 0], $back);
        $this->assertSame(1, EndpointAlert::count(), 'the same alert, reopened');
        Bus::assertDispatchedTimes(DeliverAlertNotification::class, 1);

        // Gone again, then back after more than a week: worth saying again.
        MacAddress::query()->update(['absent_since' => now()->addHours(21)]);
        $alerts->reconcile(now()->addHours(21));
        MacAddress::query()->update(['absent_since' => null, 'last_seen_at' => now()->addDays(9)]);
        $this->assertSame(1, $alerts->reconcile(now()->addDays(9))['notified']);
    }

    public function test_a_device_that_returns_inside_the_quiet_spell_and_stays_is_announced_when_it_ends(): void
    {
        $this->seen('00:11:22:00:00:09', 'ge-0/0/9');
        EndpointVerdict::create(['mac' => '00:11:22:00:00:09', 'scope_site_id' => 0, 'verdict' => 'unauthorized']);
        $alerts = app(EndpointAlerts::class);

        $alerts->reconcile(now());
        MacAddress::query()->update(['absent_since' => now()]);
        $alerts->reconcile(now()->addHour());
        MacAddress::query()->update(['absent_since' => null, 'last_seen_at' => now()->addDays(3)]);

        $this->assertSame(0, $alerts->reconcile(now()->addHours(2))['notified'], 'back within a day: held');
        $this->assertSame(1, $alerts->reconcile(now()->addHours(26))['notified'], 'still here a day later: said');
        $this->assertSame(0, $alerts->reconcile(now()->addHours(27))['notified'], 'and said once');
    }

    public function test_marking_a_new_endpoint_known_closes_its_alert(): void
    {
        $this->baselined();
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1');
        app(EndpointAlerts::class)->reconcile();

        EndpointVerdict::create(['mac' => '00:11:22:00:00:01', 'scope_site_id' => 0, 'verdict' => 'known']);

        $this->assertSame(1, app(EndpointAlerts::class)->reconcile()['resolved']);
    }

    public function test_the_open_alerts_endpoint_lists_unauthorized_first(): void
    {
        $this->baselined();
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1');
        $this->seen('00:11:22:00:00:09', 'ge-0/0/9');
        EndpointVerdict::create(['mac' => '00:11:22:00:00:09', 'scope_site_id' => 0, 'verdict' => 'unauthorized']);
        app(EndpointAlerts::class)->reconcile();

        $res = $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson('/api/endpoint-watch/alerts')->assertOk();

        $res->assertJson(['unauthorized' => 1, 'new' => 1]);
        $this->assertSame(['unauthorized', 'new'], array_column($res->json('data'), 'kind'));
        $this->assertSame('#024 Orlando', $res->json('data.0.site_name'));
    }

    public function test_probing_records_what_an_unjudged_endpoint_answers(): void
    {
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1', '10.24.10.50');
        $this->seen('00:11:22:00:00:02', 'ge-0/0/2', '10.24.10.51');

        $n = $this->prober([
            '10.24.10.50' => [3.2, 'front-desk-printer.massey.local', [80, 9100]],
        ])->identify();

        $this->assertSame(2, $n);
        $printer = EndpointProbe::where('mac', '00:11:22:00:00:01')->first();
        $this->assertTrue($printer->alive);
        $this->assertSame('front-desk-printer.massey.local', $printer->hostname);
        $this->assertSame([80, 9100], $printer->open_ports);
        $silent = EndpointProbe::where('mac', '00:11:22:00:00:02')->first();
        $this->assertFalse($silent->alive, 'no answer is recorded as no answer');
        $this->assertSame([], $silent->open_ports);

        $row = collect($this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/endpoint-watch')->json('data'))
            ->firstWhere('mac', '00:11:22:00:00:01');
        $this->assertSame('answers like a printer', $row['probe']['guess']);
    }

    public function test_probing_never_touches_a_public_address_a_known_endpoint_or_one_probed_today(): void
    {
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1', '8.8.8.8');           // ARP says a public address: not ours to probe
        $this->seen('00:11:22:00:00:02', 'ge-0/0/2', '10.24.10.52');       // accepted as known
        EndpointVerdict::create(['mac' => '00:11:22:00:00:02', 'scope_site_id' => 0, 'verdict' => 'known']);
        $this->seen('00:11:22:00:00:03', 'ge-0/0/3', '10.24.10.53');       // probed an hour ago
        EndpointProbe::create(['site_id' => $this->site->id, 'mac' => '00:11:22:00:00:03', 'ip' => '10.24.10.53', 'alive' => true, 'probed_at' => now()->subHour()]);
        $this->seen('00:11:22:00:00:04', 'ge-0/0/4');                      // no address known

        $this->assertSame(0, $this->prober([])->identify());
        $this->assertSame([], $this->pinged);
        $this->assertSame([], $this->connected);
    }

    /** ARP is written by whoever is on the wire: an address outside the site's LAN is not a target. */
    public function test_probing_and_sweeping_stay_inside_the_sites_own_lan(): void
    {
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1', '172.18.0.2');   // private, but not this site's
        ArpEntry::create(['device_id' => $this->switch->id, 'site_id' => $this->site->id, 'ip' => '10.24.10.9', 'mac' => '00:11:22:00:00:09', 'interface' => 'wan0', 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $this->assertSame(0, $this->prober([])->identify());
        $this->assertSame(0, $this->prober([])->sweep()['ranges']);
        $this->assertSame([], $this->pinged);
        $this->assertSame([], $this->connected);
    }

    public function test_probing_only_connects_to_the_fixed_port_list(): void
    {
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1', '10.24.10.50');

        $this->prober([])->identify();

        $this->assertSame(array_map(fn ($p) => "10.24.10.50:{$p}", EndpointProber::PORTS), $this->connected);
    }

    public function test_a_sweep_pings_only_the_private_ranges_a_site_is_seen_using(): void
    {
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1', '10.24.10.50');
        ArpEntry::create(['device_id' => $this->switch->id, 'site_id' => $this->site->id, 'ip' => '203.0.113.9', 'mac' => '00:11:22:00:00:AA', 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $r = $this->prober(['10.24.10.50' => [1.0], '10.24.10.77' => [2.0]])->sweep();

        $this->assertSame(1, $r['ranges']);
        $this->assertSame(254, $r['addresses']);
        $this->assertSame(2, $r['answered']);
        $this->assertSame('10.24.10.1', $this->pinged[0]);
        $this->assertSame('10.24.10.254', end($this->pinged));
        $this->assertSame($r, EndpointProber::lastSweep());
    }

    public function test_the_real_ping_transport_refuses_public_addresses(): void
    {
        $this->assertSame([], EndpointProber::pingMany(['8.8.8.8', '127.0.0.1', 'not-an-ip; rm -rf /'], 4));
    }

    public function test_only_an_admin_can_ask_for_a_probe_and_it_is_queued(): void
    {
        Bus::fake();
        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson('/api/endpoint-watch/probe', ['site_id' => $this->site->id])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/endpoint-watch/probe', ['site_id' => $this->site->id])->assertStatus(202);

        Bus::assertDispatched(ProbeSiteEndpoints::class, fn ($job) => $job->siteId === $this->site->id);
    }

    public function test_the_loop_command_does_not_probe_unless_switched_on(): void
    {
        $this->seen('00:11:22:00:00:01', 'ge-0/0/1', '10.24.10.50');
        $this->app->bind(EndpointProber::class, fn () => $this->prober([]));

        $this->artisan('endpoints:watch --once')->assertSuccessful();
        $this->assertSame([], $this->pinged, 'off by default: nothing is sent');

        config(['endpoints.probe.enabled' => true]);
        $this->artisan('endpoints:watch --once')->assertSuccessful();
        $this->assertSame(['10.24.10.50'], $this->pinged);
    }
}
