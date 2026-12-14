<?php

namespace App\Social\Providers;

use App\Social\Contracts\ProviderErrorAdapter;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderException;
use App\Social\Exceptions\ProviderRateLimitException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * How the three Meta-backed providers (Facebook Page, Instagram, Threads)
 * read Graph's `{"error": {message, type, code, error_subcode}}` envelope
 * and map it onto the shared exception taxonomy. Meta's *detection* half
 * (an error's shape) is identical across all three, which is why this is
 * one adapter and not three; the token-exchange step stays out of shared
 * code (UsesOAuth2Pkce's docblock explains why).
 *
 * Deliberately never includes Meta's own `message` in the returned
 * exception's text — see BoundsHttpTimeouts' docblock: that text reaches
 * `posts.error` and the API response verbatim, and Meta's message text is
 * not this app's to repeat to a customer. It is logged instead.
 */
final class MetaGraphErrors implements ProviderErrorAdapter
{
    use MapsHttpErrors;

    /**
     * @var array<int, int> Error subcodes Meta uses for "this credential
     *                      no longer works" — expired/invalid session (190), app not
     *                      installed (102), password changed (460), token expired due to
     *                      re-authorization required (463), Business Manager permission
     *                      revoked (467). See Meta's "Error Codes for Login API".
     */
    private const array AUTH_ERROR_SUBCODES = [190, 102, 460, 463, 467];

    /**
     * @var array<int, int> Top-level error codes that mean the credential
     *                      itself is no longer valid: OAuthException 190 (invalid or
     *                      expired access token) and 102 (API session). A provider can
     *                      add codes that mean the same thing for its network only.
     */
    private const array AUTH_ERROR_CODES = [190, 102];

    /**
     * @var array<int, int> Top-level error codes Meta uses for
     *                      application- and account-level rate limiting.
     */
    private const array RATE_LIMIT_CODES = [4, 17, 32, 613];

    /**
     * @param  list<int>  $extraAuthCodes  Top-level codes this network also answers with when the credential no longer works (Instagram's code 10, "account type is not business or creator"). Code 10 is Graph's generic permission denial, so it is opt-in: for another network a missing permission is not cured by reconnecting.
     */
    public function __construct(private readonly string $network, private readonly array $extraAuthCodes = []) {}

    public function failed(Response $response): bool
    {
        return ! $response->successful();
    }

    public function errorFor(Response $response, string $context, bool $auth): ProviderException
    {
        $body = $response->json();
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        $code = is_array($error) ? ($error['code'] ?? null) : null;
        $subcode = is_array($error) ? ($error['error_subcode'] ?? null) : null;
        $retryAfter = (int) $response->header('Retry-After');

        // Meta's own wording stays out of the exception (class docblock),
        // which leaves a refused call with no readable reason anywhere. The
        // log is not customer-facing, so the envelope goes there instead.
        Log::warning('Meta Graph call failed.', [
            'network' => $this->network,
            'context' => $context,
            'status' => $response->status(),
            'code' => $code,
            'subcode' => $subcode,
            'type' => is_array($error) ? ($error['type'] ?? null) : null,
            'meta_message' => is_array($error) ? ($error['message'] ?? null) : null,
            'fbtrace_id' => is_array($error) ? ($error['fbtrace_id'] ?? null) : null,
        ]);

        if (is_int($subcode) && in_array($subcode, self::AUTH_ERROR_SUBCODES, true)) {
            return new ProviderAuthException("The {$this->network} API rejected the credential while {$context} (subcode {$subcode}).");
        }

        // A revoked or expired token also arrives as the top-level code
        // alone (190 "Error validating access token"), with no subcode at
        // all — the usual shape of a page token whose grant was removed.
        // Mapping only subcodes left such a channel looking like a bad
        // request instead of one that needs reconnecting.
        if (is_int($code) && (in_array($code, self::AUTH_ERROR_CODES, true) || in_array($code, $this->extraAuthCodes, true))) {
            return new ProviderAuthException("The {$this->network} API rejected the credential while {$context} (code {$code}).");
        }

        if (is_int($code) && in_array($code, self::RATE_LIMIT_CODES, true)) {
            return new ProviderRateLimitException("The {$this->network} API rate-limited the request while {$context}.", $retryAfter);
        }

        return $this->exceptionForStatus(
            $response->status(),
            "The {$this->network} API rejected the request while {$context} ({$response->status()}).",
            $retryAfter,
        );
    }
}
