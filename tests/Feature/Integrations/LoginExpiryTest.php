<?php

use App\Console\Commands\FlagExpiredLoginsCommand;
use App\Models\Integration;
use App\Models\Organization;
use App\Services\Integrations\TokenRefreshService;
use App\Support\OrganizationContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;

/*
 * «Срок входа» (GLOSSARY): some networks let the app renew a channel's
 * sign-in silently (their provider implements SupportsRefresh); others —
 * LinkedIn — can only be renewed by the user signing in again. For the
 * second kind only, the API exposes when the sign-in runs out so the SPA
 * can warn ahead of time, and an hourly sweep flags the channel for
 * reconnect the moment it does, instead of waiting for a post to fail.
 *
 * 'telegram' stands in for "cannot refresh" (a real provider without
 * SupportsRefresh) and 'fake' for "refreshes silently" — instanceof, never
 * a provider name, is what the code under test decides on.
 */

afterEach(function () {
    OrganizationContext::clear();
});

// --- login_expires_at on GET /api/integrations --------------------------------

it('exposes when a sign-in that only a reconnect can renew expires', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $expires = now()->addDays(5)->startOfSecond();

    Integration::factory()->for($org)->create([
        'provider_identifier' => 'telegram',
        'token_expires_at' => $expires,
    ]);

    $channel = collect((array) $this->getJson('/api/integrations')->assertOk()->json())->first();

    expect($channel['login_expires_at'])->toBe($expires->toJSON());
});

it('exposes no expiry for a channel the app renews silently', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);

    Integration::factory()->for($org)->create([
        'provider_identifier' => 'fake',
        'token_expires_at' => now()->addDays(5),
    ]);

    $channel = collect((array) $this->getJson('/api/integrations')->assertOk()->json())->first();

    expect($channel)->toHaveKey('login_expires_at')
        ->and($channel['login_expires_at'])->toBeNull();
});

it('exposes no expiry when the sign-in has none', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);

    Integration::factory()->for($org)->create([
        'provider_identifier' => 'telegram',
        'token_expires_at' => null,
    ]);

    $channel = collect((array) $this->getJson('/api/integrations')->assertOk()->json())->first();

    expect($channel['login_expires_at'])->toBeNull();
});

// --- flagExpiredLogins() --------------------------------------------------------

it('flags an expired reconnect-only sign-in in any organization, and only that', function () {
    Notification::fake();
    $now = now();

    $expired = Integration::factory()->for(Organization::factory())->create([
        'provider_identifier' => 'telegram',
        'token_expires_at' => $now->copy()->subMinute(),
    ]);
    $notYet = Integration::factory()->for(Organization::factory())->create([
        'provider_identifier' => 'telegram',
        'token_expires_at' => $now->copy()->addHour(),
    ]);
    $refreshable = Integration::factory()->for(Organization::factory())->create([
        'provider_identifier' => 'fake',
        'token_expires_at' => $now->copy()->subMinute(),
    ]);
    $noExpiry = Integration::factory()->for(Organization::factory())->create([
        'provider_identifier' => 'telegram',
        'token_expires_at' => null,
    ]);
    $deleted = Integration::factory()->for(Organization::factory())->create([
        'provider_identifier' => 'telegram',
        'token_expires_at' => $now->copy()->subMinute(),
    ]);
    $deleted->delete();

    $count = app(TokenRefreshService::class)->flagExpiredLogins($now);

    expect($count)->toBe(1)
        ->and($expired->fresh()->refresh_needed)->toBeTrue()
        ->and($expired->fresh()->disabled)->toBeFalse()
        ->and($notYet->fresh()->refresh_needed)->toBeFalse()
        ->and($refreshable->fresh()->refresh_needed)->toBeFalse()
        ->and($noExpiry->fresh()->refresh_needed)->toBeFalse()
        ->and(Integration::withoutGlobalScope('organization')->withTrashed()->find($deleted->id)?->refresh_needed)->toBeFalse();

    Notification::assertNothingSent();
});

it('does not count a sign-in that is already flagged', function () {
    Integration::factory()->for(Organization::factory())->create([
        'provider_identifier' => 'telegram',
        'token_expires_at' => now()->subDay(),
        'refresh_needed' => true,
    ]);

    expect(app(TokenRefreshService::class)->flagExpiredLogins(now()))->toBe(0);
});

it('runs the sweep hourly through its command', function () {
    $integration = Integration::factory()->for(Organization::factory())->create([
        'provider_identifier' => 'telegram',
        'token_expires_at' => now()->subMinute(),
    ]);

    $this->artisan('integrations:flag-expired-logins')->assertSuccessful();

    expect($integration->fresh()->refresh_needed)->toBeTrue();

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'integrations:flag-expired-logins'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and(class_exists(FlagExpiredLoginsCommand::class))->toBeTrue();
});
