<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_lists_report_types_with_fields(): void
    {
        $viewer = User::factory()->create();

        $res = $this->actingAs($viewer)->getJson('/api/reports/catalog');

        $res->assertOk()->assertJsonStructure(['reports' => [['type', 'label', 'time_scoped', 'supports_role', 'fields']]]);
        $this->assertContains('circuit-availability', array_column($res->json('reports'), 'type'));
    }

    public function test_generate_returns_columns_and_rows(): void
    {
        $viewer = User::factory()->create();
        Device::factory()->create(['site_id' => Site::factory()->create()->id, 'name' => 'SW1']);

        $res = $this->actingAs($viewer)->getJson('/api/reports/device-inventory?fields[]=name&fields[]=vendor');

        $res->assertOk()
            ->assertJsonPath('columns.0.key', 'name')
            ->assertJsonPath('rows.0.name', 'SW1');
    }

    public function test_unknown_report_type_is_404(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/reports/not-a-report')->assertNotFound();
    }

    public function test_export_streams_a_spreadsheet(): void
    {
        $viewer = User::factory()->create();
        Device::factory()->create(['site_id' => Site::factory()->create()->id]);

        $res = $this->actingAs($viewer)->get('/api/reports/device-inventory/export');

        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('Content-Type'));
    }

    public function test_guest_cannot_access_reports(): void
    {
        $this->getJson('/api/reports/catalog')->assertStatus(401);
    }

    /** MISC-08: an unparseable from/to is a 422, not an unhandled Carbon exception. */
    public function test_misc08_an_unparseable_window_date_is_422_not_500(): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->getJson('/api/reports/circuit-availability?from=notadate')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->actingAs($viewer)->getJson('/api/reports/circuit-availability?to=notadate')->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    /** MISC-01: a custom window can't be reversed or wider than the longest preset (90d). */
    public function test_misc01_a_custom_window_is_bounded(): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->getJson('/api/reports/circuit-availability?from=1970-01-01&to=2100-01-01')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->actingAs($viewer)->getJson('/api/reports/circuit-availability?from=1970-01-01')->assertUnprocessable();
        $this->actingAs($viewer)->getJson('/api/reports/circuit-availability?from=2026-02-01&to=2026-01-01')->assertUnprocessable();
        $this->actingAs($viewer)->getJson('/api/reports/circuit-availability?from=2026-01-01&to=2026-03-31')->assertOk();
    }

    public function test_a_replaced_circuit_is_listed_on_request_and_measured_only_until_it_was_paused(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-15 12:00:00');
        $site = Site::factory()->create(['name' => 'Apopka']);
        $new = \App\Models\Circuit::factory()->create(['site_id' => $site->id, 'circuit_id' => 'NEW-1', 'monitoring_enabled' => true]);
        $old = \App\Models\Circuit::factory()->create(['site_id' => $site->id, 'circuit_id' => 'OLD-1', 'monitoring_enabled' => false,
            'monitoring_paused_at' => now()->subDays(20)]);
        // One day down while it was still in service; and an alert left open at the pause.
        \App\Models\CircuitAlert::create(['circuit_id' => $old->id, 'type' => 'down', 'started_at' => now()->subDays(25), 'ended_at' => now()->subDays(24)]);
        \App\Models\CircuitAlert::create(['circuit_id' => $old->id, 'type' => 'down', 'started_at' => now()->subDays(20)->subHour(), 'ended_at' => null]);
        // Paused before the window began: nothing to show.
        \App\Models\Circuit::factory()->create(['site_id' => $site->id, 'circuit_id' => 'ANCIENT', 'monitoring_enabled' => false, 'monitoring_paused_at' => now()->subDays(200)]);
        $viewer = User::factory()->create();

        $plain = $this->actingAs($viewer)->getJson('/api/reports/circuit-availability?range=30d')->assertOk();
        $this->assertSame(['NEW-1'], array_column($plain->json('rows'), 'name'));

        $res = $this->actingAs($viewer)->getJson('/api/reports/circuit-availability?range=30d&include_replaced=1')->assertOk();
        $rows = collect($res->json('rows'))->keyBy('name');
        $this->assertEqualsCanonicalizing(['NEW-1', 'OLD-1'], $rows->keys()->all());
        $this->assertStringContainsString('Replaced. Measured until Nov 25, 2026', $rows['OLD-1']['measured']);
        // 10 days measured, 1 day + 1 hour down: not the 20 days an open alert would add.
        $this->assertEqualsWithDelta(1500, $rows['OLD-1']['downtime_min'], 1);
        $this->assertEqualsWithDelta(89.583, $rows['OLD-1']['uptime_pct'], 0.01);
        $this->assertSame('Whole period', $rows['NEW-1']['measured']);
        // The fleet KPIs still describe circuits in service only.
        $this->assertSame('1', collect($res->json('summary'))->firstWhere('label', 'Entities')['value']);
        \Carbon\Carbon::setTestNow();
    }

    public function test_pausing_a_circuit_records_when(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $c = \App\Models\Circuit::factory()->create(['monitoring_enabled' => true]);

        $this->actingAs($admin)->postJson("/api/circuits/{$c->id}/monitoring", ['enabled' => false])->assertOk();
        $this->assertNotNull($c->fresh()->monitoring_paused_at);
        $this->actingAs($admin)->postJson("/api/circuits/{$c->id}/monitoring", ['enabled' => true])->assertOk();
        $this->assertNull($c->fresh()->monitoring_paused_at);
    }
}
