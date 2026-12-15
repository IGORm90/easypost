<?php

use App\Models\Integration;
use App\Social\Contracts\DeclaresAuthFields;
use App\Social\Contracts\ManualTokenAuth;
use App\Social\Contracts\SupportsRefresh;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderPartialFailureException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\ProviderRegistry;
use App\Social\Providers\ThreadsProvider;
use Illuminate\Support\Facades\Http;

/*
 * Threads adapter. OAuth against one operator-registered Meta app
 * (config('services.meta_threads')) -- NOT ManualTokenAuth, NOT
 * DeclaresAuthFields, so `GET /api/providers` reports
 * `auth_type: 'oauth'` with an empty `auth_fields`. Unlike the other two
 * Meta providers, Threads models a native reply chain --
 * supportsThreads: true.
 */

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.meta_threads.client_id' => 'threads-client-id',
        'services.meta_threads.client_secret' => 'threads-client-secret',
        'services.meta.container_poll_max_attempts' => 2,
        'services.meta.container_poll_delay_seconds' => 0,
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function threadsIntegration(array $overrides = []): Integration
{
    return Integration::factory()->create(array_merge([
        'provider_identifier' => 'meta-threads',
        'token' => 'threads-long-lived-token',
        'internal_id' => 'threads-user-1',
        'name' => '@brand',
        'settings' => [],
    ], $overrides));
}

function threadsProvider(): ThreadsProvider
{
    $provider = app(ProviderRegistry::class)->get('meta-threads');

    assert($provider instanceof ThreadsProvider);

    return $provider;
}

// --- registry / contracts ------------------------------------------------

it('resolves meta-threads from the provider registry as an oauth-only provider', function () {
    $provider = threadsProvider();

    expect($provider)->toBeInstanceOf(ThreadsProvider::class)
        ->and($provider->identifier())->toBe('meta-threads')
        ->and($provider->name())->toBe('Threads')
        ->and($provider)->not->toBeInstanceOf(ManualTokenAuth::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresAuthFields::class)
        ->and($provider)->toBeInstanceOf(SupportsRefresh::class)
        ->and($provider->capabilities()->supportsThreads)->toBeTrue()
        ->and($provider->capabilities()->requiresMedia)->toBeFalse();
});

// --- generateAuthUrl() / authenticate() -------------------------------------

it('builds an authorize url on threads.com with threads scopes', function () {
    $url = threadsProvider()->generateAuthUrl('state-1', 'https://app.test/integrations/callback');

    parse_str((string) parse_url($url->url, PHP_URL_QUERY), $query);

    expect($url->url)->toStartWith('https://threads.com/oauth/authorize?')
        ->and($query['scope'])->toContain('threads_basic')->toContain('threads_content_publish')->toContain('threads_delete')->toContain('threads_manage_replies')
        ->and($url->extra['code_verifier'])->toBeString()
        ->and($url->extra['code_verifier'])->not->toBeEmpty();
});

it('exchanges the code on graph.threads.com, extends the token, and fetches the profile', function () {
    Http::fake([
        'graph.threads.com/oauth/access_token' => Http::response(['access_token' => 'short-lived', 'user_id' => 'threads-user-1']),
        'graph.threads.com/access_token*' => Http::response(['access_token' => 'long-lived', 'expires_in' => 5_184_000]),
        'graph.threads.com/v1.0/me*' => Http::response(['id' => 'threads-user-1', 'username' => 'brand', 'threads_profile_picture_url' => 'https://cdn.test/me.jpg']),
    ]);

    $result = threadsProvider()->authenticate(['code' => 'code-1', 'code_verifier' => 'v1'], 'https://app.test/callback');

    Http::assertSent(fn ($request) => $request->url() !== 'https://graph.threads.com/oauth/access_token'
        || ($request['code'] === 'code-1' && $request['code_verifier'] === 'v1'));

    expect($result->internalId)->toBe('threads-user-1')
        ->and($result->name)->toBe('@brand')
        ->and($result->token)->toBe('long-lived')
        ->and($result->picture)->toBe('https://cdn.test/me.jpg');
});

it('strips the "#_" fragment Threads appends to the redirect code before exchanging it', function () {
    Http::fake([
        'graph.threads.com/oauth/access_token' => Http::response(['access_token' => 'short', 'expires_in' => 3600]),
        'graph.threads.com/access_token*' => Http::response(['access_token' => 'long', 'expires_in' => 5_184_000]),
        'graph.threads.com/v1.0/me*' => Http::response(['id' => 'threads-user-1', 'username' => 'brand']),
    ]);

    threadsProvider()->authenticate(['code' => 'abc#_'], 'https://app.test/callback');

    Http::assertSent(fn ($request) => $request->url() === 'https://graph.threads.com/oauth/access_token'
        && $request['code'] === 'abc');
});

it('rejects authenticate() with no code before any network call', function () {
    threadsProvider()->authenticate([], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

// --- deletePost() ------------------------------------------------------------

it('deletes a published thread with a DELETE to the versioned media id', function () {
    Http::fake(['graph.threads.com/v1.0/9001*' => Http::response(['success' => true, 'deleted_id' => '9001'])]);

    threadsProvider()->deletePost(threadsIntegration(), '9001');

    // Meta reads the token from the query string; Laravel would put a
    // delete() payload in the body, where Graph ignores it.
    Http::assertSent(function ($request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'DELETE'
            && str_starts_with($request->url(), 'https://graph.threads.com/v1.0/9001')
            && ($query['access_token'] ?? null) === 'threads-long-lived-token'
            && $request->body() === '';
    });
});

it('surfaces the Graph error when Threads refuses the delete', function () {
    Http::fake(['graph.threads.com/*' => Http::response(['error' => ['message' => 'Unsupported delete request', 'code' => 100]], 400)]);

    threadsProvider()->deletePost(threadsIntegration(), '9001');
})->throws(ProviderPermanentException::class);

// --- refresh() ---------------------------------------------------------------

it('refreshes via th_refresh_token with the stored token alone', function () {
    Http::fake(['graph.threads.com/refresh_access_token*' => Http::response(['access_token' => 'rotated', 'expires_in' => 5_184_000])]);

    $result = threadsProvider()->refresh(threadsIntegration());

    Http::assertSent(fn ($request) => $request['grant_type'] === 'th_refresh_token'
        && $request['access_token'] === 'threads-long-lived-token'
        && ! isset($request['client_secret']));

    expect($result->token)->toBe('rotated');
});

it('throws a permanent auth exception when refresh has no stored token', function () {
    threadsProvider()->refresh(threadsIntegration(['token' => '']));
})->throws(ProviderAuthException::class);

// --- post() / single segment ---------------------------------------------------

it('publishes a text-only segment as a TEXT container', function () {
    Http::fake([
        'graph.threads.com/v1.0/thread-*' => Http::response(['permalink' => 'https://www.threads.com/@brand/post/abc']),
        'graph.threads.com/v1.0/threads-user-1/threads' => Http::response(['id' => 'container-1']),
        'graph.threads.com/v1.0/container-1?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.threads.com/v1.0/threads-user-1/threads_publish' => Http::response(['id' => 'thread-1']),
    ]);

    $result = threadsProvider()->post(threadsIntegration(), [new PostPayloadDto(content: 'hello threads')]);

    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/threads-user-1/threads')
        || ($request['media_type'] === 'TEXT' && $request['text'] === 'hello threads'));

    expect($result[0]->releaseId)->toBe('thread-1');
});

it('publishes an image segment as an IMAGE container built from the public url', function () {
    Http::fake([
        'graph.threads.com/v1.0/thread-*' => Http::response(['permalink' => 'https://www.threads.com/@brand/post/abc']),
        'graph.threads.com/v1.0/threads-user-1/threads' => Http::response(['id' => 'container-2']),
        'graph.threads.com/v1.0/container-2?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.threads.com/v1.0/threads-user-1/threads_publish' => Http::response(['id' => 'thread-2']),
    ]);

    $media = new MediaDto(path: '/tmp/x.png', mimeType: 'image/png', publicUrl: 'https://cdn.test/x.png');

    threadsProvider()->post(threadsIntegration(), [new PostPayloadDto(content: 'with a picture', media: [$media])]);

    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/threads-user-1/threads')
        || ($request['media_type'] === 'IMAGE' && $request['image_url'] === 'https://cdn.test/x.png'));
});

it('polls the container through the "status" field and accepts either key in the answer', function () {
    Http::fake([
        'graph.threads.com/v1.0/thread-*' => Http::response(['permalink' => 'https://www.threads.com/@brand/post/abc']),
        'graph.threads.com/v1.0/threads-user-1/threads' => Http::response(['id' => 'container-s']),
        'graph.threads.com/v1.0/container-s?*' => Http::response(['status' => 'FINISHED']),
        'graph.threads.com/v1.0/threads-user-1/threads_publish' => Http::response(['id' => 'thread-s']),
    ]);

    $result = threadsProvider()->post(threadsIntegration(), [new PostPayloadDto(content: 'status field')]);

    Http::assertSent(fn ($request) => ! str_contains($request->url(), 'container-s?')
        || $request['fields'] === 'status');

    expect($result[0]->releaseId)->toBe('thread-s');
});

it('returns the permalink of every published segment as its release url', function () {
    Http::fake([
        'graph.threads.com/v1.0/thread-root?*' => Http::response(['permalink' => 'https://www.threads.com/@brand/post/root']),
        'graph.threads.com/v1.0/thread-reply?*' => Http::response(['permalink' => 'https://www.threads.com/@brand/post/reply']),
        'graph.threads.com/v1.0/threads-user-1/threads' => Http::sequence()->push(['id' => 'container-root'])->push(['id' => 'container-reply']),
        'graph.threads.com/v1.0/container-*' => Http::response(['status_code' => 'FINISHED']),
        'graph.threads.com/v1.0/threads-user-1/threads_publish' => Http::sequence()->push(['id' => 'thread-root'])->push(['id' => 'thread-reply']),
    ]);

    $result = threadsProvider()->post(threadsIntegration(), [new PostPayloadDto(content: 'a'), new PostPayloadDto(content: 'b')]);

    expect($result[0]->releaseUrl)->toBe('https://www.threads.com/@brand/post/root')
        ->and($result[1]->releaseUrl)->toBe('https://www.threads.com/@brand/post/reply');
});

it('keeps a published segment published when its permalink cannot be fetched', function () {
    Http::fake([
        'graph.threads.com/v1.0/thread-root?*' => Http::response(['error' => ['message' => 'boom', 'code' => 2]], 500),
        'graph.threads.com/v1.0/threads-user-1/threads' => Http::response(['id' => 'container-root']),
        'graph.threads.com/v1.0/container-root?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.threads.com/v1.0/threads-user-1/threads_publish' => Http::response(['id' => 'thread-root']),
    ]);

    $result = threadsProvider()->post(threadsIntegration(), [new PostPayloadDto(content: 'root')]);

    expect($result[0]->releaseId)->toBe('thread-root')
        ->and($result[0]->releaseUrl)->toBeNull();
});

it('fails permanently when an image segment has no public url', function () {
    threadsProvider()->post(threadsIntegration(), [
        new PostPayloadDto(content: 'no url', media: [new MediaDto(path: '/tmp/x.png', mimeType: 'image/png')]),
    ]);
})->throws(ProviderPermanentException::class);

// --- post() / threading ---------------------------------------------------------

it('replies each later segment to the previous one it just published', function () {
    Http::fake([
        'graph.threads.com/v1.0/thread-*' => Http::response(['permalink' => 'https://www.threads.com/@brand/post/abc']),
        'graph.threads.com/v1.0/threads-user-1/threads' => Http::sequence()
            ->push(['id' => 'container-root'])
            ->push(['id' => 'container-reply']),
        'graph.threads.com/v1.0/container-root?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.threads.com/v1.0/container-reply?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.threads.com/v1.0/threads-user-1/threads_publish' => Http::sequence()
            ->push(['id' => 'thread-root'])
            ->push(['id' => 'thread-reply']),
    ]);

    $result = threadsProvider()->post(threadsIntegration(), [
        new PostPayloadDto(content: 'root'),
        new PostPayloadDto(content: 'reply'),
    ]);

    Http::assertSent(function ($request) {
        if (! str_ends_with($request->url(), '/threads-user-1/threads') || ($request['reply_to_id'] ?? null) === null) {
            return true;
        }

        return $request['reply_to_id'] === 'thread-root';
    });

    expect($result[0]->releaseId)->toBe('thread-root')
        ->and($result[1]->releaseId)->toBe('thread-reply');
});

it('honours a resumed chain\'s reply_to_id on the first segment', function () {
    Http::fake([
        'graph.threads.com/v1.0/thread-*' => Http::response(['permalink' => 'https://www.threads.com/@brand/post/abc']),
        'graph.threads.com/v1.0/threads-user-1/threads' => Http::response(['id' => 'container-resumed']),
        'graph.threads.com/v1.0/container-resumed?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.threads.com/v1.0/threads-user-1/threads_publish' => Http::response(['id' => 'thread-resumed']),
    ]);

    threadsProvider()->post(threadsIntegration(), [
        (new PostPayloadDto(content: 'the tail'))->withReplyToReleaseId('thread-already-published'),
    ]);

    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/threads-user-1/threads')
        || $request['reply_to_id'] === 'thread-already-published');
});

it('throws a partial failure carrying already-published results when a later segment fails', function () {
    Http::fake([
        'graph.threads.com/v1.0/thread-*' => Http::response(['permalink' => 'https://www.threads.com/@brand/post/abc']),
        'graph.threads.com/v1.0/threads-user-1/threads' => Http::sequence()
            ->push(['id' => 'container-root'])
            ->push(['error' => ['message' => 'rejected', 'code' => 100]], 400),
        'graph.threads.com/v1.0/container-root?*' => Http::response(['status_code' => 'FINISHED']),
        'graph.threads.com/v1.0/threads-user-1/threads_publish' => Http::response(['id' => 'thread-root']),
    ]);

    try {
        threadsProvider()->post(threadsIntegration(), [
            new PostPayloadDto(content: 'root'),
            new PostPayloadDto(content: 'this one fails'),
        ]);
        test()->fail('Expected a partial failure exception.');
    } catch (ProviderPartialFailureException $e) {
        expect($e->published)->toHaveKey(0)
            ->and($e->published[0]->releaseId)->toBe('thread-root')
            ->and($e->published)->not->toHaveKey(1);
    }
});

// --- configurable hosts -----------------------------------------------------------

it('takes the authorize and graph hosts from config so a rollback needs no release', function () {
    config([
        'services.meta_threads.authorize_host' => 'threads.net',
        'services.meta_threads.graph_host' => 'graph.threads.net',
    ]);
    Http::fake(['graph.threads.net/refresh_access_token*' => Http::response(['access_token' => 'rotated', 'expires_in' => 5_184_000])]);

    $url = threadsProvider()->generateAuthUrl('s', 'https://app.test/cb');
    threadsProvider()->refresh(threadsIntegration());

    expect($url->url)->toStartWith('https://threads.net/oauth/authorize?');
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://graph.threads.net/refresh_access_token'));
});
