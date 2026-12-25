<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\Site;
use App\Models\User;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Can this site drop its DIA?" The figure is the backup's downtime while the DIA
 * was up. Time both were down does not count against the backup, fleet-wide
 * artifacts are dropped, and a replaced modem on the same port is one path.
 */
class DiaBackupReportTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-12-04 17:00:00');
        CarbonImmutable::setTestNow($this->now);
        \Illuminate\Support\Carbon::setTestNow($this->now);
    }

    private function circuit(Site $site, string $type, array $attrs = []): Circuit
    {
        return Circuit::factory()->create(array_merge([
            'site_id' => $site->id, 'circuit_type' => $type, 'monitoring_enabled' => true,
            'isp_name' => $type === 'fiber' ? 'Lumen' : 'Spectrum',
            'wan_interface' => $type === 'fiber' ? 'wan1' : 'wan0',
            'created_at' => $this->now->subDays(120), 'updated_at' => $this->now->subDays(120),
        ], $attrs));
    }

    private function down(Circuit $c, string $start, int $minutes, string $cause = 'hard_down'): void
    {
        $s = CarbonImmutable::parse($start);
        CircuitAlert::create(['circuit_id' => $c->id, 'cause' => $cause, 'started_at' => $s, 'ended_at' => $s->addMinutes($minutes)]);
    }

    private function rows(): array
    {
        return collect((new ReportService)->generate('dia-backup', $this->now->subDay(), $this->now, [])['rows'])
            ->keyBy('site_name')->all();
    }

    public function test_only_backup_downtime_while_the_dia_was_up_counts(): void
    {
        $site = Site::factory()->create(['name' => '#049 Apopka FL']);
        $dia = $this->circuit($site, 'fiber');
        $cable = $this->circuit($site, 'cable');
        $this->down($cable, '2026-10-01 10:00', 180);          // DIA up: counts
        $this->down($cable, '2026-10-05 10:00', 60);           // DIA also down: does not
        $this->down($dia, '2026-10-05 09:50', 90);
        $this->down($cable, '2026-10-07 10:00', 30, 'packet_loss'); // degraded, not down

        $r = $this->rows()['#049 Apopka FL'];

        $this->assertSame(3.0, $r['prevented_hours']);
        $this->assertSame(1, $r['outages']);
        $this->assertSame(180, $r['longest_min']);
        $this->assertSame(1.0, $r['both_down_hours']);
        $this->assertSame(0.5, $r['degraded_hours']);
        $this->assertSame(9.1, $r['per_year_hours']);           // 3 h over 120 days
        $this->assertSame('Medium', $r['risk']);
        $this->assertSame('warning', $r['_tone']['risk']);
        $this->assertStringStartsWith('Weigh the cost', $r['decision']);
    }

    public function test_a_quiet_backup_is_a_candidate_never_called_safe(): void
    {
        $site = Site::factory()->create(['name' => '#193 Johnson City TN']);
        $this->circuit($site, 'fiber');
        $this->down($this->circuit($site, 'cable'), '2026-10-01 10:00', 20);

        $r = $this->rows()['#193 Johnson City TN'];

        $this->assertSame('Low', $r['risk']);
        $this->assertArrayNotHasKey('risk', $r['_tone']);
        $this->assertStringStartsWith('Candidate to drop the DIA', $r['decision']);
        $this->assertStringNotContainsStringIgnoringCase('safe', $r['decision']);
    }

    public function test_a_fleet_wide_artifact_is_not_held_against_the_backup(): void
    {
        $site = Site::factory()->create(['name' => '#014 Site']);
        $this->circuit($site, 'fiber');
        $cable = $this->circuit($site, 'cable');
        $this->down($cable, '2026-09-15 14:02', 600);
        foreach (range(1, 8) as $i) {
            $other = $this->circuit(Site::factory()->create(), $i % 2 ? 'fiber' : 'cable', ['isp_name' => $i % 2 ? 'Lumen' : 'Comcast', 'monitoring_enabled' => false]);
            $this->down($other, '2026-09-15 14:05', 30);
        }

        $this->assertSame(0.0, $this->rows()['#014 Site']['prevented_hours']);
    }

    public function test_a_replaced_modem_on_the_same_port_is_one_path(): void
    {
        $site = Site::factory()->create(['name' => '#107 GU Palm Harbor FL']);
        $this->circuit($site, 'fiber');
        $old = $this->circuit($site, 'cable', ['monitoring_enabled' => false, 'updated_at' => $this->now->subDays(60)]);
        $new = $this->circuit($site, 'cable', ['created_at' => $this->now->subDays(60), 'updated_at' => $this->now->subDays(60)]);
        $this->down($old, '2026-08-20 10:00', 60);
        $this->down($new, '2026-11-01 10:00', 60);

        $r = $this->rows()['#107 GU Palm Harbor FL'];

        // One port, two rows: either row down means the port is down. If they were
        // treated as two independent backups, neither outage would count.
        $this->assertSame(2.0, $r['prevented_hours']);
        $this->assertSame(120, $r['days']);
        $this->assertSame(0.0, $r['unmonitored_hours']);
        $this->assertStringContainsString('replaced', $r['backup']);
    }

    public function test_too_little_history_and_no_backup_make_no_call(): void
    {
        $young = Site::factory()->create(['name' => '#022 New Site']);
        $this->circuit($young, 'fiber', ['created_at' => $this->now->subDays(20)]);
        $this->circuit($young, 'cable', ['created_at' => $this->now->subDays(20)]);
        $alone = Site::factory()->create(['name' => '#887 Only DIA']);
        $this->circuit($alone, 'fiber');

        $rows = $this->rows();

        $this->assertSame('No call yet', $rows['#022 New Site']['risk']);
        $this->assertSame('muted', $rows['#022 New Site']['_tone']['risk']);
        $this->assertSame('No backup', $rows['#887 Only DIA']['risk']);
        $this->assertSame('critical', $rows['#887 Only DIA']['_tone']['risk']);
        $this->assertSame('—', $rows['#887 Only DIA']['per_year_hours']);
    }

    public function test_the_report_is_in_the_catalog_as_an_all_history_snapshot(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        $viewer = User::factory()->create(['role' => 'viewer']);
        $entry = collect($this->actingAs($viewer)->getJson('/api/reports/catalog')->assertOk()->json('reports'))->firstWhere('type', 'dia-backup');

        $this->assertSame('DIA vs Backup Circuit', $entry['label']);
        $this->assertFalse($entry['time_scoped']);
        $this->actingAs($viewer)->getJson('/api/reports/dia-backup')->assertOk();
    }

    public function test_history_is_read_at_most_a_year_back(): void
    {
        $site = Site::factory()->create(['name' => '#004 Old Site']);
        $this->circuit($site, 'fiber', ['created_at' => $this->now->subDays(700)]);
        $cable = $this->circuit($site, 'cable', ['created_at' => $this->now->subDays(700)]);
        $this->down($cable, $this->now->subDays(500)->toDateTimeString(), 600);
        $this->down($cable, $this->now->subDays(100)->toDateTimeString(), 60);

        $r = $this->rows()['#004 Old Site'];

        $this->assertSame(365, $r['days']);
        $this->assertSame(1.0, $r['prevented_hours']);
    }
}
