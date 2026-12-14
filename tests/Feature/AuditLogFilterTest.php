<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogFilterTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $method, string $path, ?string $id): void
    {
        AuditLog::create(['action' => 'api.write', 'method' => $method, 'path' => $path, 'status' => 200,
            'target_type' => $id ? 'App\\Models\\Circuit' : null, 'target_id' => $id, 'changes' => ['circuit_id' => 'DSLT-x'], 'created_at' => now()]);
    }

    public function test_older_history_can_be_reached_by_target_or_path(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->row('PUT', 'api/circuits/138', '138');
        $this->row('POST', 'api/circuits/138/monitoring', '138');
        $this->row('PUT', 'api/circuits/1380', '1380');
        foreach (range(1, 210) as $i) {
            $this->row('GET', 'api/devices', null);
        }

        $this->actingAs($admin)->getJson('/api/audit-logs?target_type=Circuit&target_id=138')->assertOk()->assertJsonCount(2);
        $this->actingAs($admin)->getJson('/api/audit-logs?path=api/circuits/138')->assertOk()->assertJsonCount(2);
        $this->actingAs($admin)->getJson('/api/audit-logs')->assertOk()->assertJsonCount(200);
        $this->actingAs($admin)->getJson('/api/audit-logs?target_type=App%5CModels')->assertStatus(422);
        $this->actingAs(User::factory()->create(['role' => 'analyst']))->getJson('/api/audit-logs?target_id=138')->assertStatus(403);
    }
}
