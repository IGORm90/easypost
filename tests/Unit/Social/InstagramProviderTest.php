<?php

use App\Models\Integration;
use App\Social\Contracts\DeclaresAuthFields;
use App\Social\Contracts\DeclaresUpdatableSettings;
use App\Social\Contracts\ManualTokenAuth;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\SupportsMedia;
use App\Social\Contracts\SupportsOptions;
use App\Social\Contracts\SupportsRefresh;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderTransientException;
use App\Social\ProviderRegistry;
use App\Social\Providers\InstagramProvider;
use Illuminate\Support\Facades\Http;

/*
 * Instagram adapter, on Instagram Login (docs/adr/0002): one sign-in is one
 * professional account, with no Facebook Page in between. OAuth against one
 * operator-registered Instagram app (config('services.instagram')) -- NOT
 * ManualTokenAuth, NOT DeclaresAuthFields, so `GET /api/providers` reports
 * `auth_type: 'oauth'` with an empty `auth_fields`. Publishing is always a
 * two-step Graph container flow driven off MediaDto::$publicUrl -- this
 * provider never uploads bytes, so it deliberately does NOT implement
 * SupportsMedia.
 */

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.instagram.client_id' => 'ig-client-id',
        'services.instagram.client_secret' => 'ig-client-secret',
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
        'token' => 'ig-long-lived-token',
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

it('resolves instagram from the provider registry as an oauth-only provider with nothing left to choose', function () {
    $provider = instagramProvider();

    expect($provider)->toBeInstanceOf(InstagramProvider::class)
        ->and($provider->identifier())->toBe('instagram')
        ->and($provider)->not->toBeInstanceOf(ManualTokenAuth::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresAuthFields::class)
        ->and($provider)->not->toBeInstanceOf(SupportsMedia::class)
        ->and($provider)->toBeInstanceOf(SupportsRefresh::class)
        ->and($provider)->toBeInstanceOf(ReportsConfiguration::class)
        // One sign-in is one account: there is no account to pick afterwards.
        ->and($provider)->not->toBeInstanceOf(SupportsOptions::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresUpdatableSettings::class);
});

it('requires media, unlike the other Meta providers', function () {
    expect(instagramProvider()->capabilities()->requiresMedia)->toBeTrue();
});

it('accepts JPEG and MP4 only, so a PNG is turned away before it can fail at publish time', function () {
    expect(instagramProvider()->capabilities()->allowedMimeTypes)->toBe(['image/jpeg', 'video/mp4']);
});

// --- generateAuthUrl() / authenticate() -------------------------------------

it('builds an Instagram Login authorize url with the business scopes and no PKCE', function () {
    $url = instagramProvider()->generateAuthUrl('state-1', 'https://app.test/integrations/callback');

    parse_str((string) parse_url($url->url, PHP_URL_QUERY), $query);

    expect($url->url)->toStartWith('https://www.instagram.com/oauth/authorize?')
        ->and($query['client_id'])->toBe('ig-client-id')
        ->and($query['redirect_uri'])->toBe('https://app.test/integrations/callback')
        ->and($query['state'])->toBe('state-1')
        ->and($query['response_type'])->toBe('code')
        ->and($query['scope'])->toBe('instagram_business_basic,instagram_business_content_publish')
        ->and($query)->not->toHaveKey('code_challenge')
        ->and($url->extra)->toBe([]);
});

/**
 * @param  array<string, mixed>  $shortLived
 */
function fakeInstagramSignIn(array $shortLived = ['access_token' => 'short-lived', 'user_id' => 17841400000000000]): void
{
    Http::fake([
        'api.instagram.com/oauth/access_token' => Http::response($shortLived),
        'graph.instagram.com/access_token*' => Http::response(['access_token' => 'long-lived', 'token_type' => 'bearer', 'expires_in' => 5_184_000]),
        'graph.instagram.com/v26.0/me*' => Http::response([
            'user_id' => '17841400000000000',
            'username' => 'brand',
            'profile_picture_url' => 'https://cdn.test/brand.jpg',
        ]),
    ]);
}

it('exchanges the code, extends the token to long-lived, and reads the profile', function () {
    fakeInstagramSignIn();

    $result = instagramProvider()->authenticate(['code' => 'code-1'], 'https://app.test/callback');

    Http::assertSent(fn ($request) => $request->url() !== 'https://api.instagram.com/oauth/access_token'
        || ($request['client_id'] === 'ig-client-id'
            && $request['client_secret'] === 'ig-client-secret'
            && $request['grant_type'] === 'authorization_code'
            && $request['redirect_uri'] === 'https://app.test/callback'
            && $request['code'] === 'code-1'));
    Http::assertSent(fn ($request) => ! str_contains($request->url(), 'graph.instagram.com/access_token')
        || ($request['grant_type'] === 'ig_exchange_token'
            && $request['client_secret'] === 'ig-client-secret'
            && $request['access_token'] === 'short-lived'));
    Http::assertSent(fn ($request) => ! str_contains($request->url(), '/me')
        || $request['access_token'] === 'long-lived');

    expect($result->internalId)->toBe('17841400000000000')
        ->and($result->name)->toBe('@brand')
        ->and($result->picture)->toBe('https://cdn.test/brand.jpg')
        ->and($result->token)->toBe('long-lived')
        ->and($result->expiresAt?->diffInSeconds(now()->addSeconds(5_184_000)))->toBeLessThan(2);
});

it('reads the short-lived token when Instagram wraps it in a data array', function () {
    fakeInstagramSignIn(['data' => [['access_token' => 'short-lived', 'user_id' => 17841400000000000, 'permissions' => 'instagram_business_basic']]]);

    $result = instagramProvider()->authenticate(['code' => 'code-1'], 'https://app.test/callback');

    expect($result->token)->toBe('long-lived');
});

it('drops the #_ Instagram appends to the code', function () {
    fakeInstagramSignIn();

    instagramProvider()->authenticate(['code' => 'code-1#_'], 'https://app.test/callback');

    Http::assertSent(fn ($request) => $request->url() !== 'https://api.instagram.com/oauth/access_token' || $request['code'] === 'code-1');
});

it('rejects authenticate() with no code before any network call', function () {
    instagramProvider()->authenticate([], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

it('maps a rejected code exchange to an auth exception', function () {
    Http::fake(['api.instagram.com/oauth/access_token' => Http::response(['error' => ['message' => 'Invalid code', 'code' => 190]], 400)]);

    instagramProvider()->authenticate(['code' => 'bad'], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

// --- refresh() ---------------------------------------------------------------

it('renews the long-lived token with ig_refresh_token and keeps the channel identity', function () {
    Http::fake(['graph.instagram.com/refresh_access_token*' => Http::response(['access_token' => 'rotated', 'token_type' => 'bearer', 'expires_in' => 5_184_000])]);

    $result = instagramProvider()->refresh(instagramIntegration());

    Http::assertSent(fn ($request) => $request['grant_type'] === 'ig_refresh_token' && $request['access_token'] === 'ig-long-lived-token');
    expect($result->token)->toBe('rotated')
        ->and($result->internalId)->toBe('ig-account-1')
        ->and($result->name)->toBe('@brand')
        ->and($result->picture)->toBe('https://cdn.test/brand.jpg')
        ->and($result->expiresAt?->diffInSeconds(now()->addSeconds(5_184_000)))->toBeLessThan(2);
});

it('throws a permanent auth exception when refresh has no stored token', function () {
    instagramProvider()->refresh(instagramIntegration(['token' => '']));
})->throws(ProviderAuthException::class);

it('maps a rejected refresh to an auth exception', function () {
    Http::fake(['graph.instagram.com/refresh_access_token*' => Http::response(['error' => ['message' => 'expired', 'code' => 190]], 400)]);

    instagramProvider()->refresh(instagramIntegration());
})->throws(ProviderAuthException::class);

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
        'graph.instagram.com/v26.0/ig-account-1/media' => Http::response(['id' => 'container-1']),
        'graph.instagram.com/v26.0/container-1?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.instagram.com/v26.0/ig-account-1/media_publish' => Http::response(['id' => 'ig-post-1']),
        'graph.instagram.com/v26.0/ig-post-1?*' => Http::response(['permalink' => 'https://www.instagram.com/p/ABC/']),
    ]);

    $result = instagramProvider()->post(instagramIntegration(), [
        new PostPayloadDto(content: 'a caption', media: [instagramJpeg()]),
    ]);

    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/ig-account-1/media')
        || ($request['image_url'] === 'https://cdn.test/x.jpg' && $request['caption'] === 'a caption' && $request['access_token'] === 'ig-long-lived-token'));
    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/media_publish') || $request['creation_id'] === 'container-1');

    expect($result[0]->releaseId)->toBe('ig-post-1')
        ->and($result[0]->releaseUrl)->toBe('https://www.instagram.com/p/ABC/');
});

it('publishes a video as a reel', function () {
    Http::fake([
        'graph.instagram.com/v26.0/ig-account-1/media' => Http::response(['id' => 'container-vid']),
        'graph.instagram.com/v26.0/container-vid?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.instagram.com/v26.0/ig-account-1/media_publish' => Http::response(['id' => 'ig-reel-1']),
        'graph.instagram.com/v26.0/ig-reel-1?*' => Http::response(['permalink' => 'https://www.instagram.com/reel/XYZ/']),
    ]);

    $video = new MediaDto(path: '/tmp/v.mp4', mimeType: 'video/mp4', publicUrl: 'https://cdn.test/v.mp4');

    $result = instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'a reel', media: [$video])]);

    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/ig-account-1/media')
        || ($request['media_type'] === 'REELS' && $request['video_url'] === 'https://cdn.test/v.mp4'));
    expect($result[0]->releaseId)->toBe('ig-reel-1');
});

it('creates per-item carousel children then one carousel container for more than one image', function () {
    Http::fake([
        'graph.instagram.com/v26.0/ig-account-1/media' => Http::sequence()
            ->push(['id' => 'child-1'])
            ->push(['id' => 'child-2'])
            ->push(['id' => 'carousel-1']),
        'graph.instagram.com/v26.0/carousel-1?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.instagram.com/v26.0/ig-account-1/media_publish' => Http::response(['id' => 'ig-post-2']),
        'graph.instagram.com/v26.0/ig-post-2?*' => Http::response(['permalink' => 'https://www.instagram.com/p/DEF/']),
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
        'graph.instagram.com/v26.0/ig-account-1/media' => Http::response(['id' => 'container-1']),
        'graph.instagram.com/v26.0/container-1?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.instagram.com/v26.0/ig-account-1/media_publish' => Http::response(['id' => 'ig-post-1']),
        'graph.instagram.com/v26.0/ig-post-1?*' => Http::response('upstream error', 503),
    ]);

    $result = instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'c', media: [instagramJpeg()])]);

    expect($result[0]->releaseId)->toBe('ig-post-1')
        ->and($result[0]->releaseUrl)->toBeNull();
});

it('retries as transient when a video container never finishes processing', function () {
    Http::fake([
        'graph.instagram.com/v26.0/ig-account-1/media' => Http::response(['id' => 'container-vid']),
        'graph.instagram.com/v26.0/container-vid?*' => Http::response(['status_code' => 'IN_PROGRESS']),
    ]);

    $video = new MediaDto(path: '/tmp/v.mp4', mimeType: 'video/mp4', publicUrl: 'https://cdn.test/v.mp4');

    instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'a video', media: [$video])]);
})->throws(ProviderTransientException::class);

it('maps a revoked token on publish to an auth exception', function () {
    Http::fake(['graph.instagram.com/v26.0/ig-account-1/media' => Http::response(['error' => ['message' => 'x', 'code' => 190]], 400)]);

    instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'c', media: [instagramJpeg()])]);
})->throws(ProviderAuthException::class);

it('rejects a resumed-chain anchor since this network never threads', function () {
    instagramProvider()->post(instagramIntegration(), [
        (new PostPayloadDto(content: 'hello', media: [instagramJpeg()]))->withReplyToReleaseId('ig-post-999'),
    ]);
})->throws(ProviderPermanentException::class);

it('refuses a redirect from graph instead of following it', function () {
    Http::fake(['graph.instagram.com/v26.0/ig-account-1/media' => Http::response('SECRET', 302, ['Location' => 'http://169.254.169.254/'])]);

    try {
        instagramProvider()->post(instagramIntegration(), [new PostPayloadDto(content: 'c', media: [instagramJpeg()])]);
        test()->fail('Expected a permanent exception.');
    } catch (ProviderPermanentException $e) {
        expect($e->getMessage())->not->toContain('169.254.169.254')
            ->and($e->getMessage())->not->toContain('SECRET');
    }

    Http::assertSentCount(1);
});
