<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReplacedDevicesGateTest extends TestCase
{
    use RefreshDatabase;

    /** The list names shared SSH profiles and their login, so it is admin-only. */
    public function test_replaced_devices_are_admin_only(): void
    {
        foreach (['viewer', 'helpdesk', 'analyst'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))
                ->getJson('/api/devices/replaced')->assertForbidden();
        }

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson('/api/devices/replaced')->assertOk();
    }
}
