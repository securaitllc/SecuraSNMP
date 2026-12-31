<?php

namespace Tests\Feature;

use App\Jobs\DeliverAlertNotification;
use App\Models\Device;
use App\Models\Rma;
use App\Models\Site;
use App\Models\User;
use App\Services\RmaWatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * An RMA is easy to open and easy to forget: the failed unit stays on a shelf and
 * the vendor bills for it, or the replacement goes in and the record never says so.
 */
class RmaTest extends TestCase
{
    use RefreshDatabase;

    private function switch(string $serial = 'AA0000000001'): Device
    {
        return Device::factory()->create([
            'site_id' => Site::factory()->create(['name' => 'Test Branch'])->id, 'name' => 'XX0001-SC900SWA001',
            'vendor' => 'juniper', 'role' => 'switch', 'model' => 'EX2300-48P', 'serial_number' => $serial,
        ]);
    }

    private function analyst(): User
    {
        return User::factory()->create(['role' => 'analyst', 'name' => 'Ana Lyst']);
    }

    private function open(Device $device, array $more = []): Rma
    {
        $id = $this->actingAs($this->analyst())->postJson('/api/rmas', [
            'device_id' => $device->id, 'item' => $device->name, 'reason' => 'PoE controller dead after voltage injection',
        ] + $more)->assertCreated()->json('id');

        return Rma::findOrFail($id);
    }

    public function test_opening_one_from_a_device_takes_its_site_model_and_serial(): void
    {
        $device = $this->switch();

        $rma = $this->open($device, ['case_number' => '2026-1228-000111']);

        $this->assertSame([$device->site_id, 'juniper', 'EX2300-48P', 'AA0000000001', 'case_opened'],
            [$rma->site_id, $rma->vendor, $rma->model, $rma->failed_serial, $rma->status]);
        $this->assertSame('case_opened', $rma->events()->sole()->status);
    }

    public function test_a_viewer_can_read_but_not_change(): void
    {
        $rma = $this->open($this->switch());
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->getJson('/api/rmas')->assertOk()->assertJsonPath('counts.open', 1);
        $this->actingAs($viewer)->putJson("/api/rmas/{$rma->id}", ['status' => 'closed'])->assertForbidden();
        $this->actingAs($viewer)->postJson('/api/rmas', ['item' => 'x', 'reason' => 'y'])->assertForbidden();
    }

    public function test_each_step_is_stamped_and_written_to_the_timeline(): void
    {
        $rma = $this->open($this->switch());
        $user = $this->analyst();

        $this->actingAs($user)->putJson("/api/rmas/{$rma->id}", ['status' => 'replacement_shipped', 'rma_number' => 'R200012345', 'outbound_carrier' => 'fedex', 'outbound_tracking' => '123456789012'])->assertOk();
        $this->actingAs($user)->putJson("/api/rmas/{$rma->id}", ['status' => 'replacement_received', 'note' => 'Box at the front desk'])
            ->assertOk()->assertJsonPath('events.0.note', 'Box at the front desk')->assertJsonPath('events.0.user_name', 'Ana Lyst');

        $rma->refresh();
        $this->assertNotNull($rma->received_at);
        $this->assertSame('R200012345', $rma->rma_number);
        $this->assertSame(3, $rma->events()->count());
    }

    public function test_the_failed_unit_is_chased_once_the_replacement_is_here(): void
    {
        Queue::fake();
        $rma = $this->open($this->switch());
        RmaWatch::move($rma, 'replacement_received', null, 'test', null, Carbon::parse('2026-12-01 10:00'));

        // Ten days by default, counted from arrival.
        $this->assertSame([], RmaWatch::attention($rma, Carbon::parse('2026-12-03 10:00')));
        $this->assertSame('return_due', RmaWatch::attention($rma, Carbon::parse('2026-12-09 10:00'))[0]['kind']);
        $late = Carbon::parse('2026-12-13 10:00');
        $this->assertSame('return_overdue', RmaWatch::attention($rma, $late)[0]['kind']);

        // Said once, not every pass.
        $watch = new RmaWatch;
        $first = $watch->reconcile($late);
        $second = $watch->reconcile($late->copy()->addHour());
        $this->assertSame([2, 0], [$first['notified'], $second['notified']]); // overdue + arrived-but-not-installed
        Queue::assertPushed(DeliverAlertNotification::class, 2);

        // Shipped back: nothing left to chase.
        RmaWatch::move($rma, 'return_shipped', null, 'test', null, $late);
        $this->assertSame([], RmaWatch::attention($rma->fresh(), $late->copy()->addDays(30)));
    }

    public function test_the_vendors_own_return_date_wins(): void
    {
        $rma = $this->open($this->switch(), ['return_due_on' => '2026-12-05']);
        RmaWatch::move($rma, 'installed', null, 'test', null, Carbon::parse('2026-12-01 10:00'));

        $this->assertSame('return_overdue', RmaWatch::attention($rma, Carbon::parse('2026-12-06 09:00'))[0]['kind']);
    }

    public function test_an_rma_that_sits_in_one_status_is_called_stalled(): void
    {
        $rma = $this->open($this->switch());
        $opened = $rma->status_changed_at;

        $this->assertSame([], RmaWatch::attention($rma, $opened->copy()->addDays(2)));
        $this->assertSame('stalled', RmaWatch::attention($rma, $opened->copy()->addDays(4))[0]['kind']);
    }

    public function test_the_replacement_serial_showing_up_on_the_device_marks_it_installed(): void
    {
        $device = $this->switch();
        $rma = $this->open($device, ['replacement_serial' => 'bb0000000002']);
        $watch = new RmaWatch;

        $this->assertSame(0, $watch->reconcile()['installed']);

        $device->update(['serial_number' => 'BB0000000002']);
        $this->assertSame(1, $watch->reconcile()['installed']);

        $rma->refresh();
        $this->assertSame('installed', $rma->status);
        $this->assertNotNull($rma->installed_at);
        $this->assertSame('Nodus', $rma->events()->first()->user_name);
        $this->assertStringContainsString('BB0000000002', $rma->events()->first()->note);
    }

    public function test_a_serial_that_is_no_longer_the_failed_one_is_taken_as_the_replacement(): void
    {
        $device = $this->switch();
        $rma = $this->open($device);

        // As the identity poller records a swap: the old serial is kept as the previous one.
        $device->forceFill(['serial_number' => 'CC0000000003', 'previous_serial_number' => 'AA0000000001'])->save();
        (new RmaWatch)->reconcile();

        $rma->refresh();
        $this->assertSame(['installed', 'CC0000000003'], [$rma->status, $rma->replacement_serial]);
    }

    public function test_an_rma_for_a_part_is_not_marked_installed_by_the_chassis_serial(): void
    {
        // The switch never reported the power supply's serial, so "it no longer
        // reports the failed serial" says nothing about the part.
        $device = $this->switch();
        $rma = $this->open($device, ['item' => 'Power supply, slot 1', 'failed_serial' => 'PS0000000111']);

        $this->assertSame(0, (new RmaWatch)->reconcile()['installed']);

        $rma->refresh();
        $this->assertSame('case_opened', $rma->status);
        $this->assertNull($rma->replacement_serial);
        $this->assertNull($rma->installed_at);
    }

    public function test_an_rma_a_person_moved_past_installed_is_not_pulled_back(): void
    {
        $device = $this->switch();
        $rma = $this->open($device, ['replacement_serial' => 'BB0000000002']);
        $device->update(['serial_number' => 'BB0000000002']);
        $watch = new RmaWatch;
        $this->assertSame(1, $watch->reconcile()['installed']);
        $this->actingAs($this->analyst())->putJson("/api/rmas/{$rma->id}", ['status' => 'return_shipped'])->assertOk();

        $this->assertSame(0, $watch->reconcile()['installed']);
        $this->assertSame('return_shipped', $rma->fresh()->status);
    }

    public function test_a_status_that_cannot_be_written_to_the_timeline_is_not_kept(): void
    {
        $device = $this->switch();
        $rma = $this->open($device, ['replacement_serial' => 'BB0000000002']);
        $device->update(['serial_number' => 'BB0000000002']);
        \App\Models\RmaEvent::creating(fn () => throw new \RuntimeException('timeline write failed'));

        try {
            (new RmaWatch)->reconcile();
            $this->fail('the failed write should surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('timeline write failed', $e->getMessage());
        } finally {
            \App\Models\RmaEvent::flushEventListeners();
        }

        $this->assertSame('case_opened', $rma->fresh()->status, 'status and timeline entry are written together or not at all');
    }

    public function test_a_device_that_reports_no_serial_proves_nothing(): void
    {
        $device = $this->switch();
        $rma = $this->open($device);

        $device->update(['serial_number' => null]);
        (new RmaWatch)->reconcile();

        $this->assertSame('case_opened', $rma->fresh()->status);
    }

    public function test_an_item_nodus_does_not_manage_can_be_tracked(): void
    {
        $this->actingAs($this->analyst())->postJson('/api/rmas', [
            'item' => 'Access point, front office', 'vendor' => 'Juniper Mist', 'reason' => 'No power LED', 'failed_serial' => 'AP000111',
        ])->assertCreated()->assertJsonPath('device_id', null)->assertJsonPath('status', 'case_opened');
    }
}
