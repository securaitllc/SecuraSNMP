<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\CircuitLossTest;
use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use App\Services\CircuitLossTester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The loss test pings from the site's SD-WAN appliance, out the circuit's own WAN, with
 * another WAN as the control, so a carrier cannot answer "ICMP is filtered on your side".
 */
class CircuitLossTestTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<list<string>> the commands of each SSH session */
    private array $sessions = [];

    /** @return array{0: Circuit, 1: Circuit} the circuit under test, and the control */
    private function scene(): array
    {
        $site = Site::factory()->create(['name' => '#003 Winter Garden FL']);
        Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect', 'vendor' => 'silverpeak', 'name' => 'SC003-ECB01']);
        $lumen = Circuit::factory()->for($site)->create(['isp_name' => 'Lumen', 'circuit_id' => '445452025', 'wan_interface' => 'wan1', 'gateway_ip' => '4.42.62.57', 'status' => 'up']);
        $cable = Circuit::factory()->for($site)->create(['isp_name' => 'Spectrum', 'wan_interface' => 'wan2', 'gateway_ip' => '24.1.1.1', 'status' => 'up']);

        return [$lumen, $cable];
    }

    /** An appliance that loses 1 in 5 on wan1 past the gateway, and nothing on wan2. */
    private function appliance(?callable $answer = null): void
    {
        $answer ??= fn (string $cmd) => match (true) {
            str_contains($cmd, '-I wan1 8.8.8.8') => "64 bytes from 8.8.8.8: time=20 ms\n5 packets transmitted, 4 received, 20% packet loss\nrtt min/avg/max/mdev = 18.0/20.0/22.0/1.0 ms",
            default => "64 bytes from x: time=10 ms\n5 packets transmitted, 5 received, 0% packet loss\nrtt min/avg/max/mdev = 9.0/10.0/11.0/1.0 ms",
        };
        $this->app->instance(CircuitLossTester::class, new CircuitLossTester(function (Device $d, array $commands) use ($answer) {
            $this->sessions[] = $commands;

            return array_combine($commands, array_map($answer, $commands));
        }));
    }

    public function test_loss_is_measured_from_the_appliance_with_a_control(): void
    {
        [$c] = $this->scene();
        $this->appliance();

        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/circuits/{$c->id}/loss-tests")->assertCreated();

        $t = CircuitLossTest::sole();
        $this->assertSame('done', $t->status);
        $this->assertSame('SC003-ECB01', $t->device_name);
        $legs = collect($t->results)->keyBy('key');
        $this->assertSame([50, 50, 0.0], [$legs['gateway']['sent'], $legs['gateway']['received'], (float) $legs['gateway']['loss_pct']]);
        $this->assertSame([50, 40, 20.0], [$legs['internet']['sent'], $legs['internet']['received'], (float) $legs['internet']['loss_pct']]);
        $this->assertSame(0.0, (float) $legs['control']['loss_pct']);
        $this->assertSame(20.0, (float) $legs['internet']['rtt_ms']);

        // Only the bounded ping, out a named WAN port, to a plain address.
        $this->assertCount(CircuitLossTester::ROUNDS, $this->sessions);
        foreach (array_merge(...$this->sessions) as $cmd) {
            $this->assertMatchesRegularExpression('/^ping -c 5 -W 2 -I wan\d (\d{1,3}\.){3}\d{1,3}$/', $cmd);
        }

        $summary = $this->actingAs(User::factory()->create(['role' => 'helpdesk']))
            ->getJson("/api/circuits/{$c->id}/loss-tests")->assertOk()->json('data.0.summary');
        $this->assertStringContainsString('wan1 to 8.8.8.8 (through Lumen): 50 sent, 40 received, 20% loss', $summary);
        $this->assertStringContainsString('Lumen needs to investigate', $summary);
        $this->assertSame('carrier', CircuitLossTester::verdict($t)['code']);
    }

    /** The real run on #003, 2026-12-14: 49/50 from the gateway, 50/50 through it, control clean. */
    public function test_one_lost_reply_from_the_gateway_is_not_a_fault_and_is_not_sent(): void
    {
        [$c] = $this->scene();
        $n = 0;
        $this->appliance(function (string $cmd) use (&$n) {
            $lost = str_contains($cmd, '4.42.62.57') && ++$n === 1 ? 1 : 0;

            return '5 packets transmitted, '.(5 - $lost)." received\nrtt min/avg/max/mdev = 9.0/11.0/12.0/1.0 ms";
        });
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/circuits/{$c->id}/loss-tests")->assertCreated();

        $v = CircuitLossTester::verdict(CircuitLossTest::sole());
        $this->assertSame('clean', $v['code']);
        $this->assertFalse($v['send']);
    }

    public function test_loss_on_both_wans_is_ours_to_fix_first(): void
    {
        [$c] = $this->scene();
        $this->appliance(fn (string $cmd) => str_contains($cmd, '4.42.62.57') ? '5 packets transmitted, 5 received' : '5 packets transmitted, 3 received');
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/circuits/{$c->id}/loss-tests")->assertCreated();

        $v = CircuitLossTester::verdict(CircuitLossTest::sole());
        $this->assertSame('local', $v['code']);
        $this->assertFalse($v['send']);
        $this->assertStringNotContainsString('needs to investigate', CircuitLossTester::summary(CircuitLossTest::sole()));
    }

    public function test_output_that_cannot_be_read_is_never_counted_as_loss(): void
    {
        [$c] = $this->scene();
        $this->appliance(fn () => '% Invalid input detected');

        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/circuits/{$c->id}/loss-tests")->assertCreated();

        $t = CircuitLossTest::sole();
        $this->assertSame('failed', $t->status);
        $this->assertSame(0, array_sum(array_column($t->results, 'sent')));
        $this->assertSame('', CircuitLossTester::summary($t));
    }

    public function test_an_appliance_that_does_not_answer_is_not_asked_ten_times(): void
    {
        [$c] = $this->scene();
        $this->app->instance(CircuitLossTester::class, new CircuitLossTester(function () {
            $this->sessions[] = [];
            throw new \RuntimeException('Connection timed out');
        }));

        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/circuits/{$c->id}/loss-tests")->assertCreated();

        $this->assertCount(3, $this->sessions);
        $this->assertSame('failed', CircuitLossTest::sole()->status);
    }

    public function test_who_may_start_one_and_when(): void
    {
        [$c] = $this->scene();
        $this->appliance();

        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))->postJson("/api/circuits/{$c->id}/loss-tests")->assertStatus(403);
        $this->actingAs(User::factory()->create(['role' => 'viewer']))->getJson("/api/circuits/{$c->id}/loss-tests")->assertStatus(403);

        // One at a time per circuit.
        CircuitLossTest::create(['circuit_id' => $c->id, 'status' => 'running', 'started_at' => now()]);
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/circuits/{$c->id}/loss-tests")->assertStatus(409);

        // A circuit with no SD-WAN port cannot be tested this way, and says so.
        $plain = Circuit::factory()->create(['wan_interface' => null]);
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/circuits/{$plain->id}/loss-tests")
            ->assertStatus(422)->assertJsonPath('message', 'This circuit has no SD-WAN WAN port set (wan0, wan1, ...), so it cannot be tested from the appliance.');
    }

    public function test_a_test_lost_with_its_worker_does_not_block_the_circuit_for_ever(): void
    {
        [$c] = $this->scene();
        $this->appliance();
        $stuck = CircuitLossTest::create(['circuit_id' => $c->id, 'status' => 'running', 'started_at' => now()->subHour()]);
        CircuitLossTest::whereKey($stuck->id)->update(['updated_at' => now()->subHour()]);

        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/circuits/{$c->id}/loss-tests")->assertCreated();

        $this->assertSame('failed', $stuck->fresh()->status);
    }

    /** PROD, Spectrum wan0, 2026-12-14: 20 of 45 through the circuit, 42 of 45 on the control. */
    public function test_a_control_that_lost_a_little_does_not_excuse_a_circuit_that_lost_most(): void
    {
        [$c] = $this->scene();
        $this->appliance(fn (string $cmd) => match (true) {
            str_contains($cmd, '-I wan1 8.8.8.8') => '5 packets transmitted, 2 received',
            str_contains($cmd, '-I wan2') => '10 packets transmitted, 9 received',
            default => '5 packets transmitted, 5 received',
        });
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson("/api/circuits/{$c->id}/loss-tests")->assertCreated();

        $v = CircuitLossTester::verdict(CircuitLossTest::sole());
        $this->assertSame('carrier', $v['code']);
        $this->assertStringContainsString('lost only 10% against 60% here', $v['text']);
    }

    public function test_a_circuit_whose_target_is_its_own_gateway_is_still_tested_against_a_neutral_address(): void
    {
        [$c] = $this->scene();
        $c->update(['ping_target' => '4.42.62.57']);

        $legs = collect(CircuitLossTester::plan($c->fresh())['legs'])->keyBy('key');

        $this->assertSame('4.42.62.57', $legs['gateway']['target']);
        $this->assertSame('8.8.8.8', $legs['internet']['target']);
        $this->assertSame('8.8.8.8', $legs['control']['target'], 'the control never pings the suspect circuit\'s own gateway');
    }

    public function test_the_carrier_verdict_describes_cable_and_fiber_differently(): void
    {
        $legs = [
            ['key' => 'internet', 'sent' => 50, 'loss_pct' => 20.0],
            ['key' => 'control', 'sent' => 50, 'loss_pct' => 0.0],
        ];
        foreach (['cable' => "modem at the site is the gateway", 'fiber' => 'at layer 2 and routes upstream'] as $type => $expect) {
            $circuit = \App\Models\Circuit::factory()->create(['circuit_type' => $type, 'isp_name' => 'Spectrum']);
            $test = \App\Models\CircuitLossTest::create(['circuit_id' => $circuit->id, 'status' => 'done', 'rounds_done' => 10, 'rounds_total' => 10, 'results' => $legs]);
            $v = \App\Services\CircuitLossTester::verdict($test);
            $this->assertSame('carrier', $v['code']);
            $this->assertStringContainsString($expect, $v['text'], $type);
        }
        $this->assertStringNotContainsString('layer 2', \App\Services\CircuitLossTester::verdict(\App\Models\CircuitLossTest::where('circuit_id', \App\Models\Circuit::where('circuit_type', 'cable')->value('id'))->first())['text']);
    }
}
