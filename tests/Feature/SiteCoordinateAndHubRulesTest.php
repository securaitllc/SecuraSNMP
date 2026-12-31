<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteCoordinateAndHubRulesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function fakeGeocoder(mixed $lat = 28.5, mixed $lng = -81.4): void
    {
        Http::fake([
            'geocoding.geo.census.gov/*' => Http::response(['result' => ['addressMatches' => [['coordinates' => ['x' => $lng, 'y' => $lat]]]]], 200),
            'nominatim.openstreetmap.org/*' => Http::response([], 200),
        ]);
    }

    public function test_a_site_cannot_be_its_own_hub(): void
    {
        $this->fakeGeocoder();
        $site = Site::factory()->create(['name' => 'SC900 Depot']);
        $hub = Site::factory()->create(['name' => 'SC901 Hub', 'site_type' => 'hub']);

        $this->actingAs($this->admin())
            ->putJson("/api/sites/{$site->id}", ['name' => 'SC900 Depot', 'hub_site_id' => $site->id])
            ->assertStatus(422)->assertJsonValidationErrors('hub_site_id');

        $this->actingAs($this->admin())
            ->putJson("/api/sites/{$site->id}", ['name' => 'SC900 Depot', 'hub_site_id' => $hub->id])
            ->assertOk();
        $this->assertSame($hub->id, $site->fresh()->hub_site_id);
    }

    public function test_an_edit_that_leaves_out_coordinates_keeps_the_stored_ones(): void
    {
        $this->fakeGeocoder();
        $site = Site::factory()->create(['name' => 'SC900 Depot', 'latitude' => 30.1, 'longitude' => -85.2]);

        $this->actingAs($this->admin())
            ->putJson("/api/sites/{$site->id}", ['name' => 'SC900 Depot', 'address' => '1 Invented Way'])
            ->assertOk();

        $this->assertSame(30.1, $site->fresh()->latitude);
        $this->assertSame(-85.2, $site->fresh()->longitude);
        Http::assertNothingSent();
    }

    public function test_typed_coordinates_are_never_replaced_even_a_zero(): void
    {
        $this->fakeGeocoder();

        $id = $this->actingAs($this->admin())
            ->postJson('/api/sites', ['name' => 'SC902 Buoy', 'address' => '1 Invented Way', 'latitude' => 0, 'longitude' => -81.9])
            ->assertCreated()->json('id');

        $this->assertSame(0.0, Site::find($id)->latitude);
        $this->assertSame(-81.9, Site::find($id)->longitude);
        Http::assertNothingSent();
    }

    public function test_a_blank_pair_is_still_filled_from_the_address(): void
    {
        $this->fakeGeocoder();

        $id = $this->actingAs($this->admin())
            ->postJson('/api/sites', ['name' => 'SC903 Yard', 'address' => '1 Invented Way'])
            ->assertCreated()->json('id');

        $this->assertSame(28.5, Site::find($id)->latitude);
        $this->assertSame(-81.4, Site::find($id)->longitude);
    }

    public function test_an_impossible_position_from_the_lookup_is_not_stored(): void
    {
        $this->fakeGeocoder(lat: 28.5, lng: 500);

        $id = $this->actingAs($this->admin())
            ->postJson('/api/sites', ['name' => 'SC904 Yard', 'address' => '1 Invented Way'])
            ->assertCreated()->json('id');

        $this->assertNull(Site::find($id)->latitude);
        $this->assertNull(Site::find($id)->longitude);

        $this->actingAs($this->admin())
            ->postJson('/api/sites/geocode', ['address' => '1 Invented Way'])
            ->assertStatus(422);
    }

    public function test_import_matches_a_number_tag_not_any_digits_in_a_name(): void
    {
        Site::factory()->create(['name' => 'SC900 Depot 1200 Main', 'site_number' => null]);
        $tagged = Site::factory()->create(['name' => '#345 SC901 Yard', 'site_number' => null]);
        // Its own number is 077; the tag in its name must not also claim 346.
        $numbered = Site::factory()->create(['name' => 'SC902 Annex #346', 'site_number' => '077']);

        $res = $this->actingAs($this->admin())->postJson('/api/sites/import', ['sites' => [
            ['number' => '1200', 'name' => 'New Twelve Hundred', 'main_phone' => '555-0100'],
            ['number' => '900', 'name' => 'New Nine Hundred', 'main_phone' => '555-0101'],
            ['number' => '345', 'name' => 'Yard', 'main_phone' => '555-0102'],
            ['number' => '346', 'name' => 'Other', 'main_phone' => '555-0103'],
        ]])->assertOk();

        $res->assertJsonPath('enriched', ['345']);
        $this->assertSame('555-0102', $tagged->fresh()->main_phone);
        $this->assertNotSame('555-0103', $numbered->fresh()->main_phone);
        $this->assertNull(Site::firstWhere('name', 'SC900 Depot 1200 Main')->site_number);
        $this->assertDatabaseHas('sites', ['site_number' => '1200', 'name' => '#1200 New Twelve Hundred']);
        $this->assertDatabaseHas('sites', ['site_number' => '900']);
        $this->assertDatabaseHas('sites', ['site_number' => '346']);
    }
}
