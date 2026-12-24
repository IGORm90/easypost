<?php

namespace App\Social\Providers;

use App\Social\Contracts\ProviderErrorAdapter;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderException;
use App\Social\Exceptions\ProviderRateLimitException;
use App\Social\Exceptions\ProviderTransientException;
use Illuminate\Http\Client\Response;

/**
 * How LinkedIn's REST and OAuth endpoints say "no", mapped onto the
 * shared exception taxonomy for ProviderCall.
 *
 * LinkedIn fails over HTTP status alone — there is no 200-with-an-error
 * envelope like Reddit's or Telegram's — so failed() is status-only.
 *
 * A permanent content error carries LinkedIn's own `message`: the Posts
 * API's 400s are where a little-text-format escaping slip or an
 * over-long commentary surfaces ("Field Value validation failed …"), and
 * without the message the operator is left with a bare "400" and no way
 * to tell a formatting bug from a bad payload. The message is LinkedIn's
 * description of the request, never the access token, so it is safe to
 * store on the post as its error.
 *
 * A 403 is an auth error (MapsHttpErrors): on this API it means the token
 * lacks a scope (`w_member_social` revoked or never granted), which only
 * a reconnect fixes — retrying the same token forever would not.
 */
final class LinkedInErrors implements ProviderErrorAdapter
{
    use MapsHttpErrors;

    public function failed(Response $response): bool
    {
        return ! $response->successful();
    }

    public function errorFor(Response $response, string $context, bool $auth): ProviderException
    {
        return $auth ? $this->authErrorFor($response, $context) : $this->contentErrorFor($response, $context);
    }

    private function contentErrorFor(Response $response, string $context): ProviderException
    {
        $status = $response->status();
        $detail = $response->json('message');
        $message = is_string($detail) && $detail !== ''
            ? "LinkedIn API error while {$context} ({$status}): {$detail}"
            : "LinkedIn API error while {$context} ({$status}).";

        return $this->exceptionForStatus($status, $message, (int) $response->header('Retry-After'));
    }

    /**
     * The token endpoint answers a bad or expired authorization code with
     * a 400 `invalid_grant`, not a 401 — on an auth call every rejection
     * that is not throttling or an outage means the credential itself is
     * no good.
     */
    private function authErrorFor(Response $response, string $context): ProviderException
    {
        $status = $response->status();

        if ($status === 429) {
            return new ProviderRateLimitException("LinkedIn rate-limited {$context}.", (int) $response->header('Retry-After'));
        }

        if ($status >= 500) {
            return new ProviderTransientException("LinkedIn API error while {$context}.");
        }

        return new ProviderAuthException("LinkedIn rejected the request while {$context}.");
    }
}
