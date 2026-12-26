<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DirectoryContactRefreshTest extends TestCase
{
    use RefreshDatabase;

    private function center(array $over = []): array
    {
        return $over + [
            'serviceCenterNumber' => '11',
            'serviceCenterName' => 'Leesburg',
            'phoneNumber' => '352-787-0000',
            'fax' => '352-787-0001',
            'employees' => [
                ['name' => 'Ana Ruiz', 'title' => 'General Manager', 'directNumber' => '352-111-1111', 'mobileNumber' => null, 'extension' => '401101'],
                ['name' => 'Sam Lee', 'title' => 'Office Manager', 'directNumber' => null, 'mobileNumber' => null, 'extension' => '401100'],
                ['name' => 'Tom Pest', 'title' => 'Service Manager - Pest', 'directNumber' => '352-333-3333', 'mobileNumber' => null, 'extension' => '401104'],
                ['name' => 'Joe Plain', 'title' => 'Service Manager', 'directNumber' => '352-222-2222', 'mobileNumber' => '352-999-9999', 'extension' => '401103'],
            ],
        ];
    }

    private function site(array $over = []): Site
    {
        return Site::create($over + [
            'name' => '#011 Leesburg FL', 'site_number' => '011', 'address' => '1 Main St',
            'main_phone' => '(352) 787-0000', 'fax' => '352-787-0001',
            'gm_name' => 'Old Manager', 'gm_phone' => '352-000-0000', 'gm_ext' => '401101',
            'om_name' => 'SAM LEE', 'om_ext' => '401100',
            'sm_name' => 'Gone Person', 'sm_phone' => '352-555-5555',
            'access_hours' => '7:00 AM to 4:00 PM local time',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_the_preview_lists_the_differences_and_writes_nothing(): void
    {
        $site = $this->site();

        $r = $this->actingAs($this->admin())->postJson('/api/sites/contacts/refresh', ['centers' => [$this->center()]])->assertOk();

        $r->assertJsonPath('applied', false)->assertJsonPath('matched', 1)->assertJsonPath('sites_changed', 1);
        $fields = collect($r->json('changes.0.fields'))->keyBy('field');
        $this->assertSame('Ana Ruiz', $fields['gm_name']['to']);
        $this->assertSame('Old Manager', $fields['gm_name']['from']);
        // Same number written another way, and the same name in another case, are not changes.
        $this->assertFalse($fields->has('main_phone'));
        $this->assertFalse($fields->has('om_name'));
        $this->assertSame('Old Manager', $site->fresh()->gm_name);
    }

    public function test_apply_updates_contacts_only(): void
    {
        $site = $this->site();

        $this->actingAs($this->admin())->postJson('/api/sites/contacts/refresh', ['centers' => [$this->center()], 'apply' => true])
            ->assertOk()->assertJsonPath('applied', true);

        $site->refresh();
        $this->assertSame('Ana Ruiz', $site->gm_name);
        $this->assertSame('352-111-1111', $site->gm_phone);
        // Several service managers: the plain title wins over Pest; mobile wins over direct.
        $this->assertSame('Joe Plain', $site->sm_name);
        $this->assertSame('352-999-9999', $site->sm_phone);
        $this->assertSame('401103', $site->sm_ext);
        // Nothing but contacts moved.
        $this->assertSame('#011 Leesburg FL', $site->name);
        $this->assertSame('1 Main St', $site->address);
        $this->assertSame('7:00 AM to 4:00 PM local time', $site->access_hours);
    }

    public function test_a_role_the_directory_no_longer_lists_is_cleared(): void
    {
        $site = $this->site();
        $center = $this->center();
        $center['employees'] = array_values(array_filter($center['employees'], fn ($e) => ! str_starts_with($e['title'], 'Service')));

        $this->actingAs($this->admin())->postJson('/api/sites/contacts/refresh', ['centers' => [$center], 'apply' => true])
            ->assertOk()->assertJsonPath('roles_cleared', 1);

        $site->refresh();
        $this->assertNull($site->sm_name);
        $this->assertNull($site->sm_phone);
    }

    public function test_with_no_plain_service_manager_the_first_listed_is_kept(): void
    {
        $site = $this->site();
        $center = $this->center();
        $center['employees'][3]['title'] = 'Service Manager: Lawn';

        $this->actingAs($this->admin())->postJson('/api/sites/contacts/refresh', ['centers' => [$center], 'apply' => true])->assertOk();

        $this->assertSame('Tom Pest', $site->fresh()->sm_name);
    }

    public function test_a_center_with_no_site_creates_nothing(): void
    {
        $this->site();

        $this->actingAs($this->admin())->postJson('/api/sites/contacts/refresh', ['centers' => [$this->center(['serviceCenterNumber' => '77'])], 'apply' => true])
            ->assertOk()->assertJsonPath('matched', 0)->assertJsonPath('unmatched_centers', 1)->assertJsonPath('sites_changed', 0);

        $this->assertSame(1, Site::count());
        $this->assertSame('Old Manager', Site::first()->gm_name);
    }

    public function test_a_list_that_would_strip_most_managers_is_refused(): void
    {
        $site = $this->site();

        // The directory answered without its people: every role would be cleared.
        $this->actingAs($this->admin())->postJson('/api/sites/contacts/refresh', ['centers' => [$this->center(['employees' => []])], 'apply' => true])
            ->assertStatus(422);

        $this->assertSame('Old Manager', $site->fresh()->gm_name);
    }

    public function test_the_refresh_is_due_from_the_first_friday_until_it_is_applied(): void
    {
        $this->site();
        $admin = $this->admin();

        // December 2026: the 1st is a Tuesday, so the first Friday is the 4th.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-03 12:00', 'America/New_York'));
        $this->assertFalse(\App\Models\SiteContactRefresh::isDue());

        $this->travelTo(\Carbon\Carbon::parse('2026-12-04 10:00', 'America/New_York'));
        $this->assertTrue(\App\Models\SiteContactRefresh::isDue());
        $this->actingAs($admin)->getJson('/api/sites/contacts/status')->assertOk()->assertJsonPath('due', true)->assertJsonPath('last_at', null);

        // A preview is not a refresh.
        $this->actingAs($admin)->postJson('/api/sites/contacts/refresh', ['centers' => [$this->center()]])->assertOk();
        $this->assertTrue(\App\Models\SiteContactRefresh::isDue());

        $this->actingAs($admin)->postJson('/api/sites/contacts/refresh', ['centers' => [$this->center()], 'apply' => true])->assertOk();
        $this->assertFalse(\App\Models\SiteContactRefresh::isDue());
        $this->actingAs($admin)->getJson('/api/sites/contacts/status')->assertOk()->assertJsonPath('due', false)->assertJsonPath('last_by', $admin->name);

        // Next month it comes due again: on Friday January 1st itself.
        $this->travelTo(\Carbon\Carbon::parse('2027-01-01 09:30', 'America/New_York'));
        $this->assertTrue(\App\Models\SiteContactRefresh::isDue());
    }

    public function test_the_reminder_goes_out_once_a_month_in_working_hours(): void
    {
        $admin = $this->admin();
        $cmd = app(\App\Console\Commands\RemindContactRefresh::class);
        $at = fn (string $t) => \Carbon\CarbonImmutable::parse($t, 'America/New_York');

        $this->assertFalse($cmd->remind($at('2026-12-03 10:00')), 'before the first Friday');
        $this->assertFalse($cmd->remind($at('2026-12-04 07:00')), 'before working hours');
        $this->assertTrue($cmd->remind($at('2026-12-04 09:05')));
        $this->assertFalse($cmd->remind($at('2026-12-04 09:20')), 'only once');
        $this->assertFalse($cmd->remind($at('2026-12-11 10:00')), 'not again the week after');
        $this->assertSame(1, \App\Models\SiteContactRefresh::where('kind', 'reminded')->count());

        // A month already refreshed gets no reminder.
        $this->travelTo($at('2027-01-01 08:00'));
        \App\Models\SiteContactRefresh::create(['kind' => 'applied', 'user_id' => $admin->id, 'user_name' => $admin->name]);
        $this->assertFalse($cmd->remind($at('2027-01-01 10:00')));
    }

    public function test_only_an_admin_may_refresh_contacts(): void
    {
        $this->site();

        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))
            ->postJson('/api/sites/contacts/refresh', ['centers' => [$this->center()], 'apply' => true])->assertForbidden();
    }
}
