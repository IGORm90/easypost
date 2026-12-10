<?php

namespace App\Social\Providers;

use App\Models\Integration;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\SocialProviderInterface;
use App\Social\Contracts\SupportsRefresh;
use App\Social\Dto\AuthResultDto;
use App\Social\Dto\AuthUrlDto;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Dto\PostResultDto;
use App\Social\Dto\ProviderCapabilities;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderException;
use App\Social\Exceptions\ProviderPermanentException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * Instagram adapter on Instagram Login (docs/adr/0002): one sign-in is one
 * professional account. There is no Facebook Page in between, no account
 * picker and no per-channel setting — the account that signed in is the
 * channel. OAuth 2.0 against ONE Instagram app registered by the operator
 * (config('services.instagram')); its id and secret are the Instagram app's,
 * NOT the Meta app's — they live on a different screen of the same console.
 * Deliberately NOT ManualTokenAuth and NOT DeclaresAuthFields, so `GET
 * /api/providers` reports `auth_type: 'oauth'` with an empty `auth_fields`,
 * which is what lets the SPA's fast-connect branch skip the connect modal
 * entirely (Channels/Index.vue::beginConnect()).
 *
 * No PKCE: Instagram Login documents none, unlike the Facebook dialog. The
 * redirect appends `#_` to `code`; a browser never sends the fragment, but
 * the SPA reads the whole query, so it is trimmed here rather than trusted
 * to have been stripped.
 *
 * Token strategy: the code buys a short-lived token (about an hour) that
 * must be swapped at once for the long-lived one (60 days). That token is
 * renewed — not re-exchanged — through `refresh_access_token`, which Meta
 * only honours for tokens at least 24 hours old and not yet expired, so the
 * scheduled refresh window (`publishing.token_refresh_window_days`) is what
 * keeps a channel alive. The Instagram host is `graph.instagram.com`, not
 * `graph.facebook.com`; both token endpoints on it are unversioned.
 *
 * Publishing (PublishesViaMetaContainers): this network never accepts an
 * upload — every post starts as a container built from
 * MediaDto::$publicUrl (`image_url`/`video_url`), so `SupportsMedia` is
 * NOT implemented here — there is nothing to pre-upload independent of
 * the caption the container also needs, so the whole two-call sequence
 * lives inside post(). `requiresMedia: true` on capabilities() reflects
 * a hard Graph API rule, not a preference: Instagram refuses to publish
 * a container with no image/video at all. Only JPEG is accepted for
 * images: the API rejects PNG, and declaring it would let a post pass
 * validation and fail at publish time.
 */
class InstagramProvider implements ReportsConfiguration, SocialProviderInterface, SupportsRefresh
{
    use BoundsHttpTimeouts, PublishesViaMetaContainers, UsesMetaGraph;

    private const string SCOPES = 'instagram_business_basic,instagram_business_content_publish';

    private const string AUTHORIZE_URL = 'https://www.instagram.com/oauth/authorize';

    private const string CODE_EXCHANGE_URL = 'https://api.instagram.com/oauth/access_token';

    public function identifier(): string
    {
        return 'instagram';
    }

    public function name(): string
    {
        return 'Instagram';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            maxCharacters: 2_200,
            maxImages: 10,
            maxVideos: 1,
            supportsThreads: false,
            supportsScheduling: false,
            allowedMimeTypes: ['image/jpeg', 'video/mp4'],
            maxFileSizeBytes: 100_000_000,
            allowsMixedMedia: false,
            maxThreadLength: 1,
            supportedMarks: [],
            requiresMedia: true,
            requiresAltText: false,
        );
    }

    /**
     * @param  array<string, mixed>  $params  Unused: nothing must be chosen before the redirect for this provider.
     */
    public function generateAuthUrl(string $state, string $redirectUri, array $params = []): AuthUrlDto
    {
        $query = http_build_query([
            'client_id' => $this->requireConfig('client_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'response_type' => 'code',
            'scope' => self::SCOPES,
        ]);

        return new AuthUrlDto(url: self::AUTHORIZE_URL.'?'.$query);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function authenticate(array $params, string $redirectUri): AuthResultDto
    {
        $code = $params['code'] ?? null;

        if (is_string($code)) {
            $code = str_ends_with($code, '#_') ? substr($code, 0, -2) : $code;
        }

        if (! is_string($code) || $code === '') {
            throw new ProviderAuthException("{$this->name()} did not return an authorization code.");
        }

        $body = $this->call(
            fn (): Response => $this->http()->asForm()->post(self::CODE_EXCHANGE_URL, [
                'client_id' => $this->requireConfig('client_id'),
                'client_secret' => $this->requireConfig('client_secret'),
                'grant_type' => 'authorization_code',
                'redirect_uri' => $redirectUri,
                'code' => $code,
            ]),
            'exchanging the authorization code',
        );

        // Documented both flat and wrapped in a `data` array; accept either.
        $shortLived = $body['access_token'] ?? $body['data'][0]['access_token'] ?? null;

        if (! is_string($shortLived) || $shortLived === '') {
            throw new ProviderAuthException("{$this->name()} did not return an access token.");
        }

        $long = $this->call(
            fn (): Response => $this->http()->get($this->tokenUrl('access_token'), [
                'grant_type' => 'ig_exchange_token',
                'client_secret' => $this->requireConfig('client_secret'),
                'access_token' => $shortLived,
            ]),
            'exchanging the long-lived token',
        );

        $token = $long['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new ProviderAuthException("{$this->name()} did not return a long-lived access token.");
        }

        $me = $this->call(
            fn (): Response => $this->http()->get($this->graphUrl('me'), [
                'fields' => 'user_id,username,profile_picture_url',
                'access_token' => $token,
            ]),
            'fetching the account profile',
        );

        $id = $me['user_id'] ?? $me['id'] ?? null;
        $username = $me['username'] ?? null;

        if ((! is_string($id) && ! is_int($id)) || $id === '' || ! is_string($username) || $username === '') {
            throw new ProviderAuthException("{$this->name()} did not return an account id/username.");
        }

        return new AuthResultDto(
            internalId: (string) $id,
            name: '@'.$username,
            token: $token,
            expiresAt: $this->expiryFrom($long),
            picture: $this->nonEmptyString($me['profile_picture_url'] ?? null),
        );
    }

    public function refresh(Integration $integration): AuthResultDto
    {
        $currentToken = (string) $integration->token;

        if ($currentToken === '') {
            throw new ProviderAuthException("This {$this->name()} channel has no token; it must be reconnected.");
        }

        $body = $this->call(
            fn (): Response => $this->http()->get($this->tokenUrl('refresh_access_token'), [
                'grant_type' => 'ig_refresh_token',
                'access_token' => $currentToken,
            ]),
            'renewing the long-lived token',
        );

        $token = $body['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new ProviderAuthException("{$this->name()} refused to extend the token.");
        }

        return new AuthResultDto(
            internalId: (string) $integration->internal_id,
            name: (string) $integration->name,
            token: $token,
            expiresAt: $this->expiryFrom($body),
            picture: $integration->picture,
        );
    }

    /**
     * @param  PostPayloadDto[]  $chain
     * @return array<int, PostResultDto>
     */
    public function post(Integration $integration, array $chain): array
    {
        $payload = $chain[0] ?? null;

        if ($payload === null) {
            throw new ProviderPermanentException('Nothing to publish.');
        }

        // supportsThreads: false and maxThreadLength: 1 mean this can
        // never legitimately be a resumed chain — see FacebookPageProvider
        // for the same guard and the same reasoning.
        if ($payload->replyToReleaseId !== null) {
            throw new ProviderPermanentException("{$this->name()} posts cannot be attached to a previous post.");
        }

        $media = $payload->media;

        if ($media === []) {
            // Belt-and-braces: PostValidationService's requiresMedia
            // check should have already rejected this at schedule time
            // (ProviderCapabilities::$requiresMedia above), but post()
            // must not assume validation upstream always ran.
            throw new ProviderPermanentException("{$this->name()} does not publish a post without an image or video.");
        }

        $igUserId = (string) $integration->internal_id;
        $token = (string) $integration->token;

        $creationId = count($media) === 1
            ? $this->createSingleContainer($igUserId, $token, $payload->content, $media[0])
            : $this->createCarouselContainer($igUserId, $token, $payload->content, $media);

        $this->awaitContainer($token, $creationId);
        $releaseId = $this->publishContainer('media', $igUserId, $token, $creationId);

        return [0 => new PostResultDto(releaseId: $releaseId, releaseUrl: $this->permalinkOf($token, $releaseId))];
    }

    private function createSingleContainer(string $igUserId, string $token, string $caption, MediaDto $media): string
    {
        $isVideo = str_starts_with($media->mimeType, 'video/');

        // A single video is published as a reel: Instagram no longer takes
        // a feed `VIDEO` container for new posts.
        $params = $isVideo
            ? ['media_type' => 'REELS', 'video_url' => $this->requirePublicUrl($media), 'caption' => $caption]
            : ['image_url' => $this->requirePublicUrl($media), 'caption' => $caption];

        return $this->createContainer('media', $igUserId, $token, $params);
    }

    /**
     * @param  MediaDto[]  $media
     */
    private function createCarouselContainer(string $igUserId, string $token, string $caption, array $media): string
    {
        $childIds = [];

        foreach ($media as $item) {
            $childIds[] = $this->createContainer('media', $igUserId, $token, [
                'image_url' => $this->requirePublicUrl($item),
                'is_carousel_item' => 'true',
            ]);
        }

        return $this->createContainer('media', $igUserId, $token, [
            'media_type' => 'CAROUSEL',
            'children' => implode(',', $childIds),
            'caption' => $caption,
        ]);
    }

    /**
     * Best effort: the post is already published (a terminal state), so a
     * failed lookup must never fail the publish — the pipeline would retry
     * and publish a customer's post twice. The link is simply absent.
     */
    private function permalinkOf(string $token, string $releaseId): ?string
    {
        try {
            $body = $this->call(
                fn (): Response => $this->http()->get($this->graphUrl($releaseId), ['fields' => 'permalink', 'access_token' => $token]),
                'fetching the post permalink',
            );
        } catch (ProviderException) {
            return null;
        }

        return $this->nonEmptyString($body['permalink'] ?? null);
    }

    /**
     * The Instagram host serves its token endpoints without a version
     * segment, unlike the profile and publishing edges.
     */
    private function tokenUrl(string $path): string
    {
        return 'https://'.$this->graphHost().'/'.ltrim($path, '/');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function expiryFrom(array $body): ?CarbonImmutable
    {
        $expiresIn = $body['expires_in'] ?? null;

        return is_int($expiresIn) || is_float($expiresIn) ? CarbonImmutable::now()->addSeconds((int) $expiresIn) : null;
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function graphHost(): string
    {
        return 'graph.instagram.com';
    }

    protected function configPrefix(): string
    {
        return 'services.instagram';
    }
}
