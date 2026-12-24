<?php

use App\Models\Integration;
use App\Social\Contracts\DeclaresAuthFields;
use App\Social\Contracts\ManualTokenAuth;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\SupportsDeletion;
use App\Social\Contracts\SupportsMedia;
use App\Social\Contracts\SupportsRefresh;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderTransientException;
use App\Social\ProviderRegistry;
use App\Social\Providers\LinkedInProvider;
use App\Support\SafeRemoteHost;
use Illuminate\Support\Facades\Http;

/*
 * LinkedIn personal-profile adapter. OAuth against one operator-registered
 * app (config('services.linkedin')) with the self-serve "Share on
 * LinkedIn" + "Sign in with LinkedIn using OpenID Connect" products — NOT
 * ManualTokenAuth, NOT DeclaresAuthFields, so the SPA goes straight to
 * LinkedIn's authorize page. NOT SupportsRefresh: LinkedIn issues refresh
 * tokens only to approved partner apps, so the 60-day sign-in is renewed
 * by reconnecting (GLOSSARY: «Срок входа», «Переподключение»).
 */

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.linkedin.client_id' => 'li-client-id',
        'services.linkedin.client_secret' => 'li-client-secret',
        'services.linkedin.api_version' => '202611',
        'services.linkedin.video_poll_max_attempts' => 2,
        'services.linkedin.video_poll_delay_seconds' => 0,
    ]);
});

/**
 * Not persisted: the provider only reads the token and the member id off
 * the row, so a made model proves the same thing without a database.
 *
 * @param  array<string, mixed>  $overrides
 */
function linkedInIntegration(array $overrides = []): Integration
{
    return Integration::factory()->make(array_merge([
        'provider_identifier' => 'linkedin',
        'token' => 'li-access-token',
        'refresh_token' => null,
        'internal_id' => 'abc123',
        'settings' => [],
    ], $overrides));
}

function linkedInProvider(): LinkedInProvider
{
    $provider = app(ProviderRegistry::class)->get('linkedin');

    assert($provider instanceof LinkedInProvider);

    return $provider;
}

// --- registry / contracts ------------------------------------------------

it('resolves linkedin from the registry as an oauth-only provider that cannot refresh', function () {
    $provider = linkedInProvider();

    expect($provider->identifier())->toBe('linkedin')
        ->and($provider->name())->toBe('LinkedIn')
        ->and($provider)->not->toBeInstanceOf(ManualTokenAuth::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresAuthFields::class)
        ->and($provider)->not->toBeInstanceOf(SupportsRefresh::class)
        ->and($provider)->toBeInstanceOf(SupportsMedia::class)
        ->and($provider)->toBeInstanceOf(SupportsDeletion::class)
        ->and($provider)->toBeInstanceOf(ReportsConfiguration::class);
});

it('declares what a linkedin profile post can carry', function () {
    $caps = linkedInProvider()->capabilities();

    expect($caps->maxCharacters)->toBe(3000)
        ->and($caps->maxImages)->toBe(20)
        ->and($caps->maxVideos)->toBe(1)
        ->and($caps->supportsThreads)->toBeFalse()
        ->and($caps->maxThreadLength)->toBe(1)
        ->and($caps->supportedMarks)->toBe([])
        ->and($caps->allowsMixedMedia)->toBeFalse()
        ->and($caps->requiresMedia)->toBeFalse()
        ->and($caps->allowedMimeTypes)->toBe(['image/jpeg', 'image/png', 'image/gif', 'video/mp4'])
        ->and($caps->maxFileSizeBytes)->toBe(100_000_000);
});

it('reports itself unconfigured without a client id or secret', function (string $missing) {
    expect(linkedInProvider()->isConfigured())->toBeTrue();

    config(["services.linkedin.{$missing}" => null]);

    expect(linkedInProvider()->isConfigured())->toBeFalse();
})->with(['client_id', 'client_secret']);

// --- generateAuthUrl() -----------------------------------------------------

it('builds an authorize url carrying the state unmodified and the profile scopes', function () {
    $url = linkedInProvider()->generateAuthUrl('opaque-state-value', 'https://app.test/integrations/callback');

    parse_str((string) parse_url($url->url, PHP_URL_QUERY), $query);

    expect($url->url)->toStartWith('https://www.linkedin.com/oauth/v2/authorization?')
        ->and($query['response_type'])->toBe('code')
        ->and($query['client_id'])->toBe('li-client-id')
        ->and($query['state'])->toBe('opaque-state-value')
        ->and($query['redirect_uri'])->toBe('https://app.test/integrations/callback')
        ->and($query['scope'])->toBe('openid profile w_member_social')
        ->and($url->extra)->toBe([]);
});

it('fails permanently when the client id is not configured', function () {
    config(['services.linkedin.client_id' => null]);

    linkedInProvider()->generateAuthUrl('state', 'https://app.test/callback');
})->throws(ProviderPermanentException::class);

// --- authenticate() ---------------------------------------------------------

it('exchanges the code with the client secret in the form body and reads the member from userinfo', function () {
    Http::fake([
        'www.linkedin.com/oauth/v2/accessToken' => Http::response([
            'access_token' => 'fresh-access-token',
            'expires_in' => 5184000,
            'scope' => 'openid,profile,w_member_social',
        ]),
        'api.linkedin.com/v2/userinfo' => Http::response([
            'sub' => 'abc123',
            'name' => 'Ada Lovelace',
            'picture' => 'https://media.licdn.com/ada.jpg',
        ]),
    ]);

    $result = linkedInProvider()->authenticate(['code' => 'auth-code-123'], 'https://app.test/integrations/callback');

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), '/oauth/v2/accessToken')) {
            return true;
        }

        return $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'auth-code-123'
            && $request['redirect_uri'] === 'https://app.test/integrations/callback'
            && $request['client_id'] === 'li-client-id'
            && $request['client_secret'] === 'li-client-secret';
    });

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), '/v2/userinfo')) {
            return true;
        }

        return $request->header('Authorization')[0] === 'Bearer fresh-access-token';
    });

    expect($result->internalId)->toBe('abc123')
        ->and($result->name)->toBe('Ada Lovelace')
        ->and($result->token)->toBe('fresh-access-token')
        ->and($result->refreshToken)->toBeNull()
        ->and($result->expiresAt?->diffInSeconds(now()->addSeconds(5184000), absolute: true))->toBeLessThan(2)
        ->and($result->picture)->toBe('https://media.licdn.com/ada.jpg');
});

it('rejects authenticate() with no code before any network call', function () {
    linkedInProvider()->authenticate([], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

it('maps a rejected code exchange to an auth exception', function () {
    Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response(['error' => 'invalid_grant'], 400)]);

    linkedInProvider()->authenticate(['code' => 'stale'], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

it('refuses a userinfo answer without a member id', function () {
    Http::fake([
        'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 't', 'expires_in' => 5184000]),
        'api.linkedin.com/v2/userinfo' => Http::response(['name' => 'Nobody']),
    ]);

    linkedInProvider()->authenticate(['code' => 'c'], 'https://app.test/callback');
})->throws(ProviderAuthException::class);

// --- post(): text and little-text escaping ------------------------------------

/**
 * The body of the one /rest/posts call the test made.
 *
 * @return array<string, mixed>
 */
function sentLinkedInPost(): array
{
    $posts = Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/rest/posts'));

    expect($posts->count())->toBe(1);

    return $posts->first()[0]->data();
}

function fakeLinkedInPostCreated(string $urn = 'urn:li:share:7001'): void
{
    Http::fake(['api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => $urn])]);
}

it('publishes a text post as the member with the version and restli headers, returning the x-restli-id', function () {
    fakeLinkedInPostCreated('urn:li:share:7001');

    $results = linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: 'Hello LinkedIn')]);

    Http::assertSent(fn ($request) => $request->hasHeader('LinkedIn-Version', '202611')
        && $request->hasHeader('X-Restli-Protocol-Version', '2.0.0')
        && $request->header('Authorization')[0] === 'Bearer li-access-token');

    expect(sentLinkedInPost())->toBe([
        'author' => 'urn:li:person:abc123',
        'commentary' => 'Hello LinkedIn',
        'visibility' => 'PUBLIC',
        'distribution' => [
            'feedDistribution' => 'MAIN_FEED',
            'targetEntities' => [],
            'thirdPartyDistributionChannels' => [],
        ],
        'lifecycleState' => 'PUBLISHED',
        'isReshareDisabledByAuthor' => false,
    ]);

    expect($results)->toHaveCount(1)
        ->and($results[0]->releaseId)->toBe('urn:li:share:7001')
        ->and($results[0]->releaseUrl)->toBe('https://www.linkedin.com/feed/update/urn:li:share:7001/');
});

it('escapes every little-text reserved character so the text arrives verbatim', function (string $content, string $commentary) {
    fakeLinkedInPostCreated();

    linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: $content)]);

    expect(sentLinkedInPost()['commentary'])->toBe($commentary);
})->with([
    'parentheses and brackets' => ['(c) 2026 [draft]', '\(c\) 2026 \[draft\]'],
    'a # inside a word and an @' => ['C# and email@x.com', 'C\# and email\@x.com'],
    'markdown markers' => ['**bold** a_b ~x~', '\*\*bold\*\* a\_b \~x\~'],
    'angle and curly brackets, pipe' => ['<tag> {a|b}', '\<tag\> \{a\|b\}'],
    'a backslash' => ['C:\\dir', 'C:\\\\dir'],
    'a hashtag at the start' => ['#launch day', '#launch day'],
    'a hashtag after a space, with underscore and digit' => ['new #my_tag2 here', 'new #my_tag2 here'],
    'a hashtag after a newline' => ["line\n#tag", "line\n#tag"],
    'a cyrillic hashtag' => ['запуск #релиз', 'запуск #релиз'],
    'a bare # before a space' => ['# heading', '\# heading'],
    'a lone #' => ['#', '\#'],
    'a hashtag immediately followed by a reserved char' => ['#tag(1)', '#tag\(1\)'],
]);

it('refuses a chain of more than one segment before any request', function () {
    linkedInProvider()->post(linkedInIntegration(), [
        new PostPayloadDto(content: 'one'),
        new PostPayloadDto(content: 'two'),
    ]);
})->throws(ProviderPermanentException::class);

it('refuses a payload continuing an earlier post before any request', function () {
    linkedInProvider()->post(linkedInIntegration(), [
        new PostPayloadDto(content: 'reply', replyToReleaseId: 'urn:li:share:1'),
    ]);
})->throws(ProviderPermanentException::class);

it('fails permanently with LinkedIn\'s message when the post is refused', function () {
    Http::fake(['api.linkedin.com/rest/posts' => Http::response(['status' => 422, 'message' => 'commentary too long'], 422)]);

    expect(fn () => linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: 'x')]))
        ->toThrow(ProviderPermanentException::class, 'commentary too long');
});

it('maps a 401 on publish to an auth exception, so the channel is flagged for reconnect', function () {
    Http::fake(['api.linkedin.com/rest/posts' => Http::response(['message' => 'Expired access token'], 401)]);

    linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: 'x')]);
})->throws(ProviderAuthException::class);

it('refuses a 201 that carries no post id instead of recording a publish it cannot point to', function () {
    Http::fake(['api.linkedin.com/rest/posts' => Http::response('', 201)]);

    linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: 'x')]);
})->throws(ProviderTransientException::class);

// --- uploadMedia() and posts with media -------------------------------------

function linkedInTempFile(string $bytes): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'linkedin-media-');
    file_put_contents($tmp, $bytes);

    return $tmp;
}

afterEach(function () {
    SafeRemoteHost::stopFaking();
});

it('uploads an image through initializeUpload and a PUT of the bytes, returning the image urn', function () {
    SafeRemoteHost::fake(['www.linkedin.com' => ['198.51.100.30']]);

    Http::fake([
        'api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => [
            'uploadUrl' => 'https://www.linkedin.com/dms-uploads/img-1',
            'image' => 'urn:li:image:C4E10',
        ]]),
        'www.linkedin.com/dms-uploads/*' => Http::response('', 201),
    ]);

    $tmp = linkedInTempFile('fake-png-bytes');

    try {
        $result = linkedInProvider()->uploadMedia(linkedInIntegration(), new MediaDto(path: $tmp, mimeType: 'image/png', altText: 'a chart'));
    } finally {
        @unlink($tmp);
    }

    Http::assertSent(fn ($request) => str_contains($request->url(), '/rest/images?action=initializeUpload')
        && $request['initializeUploadRequest'] === ['owner' => 'urn:li:person:abc123']
        && $request->hasHeader('LinkedIn-Version', '202611'));

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && $request->url() === 'https://www.linkedin.com/dms-uploads/img-1'
        && $request->body() === 'fake-png-bytes'
        && $request->header('Authorization')[0] === 'Bearer li-access-token');

    expect($result->remoteId)->toBe('urn:li:image:C4E10')
        ->and($result->altText)->toBe('a chart');
});

it('rejects an upload url whose host SafeRemoteHost refuses', function () {
    Http::fake([
        'api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => [
            'uploadUrl' => 'https://169.254.169.254/upload',
            'image' => 'urn:li:image:X',
        ]]),
    ]);

    $tmp = linkedInTempFile('bytes');

    try {
        linkedInProvider()->uploadMedia(linkedInIntegration(), new MediaDto(path: $tmp, mimeType: 'image/png'));
    } finally {
        @unlink($tmp);
    }
})->throws(ProviderPermanentException::class);

it('uploads a video in the byte ranges LinkedIn returns, finalizes with the etags in order, and waits for AVAILABLE', function () {
    SafeRemoteHost::fake(['www.linkedin.com' => ['198.51.100.30']]);

    Http::fake([
        'api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(['value' => [
            'uploadInstructions' => [
                ['firstByte' => 0, 'lastByte' => 3, 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/part-1'],
                ['firstByte' => 4, 'lastByte' => 9, 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/part-2'],
            ],
            'uploadToken' => 'upload-token-1',
            'video' => 'urn:li:video:D5F10',
        ]]),
        'www.linkedin.com/dms-uploads/part-1' => Http::response('', 200, ['ETag' => 'etag-one']),
        'www.linkedin.com/dms-uploads/part-2' => Http::response('', 200, ['ETag' => 'etag-two']),
        'api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
        'api.linkedin.com/rest/videos/*' => Http::sequence()
            ->push(['status' => 'PROCESSING'])
            ->push(['status' => 'AVAILABLE']),
    ]);

    $tmp = linkedInTempFile('0123456789');

    try {
        $result = linkedInProvider()->uploadMedia(linkedInIntegration(), new MediaDto(path: $tmp, mimeType: 'video/mp4', sizeBytes: 10));
    } finally {
        @unlink($tmp);
    }

    Http::assertSent(fn ($request) => str_contains($request->url(), 'action=initializeUpload')
        && $request['initializeUploadRequest'] === [
            'owner' => 'urn:li:person:abc123',
            'fileSizeBytes' => 10,
            'uploadCaptions' => false,
            'uploadThumbnail' => false,
        ]);
    Http::assertSent(fn ($request) => $request->url() === 'https://www.linkedin.com/dms-uploads/part-1' && $request->body() === '0123');
    Http::assertSent(fn ($request) => $request->url() === 'https://www.linkedin.com/dms-uploads/part-2' && $request->body() === '456789');
    Http::assertSent(fn ($request) => str_contains($request->url(), 'action=finalizeUpload')
        && $request['finalizeUploadRequest'] === [
            'video' => 'urn:li:video:D5F10',
            'uploadToken' => 'upload-token-1',
            'uploadedPartIds' => ['etag-one', 'etag-two'],
        ]);
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && $request->url() === 'https://api.linkedin.com/rest/videos/'.rawurlencode('urn:li:video:D5F10'));

    expect($result->remoteId)->toBe('urn:li:video:D5F10');
});

/**
 * Fakes a one-part video upload whose processing poll answers $statuses in turn.
 *
 * @param  list<string>  $statuses
 */
function fakeLinkedInVideoUpload(array $statuses): void
{
    SafeRemoteHost::fake(['www.linkedin.com' => ['198.51.100.30']]);

    $poll = Http::sequence();

    foreach ($statuses as $status) {
        $poll->push(['status' => $status]);
    }

    Http::fake([
        'api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(['value' => [
            'uploadInstructions' => [['firstByte' => 0, 'lastByte' => 3, 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/part-1']],
            'uploadToken' => '',
            'video' => 'urn:li:video:V1',
        ]]),
        'www.linkedin.com/dms-uploads/part-1' => Http::response('', 200, ['ETag' => 'etag-one']),
        'api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
        'api.linkedin.com/rest/videos/*' => $poll,
    ]);
}

it('fails transiently when the video is still processing after the last poll', function () {
    fakeLinkedInVideoUpload(['PROCESSING', 'PROCESSING']);
    $tmp = linkedInTempFile('0123');

    try {
        linkedInProvider()->uploadMedia(linkedInIntegration(), new MediaDto(path: $tmp, mimeType: 'video/mp4', sizeBytes: 4));
    } finally {
        @unlink($tmp);
    }
})->throws(ProviderTransientException::class);

it('fails permanently when LinkedIn reports the video processing failed', function () {
    fakeLinkedInVideoUpload(['PROCESSING_FAILED']);
    $tmp = linkedInTempFile('0123');

    try {
        linkedInProvider()->uploadMedia(linkedInIntegration(), new MediaDto(path: $tmp, mimeType: 'video/mp4', sizeBytes: 4));
    } finally {
        @unlink($tmp);
    }
})->throws(ProviderPermanentException::class);

it('publishes a single image as content.media with its alt text', function () {
    fakeLinkedInPostCreated();

    linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: 'pic', media: [
        new MediaDto(path: '/tmp/x', mimeType: 'image/png', altText: 'a chart', remoteId: 'urn:li:image:A'),
    ])]);

    expect(sentLinkedInPost()['content'])->toBe(['media' => ['id' => 'urn:li:image:A', 'altText' => 'a chart']]);
});

it('publishes several images as content.multiImage in their order', function () {
    fakeLinkedInPostCreated();

    linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: 'pics', media: [
        new MediaDto(path: '/tmp/a', mimeType: 'image/png', remoteId: 'urn:li:image:A'),
        new MediaDto(path: '/tmp/b', mimeType: 'image/jpeg', altText: 'second', remoteId: 'urn:li:image:B'),
        new MediaDto(path: '/tmp/c', mimeType: 'image/gif', remoteId: 'urn:li:image:C'),
    ])]);

    expect(sentLinkedInPost()['content'])->toBe(['multiImage' => ['images' => [
        ['id' => 'urn:li:image:A'],
        ['id' => 'urn:li:image:B', 'altText' => 'second'],
        ['id' => 'urn:li:image:C'],
    ]]]);
});

it('publishes a video as content.media without alt text', function () {
    fakeLinkedInPostCreated();

    linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: 'clip', media: [
        new MediaDto(path: '/tmp/v', mimeType: 'video/mp4', altText: 'ignored', remoteId: 'urn:li:video:V'),
    ])]);

    expect(sentLinkedInPost()['content'])->toBe(['media' => ['id' => 'urn:li:video:V']]);
});

it('refuses media that never went through uploadMedia before any request', function () {
    linkedInProvider()->post(linkedInIntegration(), [new PostPayloadDto(content: 'pic', media: [
        new MediaDto(path: '/tmp/x', mimeType: 'image/png'),
    ])]);
})->throws(ProviderPermanentException::class);

// --- deletePost() -------------------------------------------------------------

it('deletes a post by its url-encoded urn', function () {
    Http::fake(['api.linkedin.com/rest/posts/*' => Http::response('', 204)]);

    linkedInProvider()->deletePost(linkedInIntegration(), 'urn:li:share:7001');

    Http::assertSent(fn ($request) => $request->method() === 'DELETE'
        && $request->url() === 'https://api.linkedin.com/rest/posts/'.rawurlencode('urn:li:share:7001')
        && $request->hasHeader('X-RestLi-Method', 'DELETE')
        && $request->hasHeader('LinkedIn-Version', '202611'));
});

it('treats a post that is already gone as deleted', function () {
    Http::fake(['api.linkedin.com/rest/posts/*' => Http::response(['message' => 'Not found'], 404)]);

    linkedInProvider()->deletePost(linkedInIntegration(), 'urn:li:share:7001');

    Http::assertSentCount(1);
});

it('still surfaces an expired sign-in on delete', function () {
    Http::fake(['api.linkedin.com/rest/posts/*' => Http::response([], 401)]);

    linkedInProvider()->deletePost(linkedInIntegration(), 'urn:li:share:7001');
})->throws(ProviderAuthException::class);

it('refuses a video whose size cannot be read instead of registering a zero-byte upload', function () {
    linkedInProvider()->uploadMedia(linkedInIntegration(), new MediaDto(path: '/nonexistent/clip.mp4', mimeType: 'video/mp4'));
})->throws(ProviderPermanentException::class);
