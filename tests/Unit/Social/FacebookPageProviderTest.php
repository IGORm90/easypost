<?php

use App\Logging\RedactSensitiveContext;
use App\Models\Integration;
use App\Social\Contracts\DeclaresAuthFields;
use App\Social\Contracts\DeclaresUpdatableSettings;
use App\Social\Contracts\ManualTokenAuth;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\RequiresChannelSelection;
use App\Social\Contracts\SupportsOptions;
use App\Social\Contracts\SupportsRefresh;
use App\Social\Dto\AuthResultDto;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderRateLimitException;
use App\Social\Exceptions\ProviderTransientException;
use App\Social\ProviderRegistry;
use App\Social\Providers\FacebookPageProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\LogRecord;

/*
 * Facebook Page adapter. OAuth against one operator-registered Meta app
 * (config('services.facebook_page')) -- NOT ManualTokenAuth, NOT
 * DeclaresAuthFields, so `GET /api/providers` reports
 * `auth_type: 'oauth'` with an empty `auth_fields`, which is what lets
 * the SPA's fast-connect branch skip the modal entirely.
 */

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.facebook_page.client_id' => 'fb-client-id',
        'services.facebook_page.client_secret' => 'fb-client-secret',
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function facebookPageIntegration(array $overrides = []): Integration
{
    return Integration::factory()->create(array_merge([
        'provider_identifier' => 'facebook-page',
        'token' => 'page-token-1',
        'internal_id' => 'page-1',
        'name' => 'My Page',
        'settings' => [],
    ], $overrides));
}

function facebookPageProvider(): FacebookPageProvider
{
    $provider = app(ProviderRegistry::class)->get('facebook-page');

    assert($provider instanceof FacebookPageProvider);

    return $provider;
}

// --- registry / contracts ------------------------------------------------

it('resolves facebook-page from the provider registry as an oauth-only provider', function () {
    $provider = facebookPageProvider();

    expect($provider)->toBeInstanceOf(FacebookPageProvider::class)
        ->and($provider->identifier())->toBe('facebook-page')
        ->and($provider->name())->toBe('Facebook Page')
        ->and($provider)->not->toBeInstanceOf(ManualTokenAuth::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresAuthFields::class)
        ->and($provider)->toBeInstanceOf(RequiresChannelSelection::class)
        // A page token has no expiry and the page is the channel: nothing to
        // refresh and nothing left to choose in the channel's settings.
        ->and($provider)->not->toBeInstanceOf(SupportsRefresh::class)
        ->and($provider)->not->toBeInstanceOf(SupportsOptions::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresUpdatableSettings::class);
});

it('reports whether its app credentials are configured', function () {
    expect(facebookPageProvider())->toBeInstanceOf(ReportsConfiguration::class)
        ->and(facebookPageProvider()->isConfigured())->toBeTrue();

    config(['services.facebook_page.client_secret' => '']);

    expect(facebookPageProvider()->isConfigured())->toBeFalse();
});

// --- generateAuthUrl() -----------------------------------------------------

it('builds an authorize url carrying the state, PKCE challenge and scopes, and returns the verifier in extra', function () {
    $url = facebookPageProvider()->generateAuthUrl('opaque-state-value', 'https://app.test/integrations/callback');

    parse_str((string) parse_url($url->url, PHP_URL_QUERY), $query);

    expect($url->url)->toStartWith('https://www.facebook.com/v26.0/dialog/oauth?')
        ->and($query['state'])->toBe('opaque-state-value')
        ->and($query['redirect_uri'])->toBe('https://app.test/integrations/callback')
        ->and($query['client_id'])->toBe('fb-client-id')
        ->and($query['scope'])->toContain('pages_show_list')->toContain('pages_manage_posts')
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['code_challenge'])->not->toBeEmpty()
        ->and($url->extra['code_verifier'])->toBeString()
        ->and($url->extra['code_verifier'])->not->toBeEmpty();
});

it('takes the Graph API version from config for both the authorize dialog and Graph calls', function () {
    config(['services.meta.graph_version' => 'v99.0']);

    $url = facebookPageProvider()->generateAuthUrl('state', 'https://app.test/callback');

    expect($url->url)->toStartWith('https://www.facebook.com/v99.0/dialog/oauth?');

    Http::fake([
        'graph.facebook.com/v99.0/oauth/access_token*' => Http::sequence()
            ->push(['access_token' => 'short', 'expires_in' => 3600])
            ->push(['access_token' => 'long', 'expires_in' => 5_184_000]),
        'graph.facebook.com/v99.0/me*' => Http::response(['id' => '1', 'name' => 'Jane']),
    ]);

    facebookPageProvider()->authenticate(['code' => 'c'], 'https://app.test/callback');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/v99.0/'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/v21.0/'));
});

it('fails permanently when the client id is not configured', function () {
    config(['services.facebook_page.client_id' => null]);

    facebookPageProvider()->generateAuthUrl('state', 'https://app.test/callback');
})->throws(ProviderPermanentException::class);

// --- authenticate() ---------------------------------------------------------

it('exchanges the code, immediately extends to a long-lived token, and fetches the profile', function () {
    Http::fake([
        'graph.facebook.com/v26.0/oauth/access_token*' => Http::sequence()
            ->push(['access_token' => 'short-lived-token', 'expires_in' => 3600])
            ->push(['access_token' => 'long-lived-token', 'expires_in' => 5_184_000]),
        'graph.facebook.com/v26.0/me*' => Http::response(['id' => '10000000001', 'name' => 'Jane Doe']),
    ]);

    $result = facebookPageProvider()->authenticate(
        ['code' => 'auth-code-123', 'code_verifier' => 'verifier-abc'],
        'https://app.test/integrations/callback',
    );

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'oauth/access_token') || ($request['code'] ?? null) === null) {
            return true;
        }

        return $request['code'] === 'auth-code-123' && $request['code_verifier'] === 'verifier-abc';
    });

    Http::assertSent(fn ($request) => ! str_contains($request->url(), 'oauth/access_token')
        || ($request['grant_type'] ?? null) !== 'fb_exchange_token'
        || $request['fb_exchange_token'] === 'short-lived-token');

    expect($result->internalId)->toBe('10000000001')
        ->and($result->name)->toBe('Jane Doe')
        ->and($result->token)->toBe('long-lived-token')
        ->and($result->expiresAt?->diffInSeconds(now()->addSeconds(5_184_000)))->toBeLessThan(2);
});

it('rejects authenticate() with no code before any network call', function () {
    facebookPageProvider()->authenticate([], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

// --- login configuration ----------------------------------------------------

it('sends the Facebook Login for Business configuration instead of scopes when one is set', function () {
    config(['services.facebook_page.login_config_id' => 'cfg-123']);

    $url = facebookPageProvider()->generateAuthUrl('state', 'https://app.test/callback');
    parse_str((string) parse_url($url->url, PHP_URL_QUERY), $query);

    expect($query['config_id'])->toBe('cfg-123')
        ->and($query)->not->toHaveKey('scope');
});

// --- selectableChannels() ----------------------------------------------------

function facebookUserAuth(): AuthResultDto
{
    return new AuthResultDto(internalId: '10000000001', name: 'Jane Doe', token: 'fb-long-lived-token');
}

/**
 * @param  list<string>  $tasks
 * @return array<string, mixed>
 */
function facebookPageRow(string $id, string $name, array $tasks = ['CREATE_CONTENT', 'MANAGE'], string $token = 'page-token'): array
{
    return [
        'id' => $id,
        'name' => $name,
        'access_token' => $token.'-'.$id,
        'tasks' => $tasks,
        'picture' => ['data' => ['url' => "https://cdn.test/{$id}.jpg"]],
    ];
}

it('lists the pages the user can publish to, with their pictures', function () {
    Http::fake(['graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => [
        facebookPageRow('page-1', 'My Page'),
        facebookPageRow('page-2', 'Analyst Only', ['ANALYZE']),
        facebookPageRow('page-3', 'Other Page', ['CREATE_CONTENT']),
    ]])]);

    $options = facebookPageProvider()->selectableChannels(facebookUserAuth());

    expect($options)->toBe([
        ['value' => 'page-1', 'label' => 'My Page', 'picture' => 'https://cdn.test/page-1.jpg'],
        ['value' => 'page-3', 'label' => 'Other Page', 'picture' => 'https://cdn.test/page-3.jpg'],
    ]);

    Http::assertSent(fn ($request) => $request['access_token'] === 'fb-long-lived-token'
        && str_contains((string) $request['fields'], 'tasks'));
});

it('answers a user with no pages with an empty list, not an error', function () {
    Http::fake([
        'graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => []]),
        'graph.facebook.com/v26.0/debug_token*' => Http::response(['data' => ['is_valid' => true]]),
    ]);

    expect(facebookPageProvider()->selectableChannels(facebookUserAuth()))->toBe([]);
});

it('logs why no page was offered, without leaking any token', function () {
    Http::fake([
        'graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => [
            facebookPageRow('page-1', 'Analyst Only', ['ANALYZE'], 'secret-page-token'),
            ['id' => 'page-2', 'name' => 'No Token', 'tasks' => ['CREATE_CONTENT']],
        ]]),
        'graph.facebook.com/v26.0/debug_token*' => Http::response(['data' => ['is_valid' => true]]),
    ]);

    Log::shouldReceive('warning')->once()->withArgs(function (string $message, array $context): bool {
        return $message === 'Facebook page listing returned no publishable page.'
            && $context['returned'] === 2
            && $context['publishable'] === 0
            && $context['skipped'] === [
                ['id' => 'page-1', 'reason' => 'no_publish_task', 'tasks' => ['ANALYZE']],
                ['id' => 'page-2', 'reason' => 'missing_access_token', 'tasks' => ['CREATE_CONTENT']],
            ]
            && ! str_contains(json_encode($context), 'secret-page-token');
    });

    expect(facebookPageProvider()->selectableChannels(facebookUserAuth()))->toBe([]);
});

it('logs which permissions and pages the token was granted when the listing is empty', function () {
    Http::fake([
        'graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => []]),
        'graph.facebook.com/v26.0/debug_token*' => Http::response(['data' => [
            'is_valid' => true,
            'type' => 'USER',
            'scopes' => ['pages_show_list', 'public_profile'],
            'granular_scopes' => [['scope' => 'pages_show_list', 'target_ids' => ['111']]],
        ]]),
    ]);

    Log::shouldReceive('warning')->once()->withArgs(function (string $message, array $context): bool {
        return $context['grant']['is_valid'] === true
            && $context['grant']['scopes'] === ['pages_show_list', 'public_profile']
            && $context['grant']['granular_scopes'] === [['scope' => 'pages_show_list', 'target_ids' => ['111']]]
            && ! str_contains(json_encode($context), 'fb-long-lived-token')
            && ! str_contains(json_encode($context), 'fb-client-secret');
    });

    facebookPageProvider()->selectableChannels(facebookUserAuth());

    Http::assertSent(fn ($request) => str_contains($request->url(), 'debug_token')
        && $request['input_token'] === 'fb-long-lived-token');
});

it('keeps the grant diagnosis readable after the log redactor has run', function () {
    Http::fake([
        'graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => []]),
        'graph.facebook.com/v26.0/debug_token*' => Http::response(['data' => [
            'is_valid' => true,
            'scopes' => ['pages_show_list'],
            'granular_scopes' => [['scope' => 'pages_show_list', 'target_ids' => ['111']]],
        ]]),
    ]);

    $captured = null;
    Log::shouldReceive('warning')->once()->withArgs(function (string $message, array $context) use (&$captured): bool {
        $captured = $context;

        return true;
    });

    facebookPageProvider()->selectableChannels(facebookUserAuth());

    $record = (new RedactSensitiveContext)(new LogRecord(new DateTimeImmutable, 'test', Level::Warning, 'm', $captured));

    expect($record->context['grant']['scopes'])->toBe(['pages_show_list'])
        ->and($record->context['grant']['granular_scopes'][0]['target_ids'])->toBe(['111']);
});

it('still answers an empty list when the token inspection itself fails', function () {
    Http::fake([
        'graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => []]),
        'graph.facebook.com/v26.0/debug_token*' => Http::response(['error' => ['code' => 1, 'message' => 'boom']], 500),
    ]);

    Log::shouldReceive('warning')->withArgs(fn (string $message): bool => true);

    expect(facebookPageProvider()->selectableChannels(facebookUserAuth()))->toBe([]);
});

it('logs an empty listing too, so a sign-in that granted no page is visible', function () {
    Http::fake([
        'graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => []]),
        'graph.facebook.com/v26.0/debug_token*' => Http::response(['data' => ['is_valid' => true]]),
    ]);

    Log::shouldReceive('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $context['returned'] === 0 && $context['skipped'] === [],
    );

    facebookPageProvider()->selectableChannels(facebookUserAuth());
});

it('follows the paging cursor so pages past the first batch are offered', function () {
    Http::fake(['graph.facebook.com/v26.0/me/accounts*' => Http::sequence()
        ->push(['data' => [facebookPageRow('page-1', 'One')], 'paging' => ['cursors' => ['after' => 'CUR1'], 'next' => 'https://graph.facebook.com/next']])
        ->push(['data' => [facebookPageRow('page-2', 'Two')], 'paging' => ['cursors' => ['after' => 'CUR2']]]),
    ]);

    $values = array_column(facebookPageProvider()->selectableChannels(facebookUserAuth()), 'value');

    expect($values)->toBe(['page-1', 'page-2']);
    Http::assertSent(fn ($request) => ($request['after'] ?? null) === 'CUR1');
});

// --- channelFor() ------------------------------------------------------------

it('builds a channel from the page, keeping its own non-expiring token', function () {
    Http::fake(['graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => [
        facebookPageRow('page-1', 'My Page'),
        facebookPageRow('page-3', 'Other Page'),
    ]])]);

    $channel = facebookPageProvider()->channelFor(facebookUserAuth(), 'page-3');

    expect($channel->internalId)->toBe('page-3')
        ->and($channel->name)->toBe('Other Page')
        ->and($channel->token)->toBe('page-token-page-3')
        ->and($channel->expiresAt)->toBeNull()
        ->and($channel->refreshToken)->toBeNull()
        ->and($channel->picture)->toBe('https://cdn.test/page-3.jpg');
});

it('refuses a page that is not offered any more', function () {
    Http::fake(['graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => [facebookPageRow('page-1', 'My Page')]])]);

    facebookPageProvider()->channelFor(facebookUserAuth(), 'page-9');
})->throws(ProviderPermanentException::class);

it('refuses a page the user cannot publish to', function () {
    Http::fake([
        'graph.facebook.com/v26.0/me/accounts*' => Http::response(['data' => [facebookPageRow('page-2', 'Analyst Only', ['ANALYZE'])]]),
        'graph.facebook.com/v26.0/debug_token*' => Http::response(['data' => ['is_valid' => true]]),
    ]);

    facebookPageProvider()->channelFor(facebookUserAuth(), 'page-2');
})->throws(ProviderPermanentException::class);

// --- post() -------------------------------------------------------------------

it('publishes a text post to the page using the stored page token, with no lookup first', function () {
    Http::fake([
        'graph.facebook.com/v26.0/page-1/feed*' => Http::response(['id' => 'page-1_123']),
        'graph.facebook.com/v26.0/page-1_123*' => Http::response(['permalink_url' => 'https://www.facebook.com/page-1/posts/123']),
    ]);

    $result = facebookPageProvider()->post(facebookPageIntegration(), [
        new PostPayloadDto(content: 'hello world'),
    ]);

    Http::assertSent(fn ($request) => ! str_contains($request->url(), '/page-1/feed')
        || ($request['message'] === 'hello world' && $request['access_token'] === 'page-token-1'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'me/accounts'));

    expect($result[0]->releaseId)->toBe('page-1_123')
        ->and($result[0]->releaseUrl)->toBe('https://www.facebook.com/page-1/posts/123');
});

it('publishes a photo post when the segment carries one image', function () {
    Http::fake([
        'graph.facebook.com/v26.0/page-1/photos*' => Http::response(['id' => 'photo-1', 'post_id' => 'page-1_456']),
        'graph.facebook.com/v26.0/page-1_456*' => Http::response(['permalink_url' => 'https://www.facebook.com/page-1/posts/456']),
    ]);

    $media = new MediaDto(path: __FILE__, mimeType: 'image/png', originalFilename: 'photo.png');

    $result = facebookPageProvider()->post(facebookPageIntegration(), [
        new PostPayloadDto(content: 'a caption', media: [$media]),
    ]);

    expect($result[0]->releaseId)->toBe('page-1_456')
        ->and($result[0]->releaseUrl)->toBe('https://www.facebook.com/page-1/posts/456');
});

it('still reports the post as published when the link lookup fails', function () {
    // The post is out: a failed permalink lookup must neither throw (the
    // pipeline would retry and publish it twice) nor invent a link.
    Http::fake([
        'graph.facebook.com/v26.0/page-1/feed*' => Http::response(['id' => 'page-1_123']),
        'graph.facebook.com/v26.0/page-1_123*' => Http::response('upstream error', 503),
    ]);

    $result = facebookPageProvider()->post(facebookPageIntegration(), [new PostPayloadDto(content: 'hello')]);

    expect($result[0]->releaseId)->toBe('page-1_123')
        ->and($result[0]->releaseUrl)->toBeNull();
});

it('maps a revoked page token to an auth exception so the channel is flagged for reconnection', function () {
    Http::fake(['graph.facebook.com/v26.0/page-1/feed*' => Http::response([
        'error' => ['message' => 'Error validating access token', 'code' => 190],
    ], 400)]);

    facebookPageProvider()->post(facebookPageIntegration(), [new PostPayloadDto(content: 'hello')]);
})->throws(ProviderAuthException::class);

it('rejects a resumed-chain anchor since this network never threads', function () {
    facebookPageProvider()->post(facebookPageIntegration(), [
        (new PostPayloadDto(content: 'hello'))->withReplyToReleaseId('page-1_999'),
    ]);
})->throws(ProviderPermanentException::class);

// --- error mapping ------------------------------------------------------------

it('maps a rate-limit error code to ProviderRateLimitException', function () {
    Http::fake(['graph.facebook.com/v26.0/me/accounts*' => Http::response([
        'error' => ['message' => 'Application request limit reached', 'code' => 4],
    ], 400)]);

    facebookPageProvider()->selectableChannels(facebookUserAuth());
})->throws(ProviderRateLimitException::class);

it('maps an ordinary 5xx to ProviderTransientException', function () {
    Http::fake(['graph.facebook.com/v26.0/me/accounts*' => Http::response('upstream error', 503)]);

    facebookPageProvider()->selectableChannels(facebookUserAuth());
})->throws(ProviderTransientException::class);

it('does not leak the access token through the exception chain on a network-level failure', function () {
    Http::fake(fn () => throw new ConnectionException('connection refused, token=fb-long-lived-token'));

    try {
        facebookPageProvider()->selectableChannels(facebookUserAuth());
        test()->fail('Expected a transient exception.');
    } catch (ProviderTransientException $e) {
        expect($e->getMessage())->not->toContain('fb-long-lived-token')
            ->and($e->getPrevious())->toBeNull();
    }
});

it('refuses a redirect from facebook instead of following it', function () {
    Http::fake(['graph.facebook.com/v26.0/me/accounts*' => Http::response('SECRET-BODY-NEVER-SHOWN', 302, [
        'Location' => 'http://169.254.169.254/latest/meta-data',
    ])]);

    try {
        facebookPageProvider()->selectableChannels(facebookUserAuth());
        test()->fail('Expected a permanent exception.');
    } catch (ProviderPermanentException $e) {
        expect($e->getMessage())->not->toContain('169.254.169.254')
            ->and($e->getMessage())->not->toContain('SECRET-BODY-NEVER-SHOWN');
    }

    Http::assertSentCount(1);
});

// --- capabilities --------------------------------------------------------------

it('declares capabilities with no default left unstated', function () {
    $capabilities = facebookPageProvider()->capabilities();

    expect($capabilities->supportsThreads)->toBeFalse()
        ->and($capabilities->maxThreadLength)->toBe(1)
        ->and($capabilities->requiresMedia)->toBeFalse()
        ->and($capabilities->supportedMarks)->toBe([]);
});
