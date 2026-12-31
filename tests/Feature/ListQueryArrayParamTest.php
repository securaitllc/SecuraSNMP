<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `q` is one search term. Sent as a list (?q[]=x) it used to reach a string cast
 * and answer 500; it is now refused as a bad request.
 */
class ListQueryArrayParamTest extends TestCase
{
    use RefreshDatabase;

    public static function endpoints(): array
    {
        return [
            'search' => ['/api/search'],
            'mac search' => ['/api/mac-addresses'],
            'alarm log' => ['/api/alarms/log'],
            'alert console' => ['/api/alerts'],
            'syslog' => ['/api/syslog'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_a_list_for_q_is_refused_not_a_crash(string $url): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        $this->actingAs($user)->getJson($url.'?q[]=x')
            ->assertStatus(422)
            ->assertJsonValidationErrors('q');

        $this->actingAs($user)->getJson($url.'?q=sc900')->assertOk();
    }
}
