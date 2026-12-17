<?php

use App\Models\Integration;
use App\Models\IntegrationTimeSlot;
use App\Models\Organization;
use Illuminate\Support\Str;

/*
 * Task 21: GET /api/posts/find-slot. Full HTTP-level coverage of the
 * "no slots" refusal and the multi-channel form (the algorithm itself is
 * covered in tests/Feature/Posts/SlotFinderServiceTest.php), plus
 * cross-tenant authorization for the `integration_id` query param.
 */

it('refuses with a 422 for a channel with no configured slots instead of inventing a time', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create();

    $this->getJson("/api/posts/find-slot?integration_id={$integration->id}")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['integration_id']);
});

it('answers the next slot free on every channel when given several integration_id[]', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $a = Integration::factory()->for($org)->create();
    $b = Integration::factory()->for($org)->create();
    IntegrationTimeSlot::factory()->for($a)->create(['minutes_from_week_start' => 10 * 60]);
    IntegrationTimeSlot::factory()->for($b)->create(['minutes_from_week_start' => 12 * 60]);

    $response = $this->getJson("/api/posts/find-slot?integration_id[]={$a->id}&integration_id[]={$b->id}&count=2");

    $response->assertOk();
    expect($response->json('publish_dates'))->toHaveCount(2);
});

it('refuses a foreign channel inside integration_id[] like a missing one', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $own = Integration::factory()->for($org)->create();
    $foreign = Integration::factory()->for(Organization::factory()->create())->create();

    $this->getJson("/api/posts/find-slot?integration_id[]={$own->id}&integration_id[]={$foreign->id}")
        ->assertStatus(422)->assertJsonValidationErrors(['integration_id.1']);
});

it('refuses an integration_id belonging to another organization exactly like one that does not exist', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $otherOrg = Organization::factory()->create();
    $foreignIntegration = Integration::factory()->for($otherOrg)->create();

    $foreignResponse = $this->getJson("/api/posts/find-slot?integration_id={$foreignIntegration->id}");
    $missingResponse = $this->getJson('/api/posts/find-slot?integration_id='.Str::ulid());

    // 422 for both, with the same error: the status must not tell a caller whether an
    // integration id exists in some other organization.
    $foreignResponse->assertStatus(422)->assertJsonValidationErrors(['integration_id.0']);
    $missingResponse->assertStatus(422)->assertJsonValidationErrors(['integration_id.0']);
    expect($foreignResponse->json('errors'))->toBe($missingResponse->json('errors'));
});

it('answers several free slots when asked for a count, keeping publish_date as the first one', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create();
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 10 * 60]);
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 14 * 60]);

    $response = $this->getJson("/api/posts/find-slot?integration_id={$integration->id}&count=3");

    $response->assertOk();
    expect($response->json('publish_dates'))->toHaveCount(3);
    expect($response->json('publish_date'))->toBe($response->json('publish_dates.0'));
});

it('still answers a single slot in publish_dates when no count is given', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create();
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 10 * 60]);

    $response = $this->getJson("/api/posts/find-slot?integration_id={$integration->id}");

    expect($response->json('publish_dates'))->toHaveCount(1);
});

it('refuses a count outside 1..8', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create();

    $this->getJson("/api/posts/find-slot?integration_id={$integration->id}&count=9")
        ->assertStatus(422)->assertJsonValidationErrors(['count']);
    $this->getJson("/api/posts/find-slot?integration_id={$integration->id}&count=0")
        ->assertStatus(422)->assertJsonValidationErrors(['count']);
});
