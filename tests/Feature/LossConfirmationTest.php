<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\CircuitLossTest;
use App\Models\CircuitMetricHistory;
use App\Models\Device;
use App\Models\Site;
use App\Services\CircuitLossTester;
use App\Services\CircuitMonitor;
use App\Services\CircuitWatchList;
use App\Services\Lumen\NoraComposer;
use App\Services\Lumen\NoraGates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Loss the NOC poller sees is loss between the NOC and the carrier's gateway, across
 * other carriers. It becomes the circuit's own only when the site's appliance, pinging
 * out the circuit's WAN port, agrees (445452025, 2026-12-14: "24% lossy" from the NOC,
 * 50 of 50 through the circuit).
 */
class LossConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private int $sessions = 0;

    /** A Lumen circuit on wan1 the NOC sees as lossy, with Spectrum on wan0 beside it. */
    private function lossy(): Circuit
    {
        $site = Site::factory()->create(['name' => '#003 Winter Garden FL']);
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'vendor' => 'silverpeak', 'name' => 'SC003-ECB01']);
        Circuit::factory()->for($site)->create(['isp_name' => 'Spectrum', 'wan_interface' => 'wan0', 'status' => 'up']);

        return Circuit::factory()->for($site)->create([
            'isp_name' => 'Lumen', 'circuit_id' => '445452025', 'wan_interface' => 'wan1', 'gateway_ip' => '4.42.62.57',
            'monitored_ip' => '4.42.62.57', 'status' => 'up', 'degraded_since' => now()->subMinutes(30), 'loss_polls_pct' => 24, 'loss_peak_pct' => 40,
        ]);
    }

    /** @param  int  $lost  packets lost per five, through the circuit's WAN */
    private function appliance(int $lost): void
    {
        $this->app->instance(CircuitLossTester::class, new CircuitLossTester(function (Device $d, array $commands) use ($lost) {
            $this->sessions++;

            return array_combine($commands, array_map(fn (string $c) => '5 packets transmitted, '
                .(str_contains($c, '-I wan1 8.8.8.8') ? 5 - $lost : 5)." received\nrtt min/avg/max/mdev = 9.0/11.0/12.0/1.0 ms", $commands));
        }));
    }

    private function test(Circuit $c): void
    {
        $t = CircuitLossTest::create(['circuit_id' => $c->id, 'status' => 'running', 'started_at' => now()]);
        app(CircuitLossTester::class)->run($t->fresh('circuit'));
    }

    public function test_loss_seen_only_from_the_noc_is_not_the_circuits_until_the_appliance_agrees(): void
    {
        $c = $this->lossy();
        $this->assertSame('pending', $c->loss_standing);
        $this->assertSame([], collect((new CircuitWatchList)->rows())->where('circuit_id', $c->id)->all(), 'not something to act on yet');

        $this->appliance(lost: 0);
        $this->test($c);
        $this->assertSame('refuted', $c->fresh()->loss_standing);
        $this->assertSame([], collect((new CircuitWatchList)->rows())->where('circuit_id', $c->id)->all());

        $gates = (new NoraGates)->evaluate($c->fresh());
        $this->assertFalse($gates['loss_confirmed']);
        $this->assertStringContainsString('Do not open a ticket', implode(' ', $gates['warnings']));
    }

    public function test_loss_the_appliance_measures_is_the_circuits_and_is_what_the_carrier_is_sent(): void
    {
        $c = $this->lossy();
        $this->appliance(lost: 1);
        $this->test($c);
        $c = $c->fresh();

        $this->assertSame('confirmed', $c->loss_standing);
        $row = collect((new CircuitWatchList)->rows())->firstWhere('circuit_id', $c->id);
        $this->assertStringContainsString('confirmed from the site appliance', $row['reasons'][0]['text']);
        $this->assertTrue((new NoraGates)->evaluate($c)['loss_confirmed']);

        $body = (new NoraComposer)->compose($c, 'open_ticket')['body'];
        $this->assertStringContainsString('wan1 to 8.8.8.8 (through Lumen): 50 sent, 40 received, 20% loss', $body);
        $this->assertStringNotContainsString('ICMP from our NOC', $body);
        $this->assertStringNotContainsString('24% of polls', $body);

        // Intermittent: a clean test later in the same episode does not unsay it.
        $this->appliance(lost: 0);
        $this->test($c);
        $this->assertSame('confirmed', $c->fresh()->loss_standing);
    }

    public function test_a_draft_never_quotes_loss_the_noc_alone_saw(): void
    {
        $body = (new NoraComposer)->compose($this->lossy(), 'open_ticket')['body'];

        $this->assertStringContainsString('Not yet confirmed from our appliance at the site', $body);
        $this->assertStringNotContainsString('24%', $body);
        $this->assertStringNotContainsString('ICMP from our NOC', $body);
    }

    public function test_a_circuit_with_no_appliance_keeps_the_noc_reading(): void
    {
        $c = Circuit::factory()->create(['isp_name' => 'Lumen', 'wan_interface' => null, 'status' => 'up', 'monitored_ip' => '4.4.4.4',
            'degraded_since' => now()->subHour(), 'loss_polls_pct' => 30, 'loss_peak_pct' => 60]);

        $this->assertSame('direct', $c->loss_standing);
        $this->assertNotNull(collect((new CircuitWatchList)->rows())->firstWhere('circuit_id', $c->id));
        $this->assertStringContainsString('lossy on 30% of polls', (new NoraComposer)->compose($c, 'open_ticket')['body']);
    }

    public function test_the_poller_asks_the_appliance_when_an_episode_starts_but_never_in_a_storm(): void
    {
        $c = $this->lossy();
        $c->update(['degraded_since' => null, 'loss_polls_pct' => 0]);
        foreach (range(1, 19) as $i) {
            CircuitMetricHistory::create(['circuit_id' => $c->id, 'recorded_at' => now()->subMinutes(20 - $i), 'loss_pct' => 20, 'response_time_ms' => 10]);
        }
        $this->appliance(lost: 1);
        $monitor = new CircuitMonitor(fn () => ['loss' => 20, 'rtt' => 11.0]);
        $monitor->autoConfirmLoss = true;

        $monitor->check($c->fresh());

        $this->assertSame('Nodus (automatic)', CircuitLossTest::sole()->requested_by_name);
        $this->assertSame('confirmed', $c->fresh()->loss_standing);

        // Confirmed: not asked again.
        $monitor->beginSweep();
        $monitor->check($c->fresh());
        $this->assertSame(1, CircuitLossTest::count());

        // A fleet-wide event is something shared: no appliance is asked.
        CircuitLossTest::query()->delete();
        $c->update(['loss_verdict' => null, 'loss_verdict_at' => null]);
        Circuit::factory()->count(11)->create(['status' => 'up', 'degraded_since' => now()]);
        $monitor->beginSweep();
        $monitor->check($c->fresh());
        $this->assertSame(0, CircuitLossTest::count());

        // Episodes that have run for hours are not a storm: confirmation goes on.
        Circuit::where('id', '!=', $c->id)->whereNotNull('degraded_since')->update(['degraded_since' => now()->subHours(5)]);
        $monitor->beginSweep();
        $monitor->check($c->fresh());
        $this->assertSame(1, CircuitLossTest::count());
    }

    public function test_a_test_that_was_run_goes_in_the_request_whatever_it_found(): void
    {
        $c = $this->lossy();
        $this->appliance(lost: 0);
        $this->test($c);

        foreach (['check_service', 'open_ticket'] as $kind) {
            $body = (new NoraComposer)->compose($c->fresh(), $kind)['body'];
            $this->assertStringContainsString('Loss test from our SD-WAN appliance (SC003-ECB01)', $body);
            $this->assertStringContainsString('wan1 to 8.8.8.8 (through Lumen): 50 sent, 50 received, 0% loss', $body);
            $this->assertStringContainsString('did not reproduce it', $body);
            $this->assertStringNotContainsString('needs to investigate', $body);
        }

        // A test from days ago is not today's evidence.
        CircuitLossTest::query()->update(['created_at' => now()->subDays(3)]);
        $this->assertStringNotContainsString('Loss test from our SD-WAN appliance', (new NoraComposer)->compose($c->fresh(), 'check_service')['body']);
    }
}
