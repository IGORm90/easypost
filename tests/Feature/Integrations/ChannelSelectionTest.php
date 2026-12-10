<?php

use App\Models\Integration;
use App\Models\Organization;
use App\Models\User;
use App\Services\Integrations\OAuthStateService;
use App\Social\ProviderRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Support\SelectableFakeProvider;

/*
 * Choosing channels after a sign-in. One sign-in at some networks yields
 * several possible channels, so the callback must not create one on its
 * own: it answers with the choices, and `POST .../select` turns the ones
 * the user ticked into channels, all or nothing.
 */

beforeEach(function () {
    config()->set('social.providers.fake-selectable', SelectableFakeProvider::class);
});

/**
 * @param  array<string, string>  $pages
 */
function selectableProvider(array $pages = ['p1' => 'Page One', 'p2' => 'Page Two', 'p3' => 'Page Three']): SelectableFakeProvider
{
    /** @var SelectableFakeProvider $provider */
    $provider = app(ProviderRegistry::class)->get('fake-selectable');
    $provider->pages = $pages;

    return $provider;
}

/**
 * Runs the callback for the acting user and returns the response. The state is
 * minted directly: `auth-url` is covered elsewhere and this test is about what
 * comes after it.
 *
 * @return TestResponse<JsonResponse>
 */
function callbackFor(Organization $org, User $user): TestResponse
{
    $state = app(OAuthStateService::class)->generate($org, $user);

    return test()->postJson('/api/integrations/fake-selectable/callback', ['state' => $state]);
}

function liveChannelCount(Organization $org): int
{
    return Integration::query()->withoutGlobalScope('organization')->where('organization_id', $org->id)->count();
}

it('answers the callback with the choices and creates no channel', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');

    $response = callbackFor($org, $user);

    $response->assertOk()
        ->assertJsonPath('selection_required', true)
        ->assertJsonCount(3, 'options')
        ->assertJsonPath('options.0', ['value' => 'p1', 'label' => 'Page One', 'picture' => null, 'connected' => false]);
    expect($response->json('selection_id'))->toBeString();
    expect($response->json('selection_id'))->not->toBe('');
    expect(liveChannelCount($org))->toBe(0);
});

it('turns the ticked choices into channels', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $selectionId = callbackFor($org, $user)->json('selection_id');

    $response = $this->postJson('/api/integrations/fake-selectable/select', [
        'selection_id' => $selectionId,
        'values' => ['p1', 'p3'],
    ]);

    $response->assertCreated()->assertJsonCount(2, 'data');
    $internalIds = Integration::query()->withoutGlobalScope('organization')
        ->where('organization_id', $org->id)->orderBy('internal_id')->pluck('internal_id')->all();
    expect($internalIds)->toBe(['p1', 'p3']);
});

it('reports a page that is already connected, and updates it instead of duplicating it', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $existing = Integration::factory()->for($org)->create([
        'provider_identifier' => 'fake-selectable',
        'internal_id' => 'p2',
        'refresh_needed' => true,
    ]);

    $callback = callbackFor($org, $user);
    $options = $callback->json('options');
    expect(array_combine(array_column($options, 'value'), array_column($options, 'connected')))
        ->toBe(['p1' => false, 'p2' => true, 'p3' => false]);

    $this->postJson('/api/integrations/fake-selectable/select', [
        'selection_id' => $callback->json('selection_id'),
        'values' => ['p2'],
    ])->assertCreated();

    expect(liveChannelCount($org))->toBe(1)
        ->and($existing->fresh()->refresh_needed)->toBeFalse()
        ->and($existing->fresh()->token)->toStartWith('page-token-p2');
});

it('restores a page this organization disconnected earlier', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $gone = Integration::factory()->for($org)->create(['provider_identifier' => 'fake-selectable', 'internal_id' => 'p1']);
    $gone->delete();

    $selectionId = callbackFor($org, $user)->json('selection_id');
    $this->postJson('/api/integrations/fake-selectable/select', ['selection_id' => $selectionId, 'values' => ['p1']])->assertCreated();

    expect($gone->fresh()->trashed())->toBeFalse()
        ->and(liveChannelCount($org))->toBe(1);
});

it('answers an empty list with no selection id instead of an error', function () {
    selectableProvider([]);
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');

    callbackFor($org, $user)->assertOk()
        ->assertJsonPath('selection_required', true)
        ->assertJsonPath('selection_id', null)
        ->assertJsonPath('options', []);
});

it('rejects the whole set with 422 when one value was never offered, and keeps the selection usable', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $selectionId = callbackFor($org, $user)->json('selection_id');

    $this->postJson('/api/integrations/fake-selectable/select', [
        'selection_id' => $selectionId,
        'values' => ['p1', 'not-offered'],
    ])->assertUnprocessable()->assertJsonPath('values', ['not-offered']);

    expect(liveChannelCount($org))->toBe(0);

    // The token is not burned by a failure: the user can fix the ticks.
    $this->postJson('/api/integrations/fake-selectable/select', ['selection_id' => $selectionId, 'values' => ['p1']])
        ->assertCreated();
});

it('402s the whole set when it would pass the channel limit, and creates none of it', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'free']); // 2 channels
    $user = actingAsMember($org, 'ADMIN');
    $selectionId = callbackFor($org, $user)->json('selection_id');

    $this->postJson('/api/integrations/fake-selectable/select', [
        'selection_id' => $selectionId,
        'values' => ['p1', 'p2', 'p3'],
    ])->assertStatus(402);

    expect(liveChannelCount($org))->toBe(0);
});

it('does not count an already-connected page against the limit', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'free']); // 2 channels
    $user = actingAsMember($org, 'ADMIN');
    Integration::factory()->for($org)->create(['provider_identifier' => 'fake-selectable', 'internal_id' => 'p1']);
    $selectionId = callbackFor($org, $user)->json('selection_id');

    $this->postJson('/api/integrations/fake-selectable/select', [
        'selection_id' => $selectionId,
        'values' => ['p1', 'p2'],
    ])->assertCreated();

    expect(liveChannelCount($org))->toBe(2);
});

it('burns the selection after a success: a second select is 410', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $selectionId = callbackFor($org, $user)->json('selection_id');

    $this->postJson('/api/integrations/fake-selectable/select', ['selection_id' => $selectionId, 'values' => ['p1']])->assertCreated();
    $this->postJson('/api/integrations/fake-selectable/select', ['selection_id' => $selectionId, 'values' => ['p2']])->assertStatus(410);

    expect(liveChannelCount($org))->toBe(1);
});

it('answers an unknown or expired selection with 410', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    actingAsMember($org, 'ADMIN');

    $this->postJson('/api/integrations/fake-selectable/select', ['selection_id' => 'never-issued', 'values' => ['p1']])
        ->assertStatus(410);
});

it('refuses another user, another organization or another provider with 403', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $owner = actingAsMember($org, 'ADMIN');
    $selectionId = callbackFor($org, $owner)->json('selection_id');

    // Another user in the same organization.
    actingAsMember($org, 'ADMIN');
    $this->postJson('/api/integrations/fake-selectable/select', ['selection_id' => $selectionId, 'values' => ['p1']])->assertForbidden();

    // The right user, but asking through another provider's route.
    $this->actingAs($owner);
    $this->postJson('/api/integrations/fake/select', ['selection_id' => $selectionId, 'values' => ['p1']])->assertForbidden();

    expect(liveChannelCount($org))->toBe(0);

    // None of the refusals burned it.
    $this->postJson('/api/integrations/fake-selectable/select', ['selection_id' => $selectionId, 'values' => ['p1']])->assertCreated();
});

it('keeps the sign-in token out of the cache in plain text', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $selectionId = callbackFor($org, $user)->json('selection_id');

    $stored = serialize(Cache::get('integration_selection:'.$selectionId));

    expect($stored)->not->toBe(serialize(null))
        ->and($stored)->not->toContain('fake-token-');
});

it('rejects a select with no values', function () {
    selectableProvider();
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $selectionId = callbackFor($org, $user)->json('selection_id');

    $this->postJson('/api/integrations/fake-selectable/select', ['selection_id' => $selectionId, 'values' => []])
        ->assertUnprocessable();
});
