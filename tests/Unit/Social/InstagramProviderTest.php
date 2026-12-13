<?php

use App\Models\Integration;
use App\Social\Contracts\DeclaresAuthFields;
use App\Social\Contracts\DeclaresUpdatableSettings;
use App\Social\Contracts\ManualTokenAuth;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\RequiresChannelSelection;
use App\Social\Contracts\SupportsMedia;
use App\Social\Contracts\SupportsOptions;
use App\Social\Contracts\SupportsRefresh;
use App\Social\Dto\AuthResultDto;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderTransientException;
use App\Social\ProviderRegistry;
use App\Social\Providers\InstagramProvider;
use Illuminate\Support\Facades\Http;

/*
 * Instagram adapter, on Unified Login (docs/adr/0003): a Facebook Login for
 * Business configuration hands back one non-expiring system-user token that
 * can reach several professional accounts, which the user then picks from
 * (RequiresChannelSelection). OAuth against the operator-registered Meta
 * app (config('services.instagram')) -- NOT ManualTokenAuth, NOT
 * DeclaresAuthFields, so `GET /api/providers` reports `auth_type: 'oauth'`
 * with an empty `auth_fields`. Publishing is always a two-step Graph
 * container flow driven off MediaDto::$publicUrl -- this provider never
 * uploads bytes, so it deliberately does NOT implement SupportsMedia.
 */

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.instagram.client_id' => 'meta-app-id',
        'services.instagram.client_secret' => 'meta-app-secret',
        'services.instagram.login_config_id' => 'cfg-ig-1',
        // A real "never finishes" poll takes 10 x 3s in production; a
        // test asserting that outcome should not actually sleep 27s.
        'services.meta.container_poll_max_attempts' => 2,
        'services.meta.container_poll_delay_seconds' => 0,
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function instagramIntegration(array $overrides = []): Integration
{
    return Integration::factory()->create(array_merge([
        'provider_identifier' => 'instagram',
        'token' => 'suat-token',
        'internal_id' => 'ig-account-1',
        'name' => '@brand',
        'picture' => 'https://cdn.test/brand.jpg',
        'settings' => [],
    ], $overrides));
}

function instagramProvider(): InstagramProvider
{
    $provider = app(ProviderRegistry::class)->get('instagram');

    assert($provider instanceof InstagramProvider);

    return $provider;
}

function instagramJpeg(string $name = 'x'): MediaDto
{
    return new MediaDto(path: "/tmp/{$name}.jpg", mimeType: 'image/jpeg', publicUrl: "https://cdn.test/{$name}.jpg");
}

// --- registry / contracts ------------------------------------------------

it('resolves instagram from the provider registry as an oauth provider that asks which accounts to connect', function () {
    $provider = instagramProvider();

    expect($provider)->toBeInstanceOf(InstagramProvider::class)
        ->and($provider->identifier())->toBe('instagram')
        ->and($provider)->not->toBeInstanceOf(ManualTokenAuth::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresAuthFields::class)
        ->and($provider)->not->toBeInstanceOf(SupportsMedia::class)
        ->and($provider)->toBeInstanceOf(RequiresChannelSelection::class)
        ->and($provider)->toBeInstanceOf(ReportsConfiguration::class)
        // The system-user token is configured never to expire, so there is
        // nothing to renew (docs/adr/0003).
        ->and($provider)->not->toBeInstanceOf(SupportsRefresh::class)
        ->and($provider)->not->toBeInstanceOf(SupportsOptions::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresUpdatableSettings::class);
});

it('is configured only with the app credentials AND the login configuration id', function () {
    expect(instagramProvider()->isConfigured())->toBeTrue();

    foreach (['client_id', 'client_secret', 'login_config_id'] as $key) {
        config(["services.instagram.{$key}" => '']);

        expect(instagramProvider()->isConfigured())->toBeFalse("missing {$key}");

        config(["services.instagram.{$key}" => 'restored']);
    }
});

it('requires media, unlike the other Meta providers', function () {
    expect(instagramProvider()->capabilities()->requiresMedia)->toBeTrue();
});

it('accepts JPEG and MP4 only, so a PNG is turned away before it can fail at publish time', function () {
    expect(instagramProvider()->capabilities()->allowedMimeTypes)->toBe(['image/jpeg', 'video/mp4']);
});

// --- generateAuthUrl() ---------------------------------------------------------

it('builds a Facebook Login for Business dialog url carrying the configuration id instead of scopes, and no PKCE', function () {
    $url = instagramProvider()->generateAuthUrl('state-1', 'https://app.test/integrations/callback');

    parse_str((string) parse_url($url->url, PHP_URL_QUERY), $query);

    expect($url->url)->toStartWith('https://www.facebook.com/v26.0/dialog/oauth?')
        ->and($query['client_id'])->toBe('meta-app-id')
        ->and($query['config_id'])->toBe('cfg-ig-1')
        ->and($query['redirect_uri'])->toBe('https://app.test/integrations/callback')
        ->and($query['state'])->toBe('state-1')
        ->and($query['response_type'])->toBe('code')
        // Nothing that forces a fresh login on every connect.
        ->and($query)->not->toHaveKey('prompt')
        ->and($query)->not->toHaveKey('scope')
        ->and($query)->not->toHaveKey('code_challenge')
        ->and($url->extra)->toBe([]);
});

it('follows the configured Graph API version in the dialog url', function () {
    config(['services.meta.graph_version' => 'v99.0']);

    $url = instagramProvider()->generateAuthUrl('state', 'https://app.test/callback');

    expect($url->url)->toStartWith('https://www.facebook.com/v99.0/dialog/oauth?');
});

it('fails permanently when the login configuration id is not set', function () {
    config(['services.instagram.login_config_id' => null]);

    instagramProvider()->generateAuthUrl('state', 'https://app.test/callback');
})->throws(ProviderPermanentException::class);

// --- authenticate() ---------------------------------------------------------------

it('exchanges the code for the system-user token with the Meta app credentials', function () {
    Http::fake(['graph.facebook.com/v26.0/oauth/access_token*' => Http::response(['access_token' => 'suat-token', 'token_type' => 'bearer'])]);

    $result = instagramProvider()->authenticate(['code' => 'code-1'], 'https://app.test/callback');

    Http::assertSent(fn ($request) => $request['client_id'] === 'meta-app-id'
        && $request['client_secret'] === 'meta-app-secret'
        && $request['redirect_uri'] === 'https://app.test/callback'
        && $request['code'] === 'code-1');
    Http::assertSentCount(1);

    // The result is only the credential the choice is made with, never a
    // channel: it has no expiry and nothing identifies an account yet.
    expect($result->token)->toBe('suat-token')
        ->and($result->expiresAt)->toBeNull();
});

it('rejects authenticate() with no code before any network call', function () {
    instagramProvider()->authenticate([], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

it('maps a rejected code exchange to an auth exception', function () {
    Http::fake(['graph.facebook.com/v26.0/oauth/access_token*' => Http::response(['error' => ['message' => 'Invalid code', 'code' => 190]], 400)]);

    instagramProvider()->authenticate(['code' => 'bad'], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

it('rejects a code exchange that returns no token', function () {
    Http::fake(['graph.facebook.com/v26.0/oauth/access_token*' => Http::response(['token_type' => 'bearer'])]);

    instagramProvider()->authenticate(['code' => 'code-1'], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

// --- selectableChannels() / channelFor() -----------------------------------------

function instagramSignIn(): AuthResultDto
{
    return new AuthResultDto(internalId: 'unified-login', name: 'Instagram', token: 'suat-token');
}

it('lists the Instagram accounts the token can reach, with their pictures', function () {
    Http::fake(['graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::response(['data' => [
        ['id' => '17841400000000001', 'username' => 'brand', 'profile_picture_url' => 'https://cdn.test/brand.jpg'],
        ['id' => '17841400000000002', 'username' => 'shop'],
    ]])]);

    $options = instagramProvider()->selectableChannels(instagramSignIn());

    expect($options)->toBe([
        ['value' => '17841400000000001', 'label' => '@brand', 'picture' => 'https://cdn.test/brand.jpg'],
        ['value' => '17841400000000002', 'label' => '@shop', 'picture' => null],
    ]);

    Http::assertSent(fn ($request) => $request['access_token'] === 'suat-token'
        && str_contains((string) $request['fields'], 'username'));
});

it('answers a token with no accounts with an empty list, not an error', function () {
    Http::fake(['graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::response(['data' => []])]);

    expect(instagramProvider()->selectableChannels(instagramSignIn()))->toBe([]);
});

it('asks again without the picture field when Meta rejects it for this edge', function () {
    // Not every Graph edge accepts `profile_picture_url`; an unknown field
    // is a 400 (error 100), and losing an avatar must not lose the channel.
    Http::fake(['graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::sequence()
        ->push(['error' => ['message' => 'Tried accessing nonexisting field', 'code' => 100]], 400)
        ->push(['data' => [['id' => '17841400000000001', 'username' => 'brand']]]),
    ]);

    $options = instagramProvider()->selectableChannels(instagramSignIn());

    expect($options)->toBe([['value' => '17841400000000001', 'label' => '@brand', 'picture' => null]]);
    Http::assertSent(fn ($request) => ! str_contains((string) $request['fields'], 'profile_picture_url') && $request['fields'] === 'id,username');
});

it('keeps the reduced field list on later pages once the picture field was refused', function () {
    Http::fake(['graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::sequence()
        ->push(['error' => ['message' => 'Tried accessing nonexisting field', 'code' => 100]], 400)
        ->push(['data' => [['id' => '1', 'username' => 'one']], 'paging' => ['cursors' => ['after' => 'CUR1'], 'next' => 'https://graph.facebook.com/next']])
        ->push(['data' => [['id' => '2', 'username' => 'two']]]),
    ]);

    $values = array_column(instagramProvider()->selectableChannels(instagramSignIn()), 'value');

    expect($values)->toBe(['1', '2']);
    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => ($request['after'] ?? null) === 'CUR1' && $request['fields'] === 'id,username');
});

it('follows the paging cursor so accounts past the first batch are offered', function () {
    Http::fake(['graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::sequence()
        ->push(['data' => [['id' => '1', 'username' => 'one']], 'paging' => ['cursors' => ['after' => 'CUR1'], 'next' => 'https://graph.facebook.com/next']])
        ->push(['data' => [['id' => '2', 'username' => 'two']]]),
    ]);

    $values = array_column(instagramProvider()->selectableChannels(instagramSignIn()), 'value');

    expect($values)->toBe(['1', '2']);
    Http::assertSent(fn ($request) => ($request['after'] ?? null) === 'CUR1');
});

it('maps a dead token while listing accounts to an auth exception', function () {
    Http::fake(['graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::response(['error' => ['message' => 'x', 'code' => 190]], 400)]);

    instagramProvider()->selectableChannels(instagramSignIn());
})->throws(ProviderAuthException::class);

it('builds a channel from the chosen account, keeping the non-expiring token', function () {
    Http::fake(['graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::response(['data' => [
        ['id' => '17841400000000001', 'username' => 'brand', 'profile_picture_url' => 'https://cdn.test/brand.jpg'],
        ['id' => '17841400000000002', 'username' => 'shop'],
    ]])]);

    $channel = instagramProvider()->channelFor(instagramSignIn(), '17841400000000002');

    expect($channel->internalId)->toBe('17841400000000002')
        ->and($channel->name)->toBe('@shop')
        ->and($channel->token)->toBe('suat-token')
        ->and($channel->expiresAt)->toBeNull()
        ->and($channel->refreshToken)->toBeNull()
        ->and($channel->picture)->toBeNull();
});

it('refuses an account that is not offered any more', function () {
    Http::fake(['graph.facebook.com/v26.0/me/assigned_instagram_accounts*' => Http::response(['data' => [['id' => '1', 'username' => 'one']]])]);

    instagramProvider()->channelFor(instagramSignIn(), '999');
})->throws(ProviderPermanentException::class);

// --- post() -------------------------------------------------------------------

it('refuses to publish without any media', function () {
    instagramProvider()->post(instagramIntegration(), [
        new PostPayloadDto(content: 'no media here'),
    ]);
})->throws(ProviderPermanentException::class);

it('fails permanently when a media item has no public url', function () {
    instagramProvider()->post(instagramIntegration(), [
        new PostPayloadDto(content: 'caption', media: [new MediaDto(path: '/tmp/x.jpg', mimeType: 'image/jpeg')]),
    ]);
})->throws(ProviderPermanentException::class);

it('publishes a single image as one container on the account, polls it, then publishes it', function () {
    Http::fake([
        'graph.facebook.com/v26.0/ig-account-1/media' => Http::response(['id' => 'container-1']),
        'graph.facebook.com/v26.0/container-1?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/v26.0/ig-account-1/media_publish' => Http::response(['id' => 'ig-post-1']),
        'graph.facebook.com/v26.0/ig-post-1?*' => Http::response(['permalink' => 'https://www.instagram.com/p/ABC/']),
    ]);

    $result = instagramProvider()->post(instagramIntegration(), [
        new PostPayloadDto(content: 'a caption', media: [instagramJpeg()]),
    ]);

    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/ig-account-1/media')
        || ($request['image_url'] === 'https://cdn.test/x.jpg' && $request['caption'] === 'a caption' && $request['access_token'] === 'suat-token'));
    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/media_publish') || $request['creation_id'] === 'container-1');

    expect($result[0]->releaseId)->toBe('ig-post-1')
        ->and($result[0]->releaseUrl)->toBe('https://www.instagram.com/p/ABC/');
});

it('publishes a video as a reel', function () {
    Http::fake([
        'graph.facebook.com/v26.0/ig-account-1/media' => Http::response(['id' => 'container-vid']),
        'graph.facebook.com/v26.0/container-vid?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/v26.0/ig-account-1/media_publish' => Http::response(['id' => 'ig-reel-1']),
        'graph.facebook.com/v26.0/ig-reel-1?*' => Http::response(['permalink' => 'https://www.instagram.com/reel/XYZ/']),
    ]);

    $video = new MediaDto(path: '/tmp/v.mp4', mimeType: 'video/mp4', publicUrl: 'https://cdn.test/v.mp4');

    $result = instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'a reel', media: [$video])]);

    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/ig-account-1/media')
        || ($request['media_type'] === 'REELS' && $request['video_url'] === 'https://cdn.test/v.mp4'));
    expect($result[0]->releaseId)->toBe('ig-reel-1');
});

it('creates per-item carousel children then one carousel container for more than one image', function () {
    Http::fake([
        'graph.facebook.com/v26.0/ig-account-1/media' => Http::sequence()
            ->push(['id' => 'child-1'])
            ->push(['id' => 'child-2'])
            ->push(['id' => 'carousel-1']),
        'graph.facebook.com/v26.0/carousel-1?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/v26.0/ig-account-1/media_publish' => Http::response(['id' => 'ig-post-2']),
        'graph.facebook.com/v26.0/ig-post-2?*' => Http::response(['permalink' => 'https://www.instagram.com/p/DEF/']),
    ]);

    $result = instagramProvider()->post(instagramIntegration(), [
        new PostPayloadDto(content: 'carousel caption', media: [instagramJpeg('a'), instagramJpeg('b')]),
    ]);

    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/media_publish') || $request['creation_id'] === 'carousel-1');

    expect($result[0]->releaseId)->toBe('ig-post-2');
});

it('still reports the post as published when the link lookup fails', function () {
    // The post is out: a failed permalink lookup must not throw (the
    // pipeline would retry and publish it twice) nor invent a link.
    Http::fake([
        'graph.facebook.com/v26.0/ig-account-1/media' => Http::response(['id' => 'container-1']),
        'graph.facebook.com/v26.0/container-1?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/v26.0/ig-account-1/media_publish' => Http::response(['id' => 'ig-post-1']),
        'graph.facebook.com/v26.0/ig-post-1?*' => Http::response('upstream error', 503),
    ]);

    $result = instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'c', media: [instagramJpeg()])]);

    expect($result[0]->releaseId)->toBe('ig-post-1')
        ->and($result[0]->releaseUrl)->toBeNull();
});

it('retries as transient when a video container never finishes processing', function () {
    Http::fake([
        'graph.facebook.com/v26.0/ig-account-1/media' => Http::response(['id' => 'container-vid']),
        'graph.facebook.com/v26.0/container-vid?*' => Http::response(['status_code' => 'IN_PROGRESS']),
    ]);

    $video = new MediaDto(path: '/tmp/v.mp4', mimeType: 'video/mp4', publicUrl: 'https://cdn.test/v.mp4');

    instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'a video', media: [$video])]);
})->throws(ProviderTransientException::class);

it('maps an account that is not Business or Creator on publish to an auth exception', function () {
    Http::fake(['graph.facebook.com/v26.0/ig-account-1/media' => Http::response(['error' => ['message' => 'Access is denied because the instagram account type is not business or creator.', 'code' => 10]], 400)]);

    instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'c', media: [instagramJpeg()])]);
})->throws(ProviderAuthException::class);

it('maps a revoked token on publish to an auth exception', function () {
    Http::fake(['graph.facebook.com/v26.0/ig-account-1/media' => Http::response(['error' => ['message' => 'x', 'code' => 190]], 400)]);

    instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'c', media: [instagramJpeg()])]);
})->throws(ProviderAuthException::class);

it('rejects a resumed-chain anchor since this network never threads', function () {
    instagramProvider()->post(instagramIntegration(), [
        (new PostPayloadDto(content: 'hello', media: [instagramJpeg()]))->withReplyToReleaseId('ig-post-999'),
    ]);
})->throws(ProviderPermanentException::class);

it('refuses a redirect from graph instead of following it', function () {
    Http::fake(['graph.facebook.com/v26.0/ig-account-1/media' => Http::response('SECRET', 302, ['Location' => 'http://169.254.169.254/'])]);

    try {
        instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'c', media: [instagramJpeg()])]);
        test()->fail('Expected a permanent exception.');
    } catch (ProviderPermanentException $e) {
        expect($e->getMessage())->not->toContain('169.254.169.254')
            ->and($e->getMessage())->not->toContain('SECRET');
    }

    Http::assertSentCount(1);
});
