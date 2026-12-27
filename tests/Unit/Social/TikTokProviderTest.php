<?php

use App\Models\Integration;
use App\Social\Contracts\DeclaresAuthFields;
use App\Social\Contracts\ExclusiveAccount;
use App\Social\Contracts\ManualTokenAuth;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\SupportsRefresh;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Dto\PostResultDto;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderRateLimitException;
use App\Social\Exceptions\ProviderTransientException;
use App\Social\ProviderRegistry;
use App\Social\Providers\TikTokProvider;
use App\Support\SafeRemoteHost;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/*
 * TikTok adapter, Direct Post only (ADR 0005). OAuth against ONE
 * operator-registered app (config('services.tiktok')) with Login Kit and the
 * Content Posting API product; NOT ManualTokenAuth, NOT DeclaresAuthFields,
 * so the SPA goes straight to TikTok's authorize page. SupportsRefresh: the
 * access token lives hours and the refresh token rotates, so the app renews
 * the sign-in itself and the customer is not warned about its end
 * (GLOSSARY: «Срок входа»).
 */

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.tiktok.client_key' => 'tt-client-key',
        'services.tiktok.client_secret' => 'tt-client-secret',
        'services.tiktok.audited' => false,
    ]);
});

function tikTokProvider(): TikTokProvider
{
    $provider = app(ProviderRegistry::class)->get('tiktok');

    assert($provider instanceof TikTokProvider);

    return $provider;
}

// --- registry / contracts ------------------------------------------------

it('resolves tiktok from the registry as an oauth provider that refreshes itself', function () {
    $provider = tikTokProvider();

    expect($provider->identifier())->toBe('tiktok')
        ->and($provider->name())->toBe('TikTok')
        ->and($provider)->not->toBeInstanceOf(ManualTokenAuth::class)
        ->and($provider)->not->toBeInstanceOf(DeclaresAuthFields::class)
        ->and($provider)->toBeInstanceOf(SupportsRefresh::class)
        ->and($provider)->toBeInstanceOf(ReportsConfiguration::class)
        // The refresh token rotates and belongs to the account: a second
        // organization signing in would invalidate the first one's.
        ->and($provider)->toBeInstanceOf(ExclusiveAccount::class);
});

it('declares what a tiktok post can carry: one mp4 video, a caption, no threads', function () {
    $caps = tikTokProvider()->capabilities();

    expect($caps->maxCharacters)->toBe(2200)
        ->and($caps->maxImages)->toBe(0)
        ->and($caps->maxVideos)->toBe(1)
        ->and($caps->supportsThreads)->toBeFalse()
        ->and($caps->supportsScheduling)->toBeFalse()
        ->and($caps->maxThreadLength)->toBe(1)
        ->and($caps->supportedMarks)->toBe([])
        ->and($caps->allowsMixedMedia)->toBeFalse()
        ->and($caps->requiresMedia)->toBeTrue()
        ->and($caps->allowedMimeTypes)->toBe(['video/mp4'])
        ->and($caps->maxFileSizeBytes)->toBe(256_000_000);
});

it('reports itself unconfigured without a client key or secret', function (string $missing) {
    expect(tikTokProvider()->isConfigured())->toBeTrue();

    config(["services.tiktok.{$missing}" => null]);

    expect(tikTokProvider()->isConfigured())->toBeFalse();
})->with(['client_key', 'client_secret']);

// --- generateAuthUrl() -----------------------------------------------------

it('builds an authorize url with the client key, the state unmodified and only the two scopes it needs', function () {
    $url = tikTokProvider()->generateAuthUrl('opaque-state-value', 'https://app.test/integrations/callback');

    parse_str((string) parse_url($url->url, PHP_URL_QUERY), $query);

    expect($url->url)->toStartWith('https://www.tiktok.com/v2/auth/authorize/?')
        ->and($query['response_type'])->toBe('code')
        // TikTok's parameter is `client_key`, not `client_id`.
        ->and($query['client_key'])->toBe('tt-client-key')
        ->and($query)->not->toHaveKey('client_id')
        ->and($query['state'])->toBe('opaque-state-value')
        ->and($query['redirect_uri'])->toBe('https://app.test/integrations/callback')
        // comma-separated, and no user.info.profile: that scope would have to
        // be shown in the app-review demo for a field this channel never uses.
        ->and($query['scope'])->toBe('user.info.basic,video.publish')
        ->and($url->extra)->toBe([]);
});

// --- authenticate() --------------------------------------------------------

/**
 * @param  array<string, mixed>  $token
 * @param  array<string, mixed>  $user
 */
function fakeTikTokSignIn(array $token = [], array $user = []): void
{
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/' => Http::response(array_merge([
            'access_token' => 'act.fresh',
            'expires_in' => 7200,
            'refresh_token' => 'rft.fresh',
            'refresh_expires_in' => 15552000,
            'open_id' => 'open-id-1',
            'scope' => 'user.info.basic,video.publish',
            'token_type' => 'Bearer',
        ], $token)),
        'open.tiktokapis.com/v2/user/info/*' => Http::response([
            'data' => ['user' => array_merge([
                'open_id' => 'open-id-1',
                'display_name' => 'Maria Creator',
                'avatar_url' => 'https://p16.tiktokcdn.com/avatar.jpeg',
            ], $user)],
            'error' => ['code' => 'ok', 'message' => '', 'log_id' => 'log-1'],
        ]),
    ]);
}

it('exchanges the callback code and returns the creator as the channel', function () {
    fakeTikTokSignIn();

    $auth = tikTokProvider()->authenticate(['code' => 'the-code', 'state' => 'x'], 'https://app.test/integrations/callback');

    // open_id is this app's stable id for the creator: it is what makes a
    // reconnect of the SAME account renew the channel rather than add one.
    expect($auth->internalId)->toBe('open-id-1')
        ->and($auth->name)->toBe('Maria Creator')
        ->and($auth->picture)->toBe('https://p16.tiktokcdn.com/avatar.jpeg')
        ->and($auth->token)->toBe('act.fresh')
        ->and($auth->refreshToken)->toBe('rft.fresh')
        ->and($auth->expiresAt)->not->toBeNull()
        ->and((int) round(now()->diffInSeconds($auth->expiresAt, absolute: true)))->toBeBetween(7190, 7210);

    Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/oauth/token/'
        && $request->isForm()
        && $request['grant_type'] === 'authorization_code'
        && $request['code'] === 'the-code'
        && $request['client_key'] === 'tt-client-key'
        && $request['client_secret'] === 'tt-client-secret'
        && $request['redirect_uri'] === 'https://app.test/integrations/callback');

    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://open.tiktokapis.com/v2/user/info/')
        && $request->hasHeader('Authorization', 'Bearer act.fresh')
        && str_contains(urldecode($request->url()), 'fields=open_id,display_name,avatar_url'));
});

it('refuses a callback with no authorization code', function () {
    Http::fake();

    expect(fn () => tikTokProvider()->authenticate(['state' => 'x'], 'https://app.test/cb'))
        ->toThrow(ProviderAuthException::class);

    Http::assertNothingSent();
});

it('refuses a callback the customer cancelled on TikTok\'s consent screen', function () {
    Http::fake();

    expect(fn () => tikTokProvider()->authenticate(['error' => 'access_denied', 'error_description' => 'x', 'state' => 'x'], 'https://app.test/cb'))
        ->toThrow(ProviderAuthException::class);

    Http::assertNothingSent();
});

it('refuses a sign-in in which the customer took video.publish away, and says why', function () {
    // TikTok lets a customer untick individual scopes on the consent screen.
    // A channel that cannot publish would be created, shown as connected and
    // then fail every post, so it is refused here instead.
    fakeTikTokSignIn(['scope' => 'user.info.basic']);

    expect(fn () => tikTokProvider()->authenticate(['code' => 'c'], 'https://app.test/cb'))
        ->toThrow(ProviderAuthException::class, 'video.publish');
});

it('refuses a token response that names no creator', function () {
    fakeTikTokSignIn(['open_id' => '']);

    expect(fn () => tikTokProvider()->authenticate(['code' => 'c'], 'https://app.test/cb'))
        ->toThrow(ProviderAuthException::class);
});

it('reads a rejected code as an auth error even though TikTok answers it over a 200', function () {
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Authorization code is expired', 'log_id' => 'l'], 200),
    ]);

    expect(fn () => tikTokProvider()->authenticate(['code' => 'stale'], 'https://app.test/cb'))
        ->toThrow(ProviderAuthException::class);
});

it('falls back to a generic name when TikTok sends no display name', function () {
    fakeTikTokSignIn(user: ['display_name' => '']);

    expect(tikTokProvider()->authenticate(['code' => 'c'], 'https://app.test/cb')->name)->toBe('TikTok creator');
});

// --- refresh() -------------------------------------------------------------

/**
 * Not persisted and not factory-made: the provider only reads the tokens and
 * the creator off the row, and `Integration::factory()` builds an
 * Organization first, which needs a database these unit tests do not use.
 *
 * @param  array<string, mixed>  $overrides
 */
function tikTokIntegration(array $overrides = []): Integration
{
    return (new Integration)->forceFill(array_merge([
        'provider_identifier' => 'tiktok',
        'token' => 'act.old',
        'refresh_token' => 'rft.old',
        'internal_id' => 'open-id-1',
        'name' => 'Maria Creator',
        'settings' => [],
    ], $overrides));
}

it('refreshes with the stored refresh token and hands back the rotated pair', function () {
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/' => Http::response([
            'access_token' => 'act.new',
            'expires_in' => 7200,
            'refresh_token' => 'rft.new',
            'refresh_expires_in' => 15552000,
            'open_id' => 'open-id-1',
            'scope' => 'user.info.basic,video.publish',
            'token_type' => 'Bearer',
        ]),
    ]);

    $auth = tikTokProvider()->refresh(tikTokIntegration());

    // The refresh token ROTATES: the one sent is dead the moment this
    // succeeds, so the new one must come back for the service to persist.
    // Dropping it would strand the channel at the next refresh.
    expect($auth->token)->toBe('act.new')
        ->and($auth->refreshToken)->toBe('rft.new')
        ->and($auth->internalId)->toBe('open-id-1')
        ->and($auth->name)->toBe('Maria Creator')
        ->and($auth->expiresAt)->not->toBeNull()
        ->and((int) round(now()->diffInSeconds($auth->expiresAt, absolute: true)))->toBeBetween(7190, 7210);

    Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/oauth/token/'
        && $request->isForm()
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'rft.old'
        && $request['client_key'] === 'tt-client-key'
        && $request['client_secret'] === 'tt-client-secret');
});

it('reads a dead refresh token as a reconnect problem, whatever status TikTok answers it with', function (int $status) {
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Refresh token is invalid or expired', 'log_id' => 'l'], $status),
    ]);

    expect(fn () => tikTokProvider()->refresh(tikTokIntegration()))->toThrow(ProviderAuthException::class);
})->with([400, 200]);

it('does not call TikTok at all when the channel has no refresh token', function () {
    Http::fake();

    expect(fn () => tikTokProvider()->refresh(tikTokIntegration(['refresh_token' => null])))
        ->toThrow(ProviderAuthException::class);

    Http::assertNothingSent();
});

it('leaves the channel alone on an outage: a transient error is not evidence the credential is bad', function () {
    Http::fake(['open.tiktokapis.com/v2/oauth/token/' => Http::response([], 503)]);

    expect(fn () => tikTokProvider()->refresh(tikTokIntegration()))->toThrow(ProviderTransientException::class);
});

it('keeps the stored refresh token when TikTok, against its docs, sends no new one', function () {
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/' => Http::response([
            'access_token' => 'act.new',
            'expires_in' => 7200,
            'open_id' => 'open-id-1',
            'scope' => 'user.info.basic,video.publish',
        ]),
    ]);

    // null, not '': TokenRefreshService keeps the old one on null.
    expect(tikTokProvider()->refresh(tikTokIntegration())->refreshToken)->toBeNull();
});

// --- post() ----------------------------------------------------------------

const TIKTOK_UPLOAD_URL = 'https://upload.tiktokapis.com/video/?upload_id=u1&upload_token=t1';

/**
 * Remembers the video files a test wrote so afterEach() can delete them.
 *
 * @return list<string> every file remembered so far; they are forgotten when $flush is true
 */
function tikTokTempFiles(?string $add = null, bool $flush = false): array
{
    static $files = [];

    if ($add !== null) {
        $files[] = $add;
    }

    $all = $files;

    if ($flush) {
        $files = [];
    }

    return $all;
}

/** A video file on disk: the provider streams it, so it must really exist. */
function tikTokVideo(int $bytes = 30): MediaDto
{
    $path = (string) tempnam(sys_get_temp_dir(), 'tt-video-');
    file_put_contents($path, substr(str_repeat('0123456789', (int) ceil($bytes / 10)), 0, $bytes));
    tikTokTempFiles($path);

    return new MediaDto(path: $path, mimeType: 'video/mp4', sizeBytes: $bytes, originalFilename: 'clip.mp4');
}

/**
 * What the editor sends, once validated: every control is explicit, none has
 * a default (TikTok's guidelines forbid a pre-selected privacy level and
 * pre-ticked interactions), and consent is a real tick.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tikTokSettings(array $overrides = []): array
{
    return array_merge([
        'privacy_level' => 'SELF_ONLY',
        'allow_comment' => false,
        'allow_duet' => false,
        'allow_stitch' => false,
        'commercial_disclosure' => false,
        'brand_organic' => false,
        'brand_content' => false,
        'consent' => true,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $settings
 * @return array<int, PostPayloadDto>
 */
function tikTokChain(?MediaDto $video = null, array $settings = [], string $caption = 'Hello TikTok #first'): array
{
    return [new PostPayloadDto(content: $caption, media: [$video ?? tikTokVideo()], settings: tikTokSettings($settings))];
}

/**
 * The happy-path network: creator info, init, the upload, and a status that
 * reads PUBLISH_COMPLETE. Individual tests replace the piece they care about.
 *
 * @param  array<string, mixed>  $overrides  url-pattern => response
 */
function fakeTikTokPublish(array $overrides = []): void
{
    SafeRemoteHost::fake(['upload.tiktokapis.com' => ['198.51.100.40']]);

    Http::fake(array_merge([
        'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response([
            'data' => [
                'creator_username' => 'maria',
                'creator_nickname' => 'Maria Creator',
                'privacy_level_options' => ['SELF_ONLY', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR'],
                'comment_disabled' => false,
                'duet_disabled' => false,
                'stitch_disabled' => false,
                'max_video_post_duration_sec' => 600,
            ],
            'error' => ['code' => 'ok', 'message' => '', 'log_id' => 'l'],
        ]),
        'open.tiktokapis.com/v2/post/publish/video/init/' => Http::response([
            'data' => ['publish_id' => 'v_pub_file~v2.1', 'upload_url' => TIKTOK_UPLOAD_URL],
            'error' => ['code' => 'ok', 'message' => '', 'log_id' => 'l'],
        ]),
        'upload.tiktokapis.com/*' => Http::response('', 201),
        'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response([
            'data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => []],
            'error' => ['code' => 'ok', 'message' => '', 'log_id' => 'l'],
        ]),
    ], $overrides));
}

beforeEach(function () {
    config([
        'services.tiktok.chunk_size_bytes' => 10_000_000,
        'services.tiktok.status_poll_max_attempts' => 3,
        'services.tiktok.status_poll_delay_seconds' => 0,
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();

    foreach (tikTokTempFiles(flush: true) as $path) {
        @unlink($path);
    }

    SafeRemoteHost::stopFaking();
});

it('publishes one video: checks the creator, starts the upload, sends the file and reads the status', function () {
    fakeTikTokPublish();

    $results = tikTokProvider()->post(tikTokIntegration(), tikTokChain(tikTokVideo(30)));

    // The release id is TikTok's publish_id. TikTok gives no link to a post
    // at this point, and "no link" is a normal answer (GLOSSARY: «Ссылка на пост»).
    expect($results)->toEqual([new PostResultDto(releaseId: 'v_pub_file~v2.1', releaseUrl: null)]);

    Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/post/publish/video/init/'
        && $request->hasHeader('Authorization', 'Bearer act.old')
        && $request['post_info'] === [
            'privacy_level' => 'SELF_ONLY',
            'title' => 'Hello TikTok #first',
            // allow_* is the customer's opt-IN; TikTok's flags are opt-OUT.
            'disable_comment' => true,
            'disable_duet' => true,
            'disable_stitch' => true,
            'brand_content_toggle' => false,
            'brand_organic_toggle' => false,
        ]
        && $request['source_info'] === ['source' => 'FILE_UPLOAD', 'video_size' => 30, 'chunk_size' => 30, 'total_chunk_count' => 1]);

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && $request->url() === TIKTOK_UPLOAD_URL
        && $request->header('Content-Range') === ['bytes 0-29/30']
        && $request->header('Content-Type') === ['video/mp4']
        // The upload url carries its own credentials; the access token must
        // not follow the file to a host TikTok's response named.
        && ! $request->hasHeader('Authorization')
        && strlen($request->body()) === 30);

    Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/post/publish/status/fetch/'
        && $request['publish_id'] === 'v_pub_file~v2.1');
});

it('maps every opt-in control and the commercial disclosure onto TikTok\'s own flags', function () {
    // Audited, because any privacy level but "only me" is refused before then.
    config(['services.tiktok.audited' => true]);
    fakeTikTokPublish();

    tikTokProvider()->post(tikTokIntegration(), tikTokChain(settings: [
        'privacy_level' => 'MUTUAL_FOLLOW_FRIENDS',
        'allow_comment' => true,
        'allow_duet' => true,
        'allow_stitch' => false,
        'commercial_disclosure' => true,
        'brand_organic' => true,
        'brand_content' => true,
    ]));

    Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/post/publish/video/init/'
        && $request['post_info']['privacy_level'] === 'MUTUAL_FOLLOW_FRIENDS'
        && $request['post_info']['disable_comment'] === false
        && $request['post_info']['disable_duet'] === false
        && $request['post_info']['disable_stitch'] === true
        && $request['post_info']['brand_organic_toggle'] === true
        && $request['post_info']['brand_content_toggle'] === true);
});

it('sends no commercial flag when the disclosure is off, whatever the two boxes behind it say', function () {
    fakeTikTokPublish();

    // The boxes live behind the disclosure toggle; a stale tick left in them
    // after the customer switched it off must not label the post.
    tikTokProvider()->post(tikTokIntegration(), tikTokChain(settings: [
        'commercial_disclosure' => false,
        'brand_organic' => true,
        'brand_content' => true,
    ]));

    Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/post/publish/video/init/'
        && $request['post_info']['brand_organic_toggle'] === false
        && $request['post_info']['brand_content_toggle'] === false);
});

it('sends a longer file in order, in chunks, the last one taking the remainder', function () {
    config(['services.tiktok.chunk_size_bytes' => 10]);
    fakeTikTokPublish();

    tikTokProvider()->post(tikTokIntegration(), tikTokChain(tikTokVideo(25)));

    Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/post/publish/video/init/'
        && $request['source_info'] === ['source' => 'FILE_UPLOAD', 'video_size' => 25, 'chunk_size' => 10, 'total_chunk_count' => 2]);

    $uploads = collect(Http::recorded())
        ->filter(fn (array $pair) => $pair[0]->method() === 'PUT')
        ->map(fn (array $pair) => [$pair[0]->header('Content-Range')[0], strlen($pair[0]->body())])
        ->values()
        ->all();

    // 25 bytes in chunks of 10 is two chunks, not three: a trailing 5 bytes
    // would be under TikTok's minimum chunk size, so it joins the last one.
    expect($uploads)->toBe([['bytes 0-9/25', 10], ['bytes 10-24/25', 15]]);
});

it('keeps polling while TikTok is still working and stops at the first verdict', function () {
    fakeTikTokPublish([
        'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::sequence()
            ->push(['data' => ['status' => 'PROCESSING_UPLOAD'], 'error' => ['code' => 'ok']])
            ->push(['data' => ['status' => 'PUBLISH_COMPLETE'], 'error' => ['code' => 'ok']])
            ->push(['data' => ['status' => 'FAILED', 'fail_reason' => 'internal'], 'error' => ['code' => 'ok']]),
    ]);

    $results = tikTokProvider()->post(tikTokIntegration(), tikTokChain());

    expect($results)->toHaveCount(1);
    expect(collect(Http::recorded())->filter(fn (array $p) => str_ends_with($p[0]->url(), '/status/fetch/'))->count())->toBe(2);
});

it('counts a video TikTok has accepted but is still processing as released, and never starts a second upload', function () {
    // ADR 0005: the worker's 90 s cannot wait out TikTok's processing, and a
    // retry would init again and publish the video twice — the one failure
    // this product must not have. So "still processing" ends the call as a
    // success, with no link, and TikTok finishes on its own.
    fakeTikTokPublish([
        'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'PROCESSING_UPLOAD'], 'error' => ['code' => 'ok']]),
    ]);

    $results = tikTokProvider()->post(tikTokIntegration(), tikTokChain());

    expect($results)->toEqual([new PostResultDto(releaseId: 'v_pub_file~v2.1', releaseUrl: null)]);

    $recorded = collect(Http::recorded())->map(fn (array $p) => $p[0]->url());
    expect($recorded->filter(fn (string $u) => str_ends_with($u, '/video/init/'))->count())->toBe(1)
        ->and($recorded->filter(fn (string $u) => str_ends_with($u, '/status/fetch/'))->count())->toBe(3);
});

it('still counts the post as released when every status check fails after the file went up', function (int $status) {
    // The file is already with TikTok. A status endpoint that is down, or
    // rejects the token, says nothing about whether the post will appear, and
    // failing the post here would send it back through the pipeline to be
    // started — and published — a second time.
    fakeTikTokPublish([
        'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['error' => ['code' => 'internal_error']], $status),
    ]);

    expect(tikTokProvider()->post(tikTokIntegration(), tikTokChain()))
        ->toEqual([new PostResultDto(releaseId: 'v_pub_file~v2.1', releaseUrl: null)]);
})->with([500, 429, 401]);

it('fails the post, by what TikTok says went wrong, when the status is FAILED', function (string $reason, string $class) {
    fakeTikTokPublish([
        'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'FAILED', 'fail_reason' => $reason], 'error' => ['code' => 'ok']]),
    ]);

    $thrown = null;

    try {
        tikTokProvider()->post(tikTokIntegration(), tikTokChain());
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf($class)
        ->and($thrown->getMessage())->toContain($reason);
})->with([
    'duration' => ['duration_check_failed', ProviderPermanentException::class],
    'format' => ['file_format_check_failed', ProviderPermanentException::class],
    'frame rate' => ['frame_rate_check_failed', ProviderPermanentException::class],
    'spam risk' => ['spam_risk', ProviderPermanentException::class],
    'risky caption' => ['spam_risk_text', ProviderPermanentException::class],
    'too many posts' => ['spam_risk_too_many_posts', ProviderPermanentException::class],
    'banned' => ['spam_risk_user_banned_from_posting', ProviderPermanentException::class],
    'cancelled' => ['publish_cancelled', ProviderPermanentException::class],
    'access removed' => ['auth_removed', ProviderAuthException::class],
    // TikTok failed on its side and nothing was published, so a retry is safe.
    'tiktok internal' => ['internal', ProviderTransientException::class],
    'a reason this code has never heard of' => ['something_new', ProviderPermanentException::class],
]);

// --- post(): refused before any request -----------------------------------

it('refuses a chain that is not exactly one root segment, before any request', function (string $why, Closure $chain) {
    fakeTikTokPublish();

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), $chain()))->toThrow(ProviderPermanentException::class);

    Http::assertNothingSent();
})->with([
    'a thread' => ['two segments', fn () => [...tikTokChain(), ...tikTokChain()]],
    'a resumed thread' => ['reply anchor', fn () => [(tikTokChain()[0])->withReplyToReleaseId('earlier-post')]],
    'no segment at all' => ['empty', fn () => []],
]);

it('refuses anything but exactly one mp4 video, before any request', function (string $why, Closure $media) {
    fakeTikTokPublish();
    $chain = [new PostPayloadDto(content: 'caption', media: $media(), settings: tikTokSettings())];

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), $chain))->toThrow(ProviderPermanentException::class);

    Http::assertNothingSent();
})->with([
    'a text-only post' => ['no media', fn () => []],
    'two videos' => ['two', fn () => [tikTokVideo(), tikTokVideo()]],
    'an image' => ['jpeg', fn () => [new MediaDto(path: '/tmp/x.jpg', mimeType: 'image/jpeg', sizeBytes: 10)]],
    'a webm video' => ['webm', fn () => [new MediaDto(path: '/tmp/x.webm', mimeType: 'video/webm', sizeBytes: 10)]],
    'an empty file' => ['zero bytes', fn () => [new MediaDto(path: '/tmp/x.mp4', mimeType: 'video/mp4', sizeBytes: 0)]],
]);

it('counts the caption the way TikTok does, in UTF-16 units, and refuses an over-long one before any request', function () {
    fakeTikTokPublish();

    // 1101 emoji is 1101 characters to the editor (under its 2200 limit) but
    // 2202 UTF-16 units to TikTok, which would refuse the init.
    $tooLong = str_repeat('😀', 1101);
    expect(mb_strlen($tooLong))->toBeLessThan(2200);

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain(caption: $tooLong)))
        ->toThrow(ProviderPermanentException::class, '2200');

    Http::assertNothingSent();
});

it('accepts a caption of exactly 2200 UTF-16 units', function () {
    fakeTikTokPublish();

    expect(tikTokProvider()->post(tikTokIntegration(), tikTokChain(caption: str_repeat('😀', 1100))))->toHaveCount(1);
});

it('refuses a post the customer never gave the controls for, with nothing defaulted, before any request', function (string $why, array $settings) {
    fakeTikTokPublish();
    $chain = [new PostPayloadDto(content: 'caption', media: [tikTokVideo()], settings: $settings)];

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), $chain))->toThrow(ProviderPermanentException::class);

    Http::assertNothingSent();
})->with([
    'no privacy level' => ['privacy', array_diff_key(tikTokSettings(), ['privacy_level' => 1])],
    'an empty privacy level' => ['empty privacy', tikTokSettings(['privacy_level' => ''])],
    'no consent' => ['consent missing', array_diff_key(tikTokSettings(), ['consent' => 1])],
    'consent not ticked' => ['consent false', tikTokSettings(['consent' => false])],
    'no settings at all' => ['nothing', []],
]);

it('refuses anything but a private post until TikTok has audited the app, before any request', function () {
    config(['services.tiktok.audited' => false]);
    fakeTikTokPublish();

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain(settings: ['privacy_level' => 'MUTUAL_FOLLOW_FRIENDS'])))
        ->toThrow(ProviderPermanentException::class, 'private');

    Http::assertNothingSent();
});

// --- post(): the creator is asked again, right before the post ------------

it('refuses a privacy level the creator no longer offers, and starts no upload', function () {
    config(['services.tiktok.audited' => true]);
    fakeTikTokPublish();

    // The customer picked this days ago, while the account was public; the
    // account is private now. Posting it anyway is the "settings the user
    // did not pick" TikTok's guidelines warn about, and silently swapping in
    // another level would be worse.
    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain(settings: ['privacy_level' => 'PUBLIC_TO_EVERYONE'])))
        ->toThrow(ProviderPermanentException::class, 'PUBLIC_TO_EVERYONE');

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/video/init/'));
});

it('reads a refusal to even look the creator up as a refusal, over a 200', function () {
    fakeTikTokPublish([
        'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => [], 'error' => ['code' => 'reached_active_user_cap', 'message' => 'cap']], 200),
    ]);

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain()))->toThrow(ProviderPermanentException::class);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/video/init/'));
});

it('may be retried when the creator lookup fails: nothing has been started yet', function () {
    fakeTikTokPublish([
        'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['error' => ['code' => 'internal_error']], 503),
    ]);

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain()))->toThrow(ProviderTransientException::class);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/video/init/'));
});

// --- post(): after the init, nothing is retried ---------------------------

/**
 * How many times TikTok's init was ATTEMPTED. Http::recorded() cannot say:
 * a request that ended in a dropped connection has no response and is not
 * recorded, which is exactly the case that matters here.
 */
function tikTokInitAttempts(bool $count = false, bool $reset = false): int
{
    static $attempts = 0;

    if ($reset) {
        $attempts = 0;
    }

    if ($count) {
        $attempts++;
    }

    return $attempts;
}

it('never lets a failed init be retried: TikTok may have accepted it', function (string $why, Closure $fake) {
    tikTokInitAttempts(reset: true);
    fakeTikTokPublish(['open.tiktokapis.com/v2/post/publish/video/init/' => function () use ($fake) {
        tikTokInitAttempts(count: true);

        return $fake();
    }]);

    // A retry would send a second init, and if the first reached TikTok
    // before its answer was lost, the video is published twice. TikTok has
    // no idempotency key to make that safe, so the post fails for a person
    // to check on TikTok instead.
    $thrown = null;

    try {
        tikTokProvider()->post(tikTokIntegration(), tikTokChain());
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ProviderPermanentException::class)
        ->and($thrown->getMessage())->toContain('TikTok')
        ->and(tikTokInitAttempts())->toBe(1);

    Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'https://upload.tiktokapis.com'));
})->with([
    'a 500' => ['server error', fn () => Http::response(['error' => ['code' => 'internal_error']], 500)],
    'a 503' => ['unavailable', fn () => Http::response([], 503)],
    'a dropped connection' => ['timeout', fn () => throw new ConnectionException('timed out')],
]);

it('still lets a definite refusal of the init through as what it is', function (int $status, string $code, string $class) {
    // A 429 or a bad token means TikTok did NOT start anything, so these are
    // safe to retry or to send to a reconnect.
    fakeTikTokPublish(['open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['error' => ['code' => $code]], $status)]);

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain()))->toThrow($class);
})->with([
    'rate limited' => [429, 'rate_limit_exceeded', ProviderRateLimitException::class],
    'bad token' => [401, 'access_token_invalid', ProviderAuthException::class],
]);

it('refuses an init answer that carries no publish id or upload url, and sends no file', function (array $data) {
    fakeTikTokPublish(['open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['data' => $data, 'error' => ['code' => 'ok']])]);

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain()))->toThrow(ProviderPermanentException::class);

    Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
})->with([
    'no publish id' => [['upload_url' => TIKTOK_UPLOAD_URL]],
    'no upload url' => [['publish_id' => 'v_pub_file~v2.1']],
    'nothing' => [[]],
]);

it('never lets a failed upload be retried, and asks nothing further of TikTok', function (string $why, Closure $fake) {
    fakeTikTokPublish(['upload.tiktokapis.com/*' => $fake]);

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain()))->toThrow(ProviderPermanentException::class);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/status/fetch/'));
    expect(collect(Http::recorded())->filter(fn (array $p) => str_ends_with($p[0]->url(), '/video/init/'))->count())->toBe(1);
})->with([
    'a 500' => ['server error', fn () => Http::response('', 500)],
    'a 416' => ['range mismatch', fn () => Http::response('', 416)],
    'a dropped connection' => ['timeout', fn () => throw new ConnectionException('timed out')],
]);

it('refuses an upload url that is not a safe https host, and sends no file', function (string $url, array $dns) {
    SafeRemoteHost::fake($dns);
    fakeTikTokPublish(['open.tiktokapis.com/v2/post/publish/video/init/' => Http::response([
        'data' => ['publish_id' => 'v_pub_file~v2.1', 'upload_url' => $url],
        'error' => ['code' => 'ok'],
    ])]);
    // fakeTikTokPublish() installs its own DNS fake; the case's wins.
    SafeRemoteHost::fake($dns);

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain()))->toThrow(ProviderPermanentException::class);

    Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
})->with([
    'plain http' => ['http://upload.tiktokapis.com/video/?x=1', ['upload.tiktokapis.com' => ['198.51.100.40']]],
    'a private address' => ['https://upload.tiktokapis.com/video/?x=1', ['upload.tiktokapis.com' => ['10.0.0.5']]],
    'the metadata address' => ['https://upload.tiktokapis.com/video/?x=1', ['upload.tiktokapis.com' => ['169.254.169.254']]],
]);

it('takes the size from the file when the media row does not know it', function () {
    fakeTikTokPublish();
    $video = tikTokVideo(30);
    $video = new MediaDto(path: $video->path, mimeType: 'video/mp4', sizeBytes: null);

    expect(tikTokProvider()->post(tikTokIntegration(), tikTokChain($video)))->toHaveCount(1);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/video/init/') && $request['source_info']['video_size'] === 30);
});

// --- post(): the rules between two controls --------------------------------

it('refuses a disclosure that names neither "your brand" nor "branded content", before any request', function () {
    config(['services.tiktok.audited' => true]);
    fakeTikTokPublish();

    // TikTok's guidelines disable the publish button in this state ("You need
    // to indicate if your content promotes yourself, a third party, or both").
    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain(settings: [
        'privacy_level' => 'MUTUAL_FOLLOW_FRIENDS',
        'commercial_disclosure' => true,
        'brand_organic' => false,
        'brand_content' => false,
    ])))->toThrow(ProviderPermanentException::class, 'disclosure');

    Http::assertNothingSent();
});

it('refuses branded content that is private, before any request', function () {
    config(['services.tiktok.audited' => true]);
    fakeTikTokPublish();

    // "Branded content visibility cannot be set to private." A paid
    // partnership has to be seen by the partner's audience.
    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain(settings: [
        'privacy_level' => 'SELF_ONLY',
        'commercial_disclosure' => true,
        'brand_content' => true,
    ])))->toThrow(ProviderPermanentException::class, 'private');

    Http::assertNothingSent();
});

it('lets "your brand" alone be private: only paid partnerships are barred from it', function () {
    fakeTikTokPublish();

    expect(tikTokProvider()->post(tikTokIntegration(), tikTokChain(settings: [
        'privacy_level' => 'SELF_ONLY',
        'commercial_disclosure' => true,
        'brand_organic' => true,
    ])))->toHaveCount(1);
});

// --- post(): a switch means the same thing to validation and to the post ---

it('reads a switch the way validation does, so a client that sends 1, "1" or "on" is not silently turned off', function () {
    // Laravel's `boolean` and `accepted` rules pass these, so a post carrying
    // them is VALID. Reading them as "off" at publish time would drop the
    // commercial-content label from a post the customer disclosed, which is
    // the one direction TikTok's rules punish.
    config(['services.tiktok.audited' => true]);
    fakeTikTokPublish();

    tikTokProvider()->post(tikTokIntegration(), tikTokChain(settings: [
        'privacy_level' => 'MUTUAL_FOLLOW_FRIENDS',
        'consent' => 1,
        'allow_comment' => '1',
        'allow_duet' => '0',
        'allow_stitch' => 'off',
        'commercial_disclosure' => 'on',
        'brand_organic' => 1,
        'brand_content' => '0',
    ]));

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/video/init/')
        && $request['post_info']['disable_comment'] === false
        && $request['post_info']['disable_duet'] === true
        && $request['post_info']['disable_stitch'] === true
        && $request['post_info']['brand_organic_toggle'] === true
        && $request['post_info']['brand_content_toggle'] === false);
});

// --- post(): the wait for TikTok is bounded by the time the job has left ---

it('stops waiting for TikTok once the publish job has used up its time, after one look at the status', function () {
    // The publish job is killed at 90 s, and a killed job is run again — which
    // would start a second upload of a video TikTok already has. So the wait
    // is bounded by what the upload left of the job's time, not just by a
    // count of attempts. One look is always taken: it costs one request and
    // is the only chance to see a FAILED.
    config(['services.tiktok.publish_budget_seconds' => 30, 'services.tiktok.status_poll_max_attempts' => 5]);
    $start = CarbonImmutable::now();
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    fakeTikTokPublish([
        // The upload "takes" 100 seconds of the job's time.
        'upload.tiktokapis.com/*' => function () use ($start) {
            Carbon::setTestNow($start->addSeconds(100));
            CarbonImmutable::setTestNow($start->addSeconds(100));

            return Http::response('', 201);
        },
        'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'PROCESSING_UPLOAD'], 'error' => ['code' => 'ok']]),
    ]);

    expect(tikTokProvider()->post(tikTokIntegration(), tikTokChain()))
        ->toEqual([new PostResultDto(releaseId: 'v_pub_file~v2.1', releaseUrl: null)]);

    expect(collect(Http::recorded())->filter(fn (array $p) => str_ends_with($p[0]->url(), '/status/fetch/'))->count())->toBe(1);
});

it('still sees a FAILED on that one look when the budget is already spent', function () {
    config(['services.tiktok.publish_budget_seconds' => 30]);
    $start = CarbonImmutable::now();
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    fakeTikTokPublish([
        'upload.tiktokapis.com/*' => function () use ($start) {
            Carbon::setTestNow($start->addSeconds(100));
            CarbonImmutable::setTestNow($start->addSeconds(100));

            return Http::response('', 201);
        },
        'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'FAILED', 'fail_reason' => 'spam_risk'], 'error' => ['code' => 'ok']]),
    ]);

    expect(fn () => tikTokProvider()->post(tikTokIntegration(), tikTokChain()))->toThrow(ProviderPermanentException::class, 'spam_risk');
});
