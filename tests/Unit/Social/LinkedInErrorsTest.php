<?php

use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderRateLimitException;
use App\Social\Exceptions\ProviderTransientException;
use App\Social\Providers\LinkedInErrors;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/*
 * How LinkedIn's HTTP failures map onto the shared exception taxonomy.
 * LinkedIn answers a failure with a JSON body carrying a human-readable
 * `message` (e.g. a field-length or a little-text-format complaint); on a
 * content call that message is the only clue the operator gets as to WHY
 * a post was refused, so a permanent error carries it.
 */

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function linkedInResponse(int $status, array $body = [], array $headers = []): Response
{
    return new Response(Http::response($body, $status, $headers)->wait());
}

it('treats any non-2xx as failed and any 2xx as fine', function () {
    $adapter = new LinkedInErrors;

    expect($adapter->failed(linkedInResponse(200)))->toBeFalse();
    expect($adapter->failed(linkedInResponse(201)))->toBeFalse();
    expect($adapter->failed(linkedInResponse(204)))->toBeFalse();
    expect($adapter->failed(linkedInResponse(400)))->toBeTrue();
    expect($adapter->failed(linkedInResponse(500)))->toBeTrue();
});

it('maps a content call by HTTP status', function (int $status, string $class) {
    $error = (new LinkedInErrors)->errorFor(linkedInResponse($status), 'creating the post', false);

    expect($error)->toBeInstanceOf($class);
})->with([
    'rate limited' => [429, ProviderRateLimitException::class],
    'unauthorised' => [401, ProviderAuthException::class],
    'missing permission' => [403, ProviderAuthException::class],
    'server error' => [500, ProviderTransientException::class],
    'gateway' => [504, ProviderTransientException::class],
    'bad request' => [400, ProviderPermanentException::class],
    'unprocessable' => [422, ProviderPermanentException::class],
]);

it('carries LinkedIn\'s own message on a permanent content error', function () {
    $error = (new LinkedInErrors)->errorFor(
        linkedInResponse(400, ['status' => 400, 'message' => 'Field Value validation failed in REQUEST_BODY: commentary']),
        'creating the post',
        false,
    );

    expect($error)->toBeInstanceOf(ProviderPermanentException::class)
        ->and($error->getMessage())->toBe('LinkedIn API error while creating the post (400): Field Value validation failed in REQUEST_BODY: commentary');
});

it('says only the status when the body has no message', function () {
    $error = (new LinkedInErrors)->errorFor(linkedInResponse(400), 'creating the post', false);

    expect($error->getMessage())->toBe('LinkedIn API error while creating the post (400).');
});

it('carries Retry-After on a rate limit', function () {
    $error = (new LinkedInErrors)->errorFor(linkedInResponse(429, [], ['Retry-After' => '45']), 'creating the post', false);

    assert($error instanceof ProviderRateLimitException);
    expect($error->retryAfterSeconds)->toBe(45);
});

it('reads every non-429, non-5xx rejection on an auth call as the credential being bad', function (int $status) {
    $error = (new LinkedInErrors)->errorFor(linkedInResponse($status, ['error' => 'invalid_grant']), 'exchanging the code', true);

    expect($error)->toBeInstanceOf(ProviderAuthException::class)
        ->and($error->getMessage())->toBe('LinkedIn rejected the request while exchanging the code.');
})->with([400, 401, 403]);

it('still reads 429 and 5xx on an auth call as retryable', function () {
    $adapter = new LinkedInErrors;

    expect($adapter->errorFor(linkedInResponse(429), 'exchanging the code', true))->toBeInstanceOf(ProviderRateLimitException::class);
    expect($adapter->errorFor(linkedInResponse(503), 'exchanging the code', true))->toBeInstanceOf(ProviderTransientException::class);
});

it('reads a 403 for a missing permission as a reconnect problem, not a bad post', function () {
    $error = (new LinkedInErrors)->errorFor(
        linkedInResponse(403, ['status' => 403, 'serviceErrorCode' => 100, 'message' => 'Not enough permissions to access: partnerApiPostsExternal.CREATE']),
        'creating the post',
        false,
    );

    expect($error)->toBeInstanceOf(ProviderAuthException::class);
});
