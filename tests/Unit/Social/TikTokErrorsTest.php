<?php

use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderRateLimitException;
use App\Social\Exceptions\ProviderTransientException;
use App\Social\Providers\TikTokErrors;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/*
 * How TikTok's HTTP failures map onto the shared exception taxonomy.
 *
 * TikTok does not fail over HTTP status alone, and that is why failed() is
 * not "not 2xx": the posting endpoints nest their verdict in
 * `error.code` ("ok" on success) and several of them answer a refusal with
 * a 200 (creator info: `reached_active_user_cap`), while the OAuth token
 * endpoint puts a flat `error` string in its body — its own documentation
 * shows an error body under "successful response".
 */

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function tikTokResponse(int $status, array $body = [], array $headers = []): Response
{
    return new Response(Http::response($body, $status, $headers)->wait());
}

/**
 * @return array<string, mixed>
 */
function tikTokError(string $code, string $message = ''): array
{
    return ['data' => [], 'error' => ['code' => $code, 'message' => $message, 'log_id' => 'log-1']];
}

it('treats a non-2xx as failed', function (int $status) {
    expect((new TikTokErrors)->failed(tikTokResponse($status)))->toBeTrue();
})->with([400, 401, 403, 429, 500, 503]);

it('treats a 2xx with the ok code, or with no error at all, as fine', function () {
    $adapter = new TikTokErrors;

    expect($adapter->failed(tikTokResponse(200, tikTokError('ok'))))->toBeFalse();
    expect($adapter->failed(tikTokResponse(200, ['data' => ['publish_id' => 'v1']])))->toBeFalse();
    expect($adapter->failed(tikTokResponse(201)))->toBeFalse();
    expect($adapter->failed(tikTokResponse(206)))->toBeFalse();
});

it('treats a 200 that carries a refusal code as failed', function () {
    expect((new TikTokErrors)->failed(tikTokResponse(200, tikTokError('reached_active_user_cap'))))->toBeTrue();
});

it('treats a 200 that carries a flat OAuth error string as failed', function () {
    $body = ['error' => 'invalid_grant', 'error_description' => 'Refresh token is invalid', 'log_id' => 'log-1'];

    expect((new TikTokErrors)->failed(tikTokResponse(200, $body)))->toBeTrue();
});

it('maps a content call by TikTok code, not by HTTP status alone', function (int $status, string $code, string $class) {
    $error = (new TikTokErrors)->errorFor(tikTokResponse($status, tikTokError($code, 'details')), 'starting the upload', false);

    expect($error)->toBeInstanceOf($class);
})->with([
    'expired token' => [401, 'access_token_invalid', ProviderAuthException::class],
    'scope not granted' => [401, 'scope_not_authorized', ProviderAuthException::class],
    'scope missing for a field' => [400, 'scope_permission_missed', ProviderAuthException::class],
    'rate limited' => [429, 'rate_limit_exceeded', ProviderRateLimitException::class],
    'server error' => [500, 'internal_error', ProviderTransientException::class],
    'bad parameter' => [400, 'invalid_param', ProviderPermanentException::class],
    'bad file' => [400, 'invalid_file_upload', ProviderPermanentException::class],
    // A 403 is NOT "reconnect" on this API: every one of these is a verdict
    // on the post or on the app, and reconnecting the channel fixes none.
    'privacy option no longer offered' => [403, 'privacy_level_option_mismatch', ProviderPermanentException::class],
    'app active-creator cap' => [403, 'reached_active_user_cap', ProviderPermanentException::class],
    'too many posts today' => [403, 'spam_risk_too_many_posts', ProviderPermanentException::class],
    'creator banned from posting' => [403, 'spam_risk_user_banned_from_posting', ProviderPermanentException::class],
    'media url not verified' => [403, 'url_ownership_unverified', ProviderPermanentException::class],
    'app not audited' => [403, 'unaudited_client_can_only_post_to_private_accounts', ProviderPermanentException::class],
    // creator info answers its refusals over a 200.
    'refusal over a 200' => [200, 'reached_active_user_cap', ProviderPermanentException::class],
]);

it('waits a minute on a rate limit when TikTok names no wait, and obeys Retry-After when it does', function () {
    $adapter = new TikTokErrors;

    $default = $adapter->errorFor(tikTokResponse(429, tikTokError('rate_limit_exceeded')), 'starting the upload', false);
    $named = $adapter->errorFor(tikTokResponse(429, tikTokError('rate_limit_exceeded'), ['Retry-After' => '12']), 'starting the upload', false);

    assert($default instanceof ProviderRateLimitException && $named instanceof ProviderRateLimitException);
    // TikTok's limits are "one-minute sliding window"; the docs give no
    // reset header, so a shorter guess would only burn the next attempt.
    expect($default->retryAfterSeconds)->toBe(60)
        ->and($named->retryAfterSeconds)->toBe(12);
});

it('carries TikTok\'s own code and message on a permanent content error', function () {
    $error = (new TikTokErrors)->errorFor(
        tikTokResponse(400, tikTokError('invalid_param', 'The title is too long')),
        'starting the upload',
        false,
    );

    expect($error->getMessage())->toBe('TikTok API error while starting the upload (invalid_param): The title is too long');
});

it('says only the code when TikTok sends no message', function () {
    $error = (new TikTokErrors)->errorFor(tikTokResponse(400, tikTokError('invalid_param')), 'starting the upload', false);

    expect($error->getMessage())->toBe('TikTok API error while starting the upload (invalid_param).');
});

it('says only the status when the body names no code', function () {
    $error = (new TikTokErrors)->errorFor(tikTokResponse(400), 'starting the upload', false);

    expect($error->getMessage())->toBe('TikTok API error while starting the upload (400).');
});

it('explains an unaudited app in words the customer can act on', function () {
    $error = (new TikTokErrors)->errorFor(
        tikTokResponse(403, tikTokError('unaudited_client_can_only_post_to_private_accounts', 'raw')),
        'starting the upload',
        false,
    );

    expect($error->getMessage())->toContain('private');
});

it('reads a rejected OAuth call as the credential being bad, even when it arrives over a 200', function (int $status, string $code) {
    $body = ['error' => $code, 'error_description' => 'The refresh token is invalid', 'log_id' => 'log-1'];

    $error = (new TikTokErrors)->errorFor(tikTokResponse($status, $body), 'refreshing the access token', true);

    expect($error)->toBeInstanceOf(ProviderAuthException::class)
        ->and($error->getMessage())->toBe('TikTok rejected the request while refreshing the access token.');
})->with([
    'invalid grant' => [400, 'invalid_grant'],
    'invalid grant over a 200' => [200, 'invalid_grant'],
    'invalid client' => [401, 'invalid_client'],
    'access denied' => [400, 'access_denied'],
]);

it('still reads throttling and outages on an OAuth call as retryable', function () {
    $adapter = new TikTokErrors;

    expect($adapter->errorFor(tikTokResponse(429), 'refreshing the access token', true))->toBeInstanceOf(ProviderRateLimitException::class);
    expect($adapter->errorFor(tikTokResponse(503), 'refreshing the access token', true))->toBeInstanceOf(ProviderTransientException::class);
    expect($adapter->errorFor(tikTokResponse(200, ['error' => 'server_error']), 'refreshing the access token', true))->toBeInstanceOf(ProviderTransientException::class);
    expect($adapter->errorFor(tikTokResponse(200, ['error' => 'temporarily_unavailable']), 'refreshing the access token', true))->toBeInstanceOf(ProviderTransientException::class);
});

it('never puts the OAuth error description, which can echo a credential, in the message', function () {
    $body = ['error' => 'invalid_grant', 'error_description' => 'refresh_token=SECRET-VALUE is invalid'];

    $error = (new TikTokErrors)->errorFor(tikTokResponse(400, $body), 'refreshing the access token', true);

    expect($error->getMessage())->not->toContain('SECRET-VALUE');
});
