<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Help Desk role: first-line troubleshooting (ping, traceroute, SNMP test) and a
 * troubleshooting log on circuits and devices. Nothing else opens up: the deeper
 * tools stay admin, the tool target is pinned to the device, and ack/clear/dispatch
 * stay analyst.
 *
 * "Allowed" on a tool is shown by reaching the next check: an invalid target answers
 * 422 from validation instead of 403 from the gate, without spawning a process.
 */
class HelpDeskTroubleshootTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = Site::factory()->create();
    }

    private function device(): Device
    {
        return Device::factory()->create(['site_id' => $this->site->id, 'ip_address' => '10.10.3.1', 'vendor' => 'juniper']);
    }

    private function helpDesk(): User
    {
        return User::factory()->create(['role' => 'helpdesk', 'name' => 'Dana Help']);
    }

    public function test_a_viewer_is_refused_the_tools(): void
    {
        $device = $this->device();

        foreach (['ping', 'traceroute', 'snmptest'] as $tool) {
            $this->actingAs(User::factory()->create(['role' => 'viewer']))
                ->postJson("/api/devices/{$device->id}/tools/{$tool}", ['target' => 'nope'])
                ->assertForbidden();
        }
    }

    public function test_help_desk_passes_the_gate_for_ping_traceroute_and_snmp_test(): void
    {
        $device = $this->device();
        $user = $this->helpDesk();

        foreach (['ping', 'traceroute', 'snmptest'] as $tool) {
            $this->actingAs($user)
                ->postJson("/api/devices/{$device->id}/tools/{$tool}", ['target' => 'nope'])
                ->assertStatus(422)
                ->assertJsonValidationErrors('target');
        }
    }

    public function test_the_deeper_tools_stay_admin_only(): void
    {
        $device = $this->device();

        foreach (['helpdesk', 'analyst'] as $role) {
            foreach (['snmpwalk', 'fortisdwan'] as $tool) {
                $this->actingAs(User::factory()->create(['role' => $role]))
                    ->postJson("/api/devices/{$device->id}/tools/{$tool}", ['interface' => 'ge-0/0/1'])
                    ->assertForbidden();
            }
        }
        // The cable test follows the "tests" option, which the help desk does not hold.
        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))
            ->postJson("/api/devices/{$device->id}/tools/tdr", ['interface' => 'ge-0/0/1'])->assertForbidden();
    }

    public function test_help_desk_cannot_aim_ping_at_another_host(): void
    {
        $device = $this->device();

        $this->actingAs($this->helpDesk())
            ->postJson("/api/devices/{$device->id}/tools/ping", ['target' => '192.0.2.1'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '10.10.3.1'));
    }

    public function test_an_analyst_has_the_tools(): void
    {
        $device = $this->device();

        $this->actingAs(User::factory()->create(['role' => 'analyst']))
            ->postJson("/api/devices/{$device->id}/tools/ping", ['target' => 'nope'])
            ->assertStatus(422);
    }

    public function test_help_desk_cannot_ack_clear_or_dispatch(): void
    {
        $circuit = Circuit::factory()->create(['site_id' => $this->site->id]);
        $user = $this->helpDesk();

        foreach (['acknowledge', 'clear', 'dispatch', 'isp-ticket'] as $action) {
            $this->actingAs($user)->postJson("/api/circuits/{$circuit->id}/{$action}", [])->assertForbidden();
        }
    }

    public function test_help_desk_adds_a_note_on_a_circuit_and_a_device(): void
    {
        $circuit = Circuit::factory()->create(['site_id' => $this->site->id, 'circuit_id' => 'CKT-77']);
        $device = $this->device();
        $user = $this->helpDesk();

        $this->actingAs($user)->postJson("/api/circuits/{$circuit->id}/notes", ['body' => '  Rebooted the cable modem, link back after 4 min.  '])
            ->assertCreated()
            ->assertJsonPath('body', 'Rebooted the cable modem, link back after 4 min.')
            ->assertJsonPath('author', 'Dana Help');
        $this->actingAs($user)->postJson("/api/devices/{$device->id}/notes", ['body' => 'Reseated the uplink.'])->assertCreated();

        $this->assertSame(['Rebooted the cable modem, link back after 4 min.'],
            array_column($this->actingAs($user)->getJson("/api/circuits/{$circuit->id}/notes")->assertOk()->json(), 'body'));
        $this->assertSame(['Reseated the uplink.'],
            array_column($this->actingAs($user)->getJson("/api/devices/{$device->id}/notes")->assertOk()->json(), 'body'));

        // The site timeline carries both, saying what each is on.
        $site = collect($this->actingAs($user)->getJson("/api/sites/{$this->site->id}/notes")->assertOk()->json());
        $this->assertCount(2, $site);
        $this->assertSame('CKT-77', $site->firstWhere('circuit_id', $circuit->id)['circuit']);
        $this->assertSame($device->name, $site->firstWhere('device_id', $device->id)['device']);
    }

    public function test_a_viewer_reads_notes_but_cannot_add_one(): void
    {
        $circuit = Circuit::factory()->create(['site_id' => $this->site->id]);
        $this->actingAs($this->helpDesk())->postJson("/api/circuits/{$circuit->id}/notes", ['body' => 'Rebooted the ONT.']);

        $viewer = User::factory()->create(['role' => 'viewer']);
        $this->actingAs($viewer)->getJson("/api/circuits/{$circuit->id}/notes")->assertOk()->assertJsonCount(1);
        $this->actingAs($viewer)->postJson("/api/circuits/{$circuit->id}/notes", ['body' => 'x'])->assertForbidden();
    }

    public function test_a_note_needs_text_and_is_bounded(): void
    {
        $circuit = Circuit::factory()->create(['site_id' => $this->site->id]);
        $user = $this->helpDesk();

        $this->actingAs($user)->postJson("/api/circuits/{$circuit->id}/notes", ['body' => ''])->assertJsonValidationErrors('body');
        $this->actingAs($user)->postJson("/api/circuits/{$circuit->id}/notes", ['body' => str_repeat('a', 2001)])->assertJsonValidationErrors('body');
    }

    public function test_an_admin_can_create_a_help_desk_user_but_an_analyst_cannot(): void
    {
        $payload = ['name' => 'HD', 'email' => 'hd@example.com', 'password' => 'Str0ng!Passw0rd#2026', 'role' => 'helpdesk', 'is_active' => true];

        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson('/api/users', $payload)
            ->assertCreated()->assertJsonPath('role', 'helpdesk');
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->postJson('/api/users', ['email' => 'hd2@example.com'] + $payload)
            ->assertForbidden();
    }

    public function test_a_wallboard_account_stays_locked_out(): void
    {
        $device = $this->device();

        $this->actingAs(User::factory()->create(['role' => 'display']))
            ->postJson("/api/devices/{$device->id}/notes", ['body' => 'x'])
            ->assertForbidden();
    }
}
