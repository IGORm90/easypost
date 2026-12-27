<?php

namespace App\Social\Providers;

use App\Social\Contracts\ProviderErrorAdapter;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderRateLimitException;
use App\Social\Exceptions\ProviderTransientException;
use Illuminate\Http\Client\Response;

/**
 * How TikTok's endpoints say "no", mapped onto the shared exception
 * taxonomy for ProviderCall.
 *
 * TikTok does not fail over HTTP status alone, so failed() is not "not
 * 2xx". The posting endpoints nest their verdict in `error.code` ("ok" on
 * success) and some answer a refusal with a 200 (creator info's
 * `reached_active_user_cap`); the OAuth endpoints put a flat `error`
 * string in the body, and the token endpoint's own documentation shows
 * such a body under "successful response". Trusting the status alone
 * would let a refused request through as a success.
 */
final class TikTokErrors implements ProviderErrorAdapter
{
    use MapsHttpErrors;

    public function failed(Response $response): bool
    {
        if (! $response->successful()) {
            return true;
        }

        $error = $response->json('error');

        if (is_array($error)) {
            $code = $error['code'] ?? 'ok';

            return is_string($code) && $code !== '' && $code !== 'ok';
        }

        return is_string($error) && $error !== '';
    }

    public function errorFor(Response $response, string $context, bool $auth): ProviderException
    {
        return $auth ? $this->authErrorFor($response, $context) : $this->contentErrorFor($response, $context);
    }

    /**
     * On an OAuth call every rejection that is not throttling or an outage
     * means the credential itself is no good — the token endpoint answers a
     * dead refresh token with `invalid_grant`, and sometimes over a 200.
     * The message names only the context: `error_description` is TikTok's
     * free text and can echo a credential back, so it never reaches
     * `posts.error`.
     */
    private function authErrorFor(Response $response, string $context): ProviderException
    {
        $status = $response->status();
        $code = $this->codeOf($response);

        return match (true) {
            $status === 429 => new ProviderRateLimitException("TikTok rate-limited {$context}.", $this->retryAfter($response)),
            $status >= 500, $code === 'server_error', $code === 'temporarily_unavailable' => new ProviderTransientException("TikTok API error while {$context}."),
            default => new ProviderAuthException("TikTok rejected the request while {$context}."),
        };
    }

    /**
     * Codes that mean the credential is no good: only a reconnect (or a
     * refresh) fixes them, so the pipeline flags the channel rather than
     * failing one post.
     */
    private const array AUTH_CODES = ['access_token_invalid', 'scope_not_authorized', 'scope_permission_missed'];

    /**
     * What the customer is told when the app has not passed TikTok's audit.
     * TikTok's own message is a bare code; this is the one refusal the
     * customer can act on (make the TikTok account private), so it gets
     * words.
     */
    private const string UNAUDITED_CODE = 'unaudited_client_can_only_post_to_private_accounts';

    private function contentErrorFor(Response $response, string $context): ProviderException
    {
        $status = $response->status();
        $code = $this->codeOf($response);

        if ($code === self::UNAUDITED_CODE) {
            return new ProviderPermanentException(
                "TikTok only accepts private posts from EasyPost until TikTok has audited the app: set the TikTok account to private and try again ({$context}).",
            );
        }

        $message = $this->messageFor($response, $context, $status, $code);

        return match (true) {
            $code !== null && in_array($code, self::AUTH_CODES, true) => new ProviderAuthException($message),
            $status === 429 => new ProviderRateLimitException($message, $this->retryAfter($response)),
            $status >= 500 => new ProviderTransientException($message),
            // A 403 on this API is a verdict on the post or on the app
            // (private-only, a cap, a banned creator, an unverified media
            // URL), never "the token is bad" — that is a 401 with one of
            // AUTH_CODES. Reconnecting the channel fixes none of them.
            // Likewise a refusal that arrived over a 200 (creator info):
            // nothing there says retrying would help.
            $status >= 400 || $code !== null => new ProviderPermanentException($message),
            default => new ProviderTransientException($message),
        };
    }

    private function codeOf(Response $response): ?string
    {
        $error = $response->json('error');
        $code = is_array($error) ? ($error['code'] ?? null) : $error;

        return is_string($code) && $code !== '' ? $code : null;
    }

    /**
     * TikTok's own `code` and `message` describe the request, never the
     * access token, so they are safe to store on the post as its error.
     */
    private function messageFor(Response $response, string $context, int $status, ?string $code): string
    {
        if ($code === null) {
            return "TikTok API error while {$context} ({$status}).";
        }

        $detail = $response->json('error.message');

        return is_string($detail) && $detail !== ''
            ? "TikTok API error while {$context} ({$code}): {$detail}"
            : "TikTok API error while {$context} ({$code}).";
    }

    /**
     * TikTok's limits are a one-minute sliding window and the docs name no
     * reset header, so absent a Retry-After the wait is the window itself:
     * anything shorter would only spend the next attempt.
     */
    private function retryAfter(Response $response): int
    {
        $header = (int) $response->header('Retry-After');

        return $header > 0 ? $header : 60;
    }
}
