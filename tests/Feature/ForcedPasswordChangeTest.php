<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A password an administrator typed for someone is known to two people. The account's
 * owner has to replace it before the account can do anything.
 */
class ForcedPasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function create(array $over = []): User
    {
        $this->actingAs($this->admin())->postJson('/api/users', $over + [
            'name' => 'New Person', 'email' => 'new.person@example.com', 'password' => 'Temporary-Pass-1',
            'role' => 'viewer', 'is_active' => true,
        ])->assertCreated();
        // The session remembers the administrator's password fingerprint; the next
        // request is a different person in a different browser.
        $this->flushSession();

        $user = User::where('email', $over['email'] ?? 'new.person@example.com')->firstOrFail();
        // Stands in for the sign-in itself: a session with no login time is ended as over-age.
        $user->forceFill(['last_login_at' => now()])->save();

        return $user;
    }

    public function test_a_new_account_must_change_its_password(): void
    {
        $user = $this->create();

        $this->assertTrue($user->must_change_password);
        $this->actingAs($user)->getJson('/api/user')->assertOk()->assertJsonPath('must_change_password', true);
    }

    public function test_nothing_else_works_until_the_password_is_changed(): void
    {
        $user = $this->create();

        $this->actingAs($user)->getJson('/api/dashboard')->assertForbidden()->assertJsonPath('password_change_required', true);
        $this->actingAs($user)->getJson('/api/devices')->assertForbidden();
        $this->actingAs($user)->getJson('/api/2fa/status')->assertForbidden();
    }

    public function test_changing_the_password_opens_the_account(): void
    {
        $user = $this->create();

        $this->actingAs($user)->postJson('/api/password', [
            'current_password' => 'Temporary-Pass-1', 'password' => 'My-Own-Secret-22', 'password_confirmation' => 'My-Own-Secret-22',
        ])->assertOk();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check('My-Own-Secret-22', $user->fresh()->password));
        $this->actingAs($user->fresh())->getJson('/api/dashboard')->assertOk();
    }

    public function test_the_same_password_does_not_count_as_a_change(): void
    {
        $user = $this->create();

        $this->actingAs($user)->postJson('/api/password', [
            'current_password' => 'Temporary-Pass-1', 'password' => 'Temporary-Pass-1', 'password_confirmation' => 'Temporary-Pass-1',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertTrue($user->fresh()->must_change_password);
    }

    public function test_a_password_reset_by_an_administrator_must_be_changed_too(): void
    {
        $user = User::factory()->create(['role' => 'viewer']);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->putJson("/api/users/{$user->id}", [
            'name' => $user->name, 'email' => $user->email, 'role' => 'viewer', 'is_active' => true, 'password' => 'Reset-By-Admin-33',
        ])->assertOk()->assertJsonPath('must_change_password', true);
    }

    public function test_editing_an_account_without_touching_its_password_changes_nothing(): void
    {
        $user = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($this->admin())->putJson("/api/users/{$user->id}", [
            'name' => 'Renamed', 'email' => $user->email, 'role' => 'viewer', 'is_active' => true,
        ])->assertOk();

        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_existing_accounts_are_not_affected(): void
    {
        $user = User::factory()->create(['role' => 'analyst']);

        $this->assertFalse((bool) $user->fresh()->must_change_password);
        $this->actingAs($user)->getJson('/api/dashboard')->assertOk();
    }

    public function test_a_wall_display_account_is_never_asked(): void
    {
        // Nobody types a password on the TV; a prompt there would leave the wall dark.
        $tv = $this->create(['email' => 'wall@example.com', 'role' => 'display']);

        $this->assertFalse($tv->must_change_password);
    }

    public function test_a_new_account_that_also_needs_two_factor_can_get_through_both(): void
    {
        // The three accounts created the day this shipped could not sign in at all:
        // the password change was refused for want of two-factor, and two-factor
        // setup was refused for want of the password change.
        $user = $this->create(['email' => 'both@example.com', 'mfa_required' => true]);
        $this->assertTrue($user->mustUseTwoFactor());

        // Step 1: only the password change is open.
        $this->actingAs($user)->getJson('/api/2fa/status')->assertForbidden()->assertJsonPath('password_change_required', true);
        $this->actingAs($user)->postJson('/api/password', [
            'current_password' => 'Temporary-Pass-1', 'password' => 'My-Own-Secret-22', 'password_confirmation' => 'My-Own-Secret-22',
        ])->assertOk();

        // Step 2: now two-factor setup is open, and the rest still is not.
        $user = $user->fresh();
        $this->actingAs($user)->getJson('/api/2fa/status')->assertOk();
        $this->actingAs($user)->postJson('/api/2fa/enroll')->assertOk();
        $this->actingAs($user)->getJson('/api/dashboard')->assertForbidden()->assertJsonPath('mfa_setup_required', true);
    }

    public function test_the_two_factor_gate_still_blocks_a_password_change_once_the_password_is_the_users_own(): void
    {
        // The exception is for the forced first change only.
        $user = User::factory()->create(['role' => 'viewer', 'mfa_required' => true, 'must_change_password' => false]);

        $this->actingAs($user)->postJson('/api/password', [
            'current_password' => 'password', 'password' => 'My-Own-Secret-22', 'password_confirmation' => 'My-Own-Secret-22',
        ])->assertForbidden()->assertJsonPath('mfa_setup_required', true);
    }
}
