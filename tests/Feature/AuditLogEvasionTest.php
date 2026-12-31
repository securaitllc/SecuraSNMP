<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Circuit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogEvasionTest extends TestCase
{
    use RefreshDatabase;

    /** A malformed extra field must not let a change skip the audit trail. */
    public function test_invalid_utf8_input_is_still_audited(): void
    {
        $user = User::factory()->create(['role' => 'helpdesk']);
        $circuit = Circuit::factory()->create();

        $this->actingAs($user)->post(
            "/api/circuits/{$circuit->id}/watch",
            ['note' => 'test', 'junk' => "\xff", "bad\xff" => 'x'],
            ['Accept' => 'application/json'],
        )->assertOk();

        $this->assertSame(1, AuditLog::where('action', 'api.write')->count());
    }

    /** Session-style names are hidden, and webhook addresses stay hidden. */
    public function test_session_and_webhook_fields_are_redacted(): void
    {
        $user = User::factory()->create(['role' => 'helpdesk']);
        $circuit = Circuit::factory()->create();

        $this->actingAs($user)->postJson("/api/circuits/{$circuit->id}/watch", [
            'session_id' => 'SECRET-1', 'jwt' => 'SECRET-2', 'webhook_url' => 'SECRET-3',
        ])->assertOk();

        $this->assertStringNotContainsString('SECRET', json_encode(AuditLog::where('action', 'api.write')->sole()->changes));
    }

    /** 1e999 decodes to INF, which JSON cannot store; the row must survive it. */
    public function test_an_out_of_range_number_is_still_audited(): void
    {
        $user = User::factory()->create(['role' => 'helpdesk']);
        $circuit = Circuit::factory()->create();

        $this->actingAs($user)->call(
            'POST', "/api/circuits/{$circuit->id}/watch", [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            '{"note":"test","x":1e999}',
        )->assertOk();

        $row = AuditLog::where('action', 'api.write')->sole();
        $this->assertSame('[not a number]', $row->changes['x']);
    }

    /** A path longer than the column must be clipped, not lose the row. */
    public function test_an_over_long_path_is_clipped(): void
    {
        $user = User::factory()->create(['role' => 'helpdesk']);
        $circuit = Circuit::factory()->create();
        // A zero-padded id still resolves to the same record.
        $id = str_pad((string) $circuit->id, 300, '0', STR_PAD_LEFT);

        $this->actingAs($user)->postJson("/api/circuits/{$id}/watch", ['note' => 'test'])->assertOk();

        $this->assertSame(255, mb_strlen(AuditLog::where('action', 'api.write')->sole()->path));
    }
}
