<?php

use App\Models\Integration;
use App\Models\Organization;
use Tests\Support\UnconfiguredFakeProvider;

/*
 * Which providers an organization may see and connect. A provider named in
 * `social.restricted_providers` belongs only to the organizations listed in
 * `social.restricted_organizations` (a Meta app in development mode lets
 * only its own testers connect; everyone else would hit a Meta error). The
 * check is server-side on every entry point, never just a hidden card, and
 * fails closed. A provider that reports it has no credentials is hidden
 * from everyone.
 */

function restrictFakeProviderTo(Organization ...$allowed): void
{
    config([
        'social.restricted_providers' => ['fake'],
        'social.restricted_organizations' => array_map(fn (Organization $org): string => $org->id, $allowed),
    ]);
}

/**
 * @return list<string>
 */
function listedProviderIdentifiers(): array
{
    return collect((array) test()->getJson('/api/providers')->assertOk()->json())->pluck('identifier')->all();
}

// --- GET /api/providers -----------------------------------------------------

it('lists a restricted provider for an allowed organization', function () {
    $org = Organization::factory()->create();
    restrictFakeProviderTo($org);
    actingAsMember($org);

    expect(listedProviderIdentifiers())->toContain('fake');
});

it('hides a restricted provider from any other organization', function () {
    restrictFakeProviderTo(Organization::factory()->create());
    actingAsMember(Organization::factory()->create());

    expect(listedProviderIdentifiers())->not->toContain('fake')->toContain('telegram');
});

it('hides a restricted provider when the request names no organization', function () {
    $org = Organization::factory()->create();
    restrictFakeProviderTo($org);
    actingAsMember($org);

    $this->withoutHeader('X-Organization');

    expect(listedProviderIdentifiers())->not->toContain('fake');
});

it('does not let a user borrow an allowed organization they do not belong to', function () {
    $allowed = Organization::factory()->create();
    restrictFakeProviderTo($allowed);
    actingAsMember(Organization::factory()->create());

    $this->withHeader('X-Organization', $allowed->id);

    expect(listedProviderIdentifiers())->not->toContain('fake');
});

it('restricts nothing when the restriction list is empty', function () {
    config(['social.restricted_providers' => [], 'social.restricted_organizations' => []]);
    actingAsMember(Organization::factory()->create());

    expect(listedProviderIdentifiers())->toContain('fake');
});

it('hides a provider that reports it is not configured', function () {
    config()->set('social.providers.fake-unconfigured', UnconfiguredFakeProvider::class);
    actingAsMember(Organization::factory()->create());

    expect(listedProviderIdentifiers())->not->toContain('fake-unconfigured');
});

// --- POST /api/integrations/{provider}/auth-url -----------------------------

it('404s auth-url for a restricted provider on another organization', function () {
    restrictFakeProviderTo(Organization::factory()->create());
    actingAsMember(Organization::factory()->create(), 'ADMIN');

    $this->postJson('/api/integrations/fake/auth-url')->assertNotFound();
});

it('allows auth-url for a restricted provider on an allowed organization', function () {
    $org = Organization::factory()->create();
    restrictFakeProviderTo($org);
    actingAsMember($org, 'ADMIN');

    $this->postJson('/api/integrations/fake/auth-url')->assertOk();
});

it('404s auth-url for a provider that is not configured', function () {
    config()->set('social.providers.fake-unconfigured', UnconfiguredFakeProvider::class);
    actingAsMember(Organization::factory()->create(), 'ADMIN');

    $this->postJson('/api/integrations/fake-unconfigured/auth-url')->assertNotFound();
});

// --- POST /api/integrations/{provider}/callback -----------------------------

it('404s the callback for a restricted provider when the state belongs to another organization, and connects nothing', function () {
    $org = Organization::factory()->create();
    actingAsMember($org, 'ADMIN');
    $state = $this->postJson('/api/integrations/fake/auth-url')->json('state');

    // The restriction lands between starting the flow and finishing it.
    restrictFakeProviderTo(Organization::factory()->create());

    $this->postJson('/api/integrations/fake/callback', ['state' => $state, 'internal_id' => 'acc-1'])->assertNotFound();

    expect(Integration::withoutGlobalScope('organization')->count())->toBe(0);
});
