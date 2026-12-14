<?php

use App\Models\Integration;
use App\Models\Organization;
use App\Services\Integrations\OAuthStateService;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * The real Instagram provider through the real callback and `select`
 * routes (docs/adr/0003). The provider's own protocol is covered in
 * InstagramProviderTest; this proves the two halves meet: one Unified Login
 * yields several accounts, nothing is created until the user ticks some, and
 * a ticked account becomes a channel holding the non-expiring token.
 */

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.instagram.client_id' => 'meta-app-id',
        'services.instagram.client_secret' => 'meta-app-secret',
        'services.instagram.login_config_id' => 'cfg-ig-1',
    ]);

    Http::fake([
        'graph.facebook.com/v26.0/oauth/access_token*' => Http::response(['access_token' => 'suat-token']),
        'graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::response(['data' => [
            ['id' => '17841400000000001', 'username' => 'brand', 'profile_picture_url' => 'https://cdn.test/brand.jpg'],
            ['id' => '17841400000000002', 'username' => 'shop'],
        ]]),
    ]);
});

it('offers the accounts after the sign-in and creates no channel until some are chosen', function () {
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $state = app(OAuthStateService::class)->generate($org, $user);

    $response = $this->postJson('/api/integrations/instagram/callback', ['state' => $state, 'code' => 'code-1']);

    $response->assertOk()
        ->assertJsonPath('selection_required', true)
        ->assertJsonPath('options.0', ['value' => '17841400000000001', 'label' => '@brand', 'picture' => 'https://cdn.test/brand.jpg', 'connected' => false])
        ->assertJsonPath('options.1.label', '@shop');
    expect(Integration::query()->withoutGlobalScope('organization')->where('organization_id', $org->id)->count())->toBe(0);
});

it('turns the chosen account into a channel that holds the token and never expires', function () {
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $state = app(OAuthStateService::class)->generate($org, $user);
    $selectionId = $this->postJson('/api/integrations/instagram/callback', ['state' => $state, 'code' => 'code-1'])->json('selection_id');

    $this->postJson('/api/integrations/instagram/select', [
        'selection_id' => $selectionId,
        'values' => ['17841400000000002'],
    ])->assertCreated()->assertJsonCount(1, 'data');

    $channel = Integration::query()->withoutGlobalScope('organization')->where('organization_id', $org->id)->sole();

    expect($channel->provider_identifier)->toBe('instagram')
        ->and($channel->internal_id)->toBe('17841400000000002')
        ->and($channel->name)->toBe('@shop')
        ->and($channel->token)->toBe('suat-token')
        ->and($channel->token_expires_at)->toBeNull();
});

it('hides the provider until the login configuration id is set', function () {
    config(['services.instagram.login_config_id' => '']);
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $state = app(OAuthStateService::class)->generate($org, $user);

    $this->postJson('/api/integrations/instagram/callback', ['state' => $state, 'code' => 'code-1'])->assertNotFound();
});

it('refuses an account that was not offered and creates no channel', function () {
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $state = app(OAuthStateService::class)->generate($org, $user);
    $selectionId = $this->postJson('/api/integrations/instagram/callback', ['state' => $state, 'code' => 'code-1'])->json('selection_id');

    $this->postJson('/api/integrations/instagram/select', [
        'selection_id' => $selectionId,
        'values' => ['999'],
    ])->assertUnprocessable();

    expect(Integration::query()->withoutGlobalScope('organization')->where('organization_id', $org->id)->count())->toBe(0);
});

it('logs why the provider refused the sign-in, while the client only gets the generic message', function () {
    // beforeEach already faked this URL with a success, and the first
    // matching fake wins — start from a fresh factory.
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/v26.0/oauth/access_token*' => Http::response(
            ['error' => ['message' => 'Error validating client secret.', 'code' => 1, 'type' => 'OAuthException']],
            400,
        ),
    ]);
    // Log::shouldReceive(), not spy(): the spy's assertions are invisible to Larastan.
    // The Graph adapter logs Meta's envelope first (see MetaGraphErrorsTest).
    Log::shouldReceive('warning')->once()->with('Meta Graph call failed.', Mockery::type('array'));
    Log::shouldReceive('warning')->once()->withArgs(function (string $message, array $context): bool {
        return $context['provider'] === 'instagram'
            && is_string($context['exception'] ?? null)
            && is_string($context['reason'] ?? null)
            && $context['reason'] !== ''
            && ! str_contains(json_encode($context), 'secret-code');
    });
    $org = Organization::factory()->create(['plan' => 'pro']);
    $user = actingAsMember($org, 'ADMIN');
    $state = app(OAuthStateService::class)->generate($org, $user);

    $this->postJson('/api/integrations/instagram/callback', ['state' => $state, 'code' => 'secret-code'])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'This channel could not be connected. Check the details and try again.']);
});
