<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LastSuperAdminGuardTest extends TestCase
{
    use RefreshDatabase;

    private function super(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['role' => 'super_admin', 'is_active' => true]);
    }

    private function body(User $user, array $over = []): array
    {
        return $over + ['name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'is_active' => true];
    }

    public function test_the_last_super_admin_cannot_demote_themselves(): void
    {
        $only = $this->super();

        $this->actingAs($only)->putJson("/api/users/{$only->id}", $this->body($only, ['role' => 'admin']))
            ->assertStatus(422);

        $this->assertSame('super_admin', $only->fresh()->role);
    }

    public function test_an_inactive_super_admin_does_not_count_as_a_spare(): void
    {
        $only = $this->super();
        $this->super(['is_active' => false]);

        $this->actingAs($only)->putJson("/api/users/{$only->id}", $this->body($only, ['role' => 'admin']))
            ->assertStatus(422);
    }

    public function test_with_a_second_active_super_admin_the_change_is_allowed(): void
    {
        $one = $this->super();
        $two = $this->super();

        $this->actingAs($one)->putJson("/api/users/{$two->id}", $this->body($two, ['role' => 'admin']))->assertOk();
        $this->assertSame('admin', $two->fresh()->role);

        // $one is now the last: it can be neither deactivated nor deleted nor demoted.
        $this->actingAs($one)->putJson("/api/users/{$one->id}", $this->body($one, ['role' => 'viewer']))->assertStatus(422);
        $this->assertSame('super_admin', $one->fresh()->role);
    }

    public function test_the_last_active_super_admin_cannot_be_deactivated_or_deleted_by_a_stale_peer(): void
    {
        $last = $this->super();
        // A peer whose account was switched off after it signed in.
        $stale = $this->super(['is_active' => false]);

        $this->actingAs($stale)->putJson("/api/users/{$last->id}", $this->body($last, ['is_active' => false]));
        $this->assertTrue($last->fresh()->is_active);

        $this->actingAs($stale)->deleteJson("/api/users/{$last->id}");
        $this->assertNotNull($last->fresh());
    }

    public function test_an_ordinary_edit_of_the_last_super_admin_still_works(): void
    {
        $only = $this->super();

        $this->actingAs($only)->putJson("/api/users/{$only->id}", $this->body($only, ['name' => 'Renamed']))->assertOk();
        $this->assertSame('Renamed', $only->fresh()->name);
    }

    public function test_the_break_glass_two_factor_reset_ends_open_sessions(): void
    {
        $user = User::factory()->create(['email' => 'sc900@example.test', 'session_epoch' => 4, 'remember_token' => 'old-token']);

        $this->artisan('2fa:reset', ['email' => 'sc900@example.test'])->assertSuccessful();

        $this->assertSame(5, (int) $user->fresh()->session_epoch);
        $this->assertNotSame('old-token', $user->fresh()->remember_token);
    }
}
