<?php

namespace App\Social\Providers;

use App\Models\Integration;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\RequiresChannelSelection;
use App\Social\Contracts\SocialProviderInterface;
use App\Social\Dto\AuthResultDto;
use App\Social\Dto\AuthUrlDto;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Dto\PostResultDto;
use App\Social\Dto\ProviderCapabilities;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderException;
use App\Social\Exceptions\ProviderPermanentException;
use Illuminate\Http\Client\Response;

/**
 * Instagram adapter on Unified Login (docs/adr/0003). The sign-in is a
 * Facebook Login for Business dialog driven by a Configuration
 * (`config_id`, config('services.instagram.login_config_id')) that carries
 * the permissions and the token type; there is no `scope` parameter and no
 * Facebook Page involved. The code is exchanged, with the Meta app's own
 * id and secret (config('services.instagram')), for a Business Integration
 * System User token: it belongs to the client's business portfolio rather
 * than to the person who signed in, and the Configuration is meant to be set
 * to never expire it (docs/adr/0003; that option is only provable against a
 * live app), so there is nothing to renew (no SupportsRefresh). A token the
 * client revoked, or whose account moved to another portfolio, fails with a
 * Graph auth error on the next call, which MetaGraphErrors maps to
 * ProviderAuthException — the channel is flagged for reconnection.
 *
 * One token can reach several professional accounts, so this provider
 * implements RequiresChannelSelection: `authenticate()` returns only the
 * credential the choice is made with (it names no account; see SIGN_IN_ID), and
 * `selectableChannels()` / `channelFor()` read `/me/assigned_instagram_accounts`.
 * Deliberately NOT ManualTokenAuth and NOT DeclaresAuthFields, so `GET
 * /api/providers` reports `auth_type: 'oauth'` with an empty `auth_fields`,
 * which is what lets the SPA's fast-connect branch skip the connect modal
 * entirely (Channels/Index.vue::beginConnect()).
 *
 * No PKCE: the Unified Login dialog documents none, so none is sent.
 *
 * Publishing (PublishesViaMetaContainers): this network never accepts an
 * upload — every post starts as a container built from
 * MediaDto::$publicUrl (`image_url`/`video_url`), so `SupportsMedia` is
 * NOT implemented here — there is nothing to pre-upload independent of
 * the caption the container also needs, so the whole two-call sequence
 * lives inside post(). Every call goes to `graph.facebook.com` with the
 * Instagram account id in the path. `requiresMedia: true` on capabilities()
 * reflects a hard Graph API rule, not a preference: Instagram refuses to
 * publish a container with no image/video at all. Only JPEG is accepted for
 * images: the API rejects PNG, and declaring it would let a post pass
 * validation and fail at publish time.
 */
class InstagramProvider implements ReportsConfiguration, RequiresChannelSelection, SocialProviderInterface
{
    use BoundsHttpTimeouts, PublishesViaMetaContainers, UsesMetaGraph;

    /** `/me/assigned_instagram_accounts` page size, and a cap so a runaway cursor cannot loop forever. */
    private const int ACCOUNTS_PAGE_SIZE = 100;

    private const int ACCOUNTS_MAX_PAGES = 10;

    private const string ACCOUNT_FIELDS = 'id,username';

    private const string ACCOUNT_FIELDS_WITH_PICTURE = 'id,username,profile_picture_url';

    /**
     * What `authenticate()` reports for the credential itself. The sign-in
     * identifies no account (the user picks one next), and this value is
     * only ever held for the ten minutes of that choice, never stored on a
     * channel.
     */
    private const string SIGN_IN_ID = 'unified-login';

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
            'config_id' => $this->requireConfig('login_config_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'response_type' => 'code',
        ]);

        return new AuthUrlDto(url: $this->facebookDialogUrl().'?'.$query);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function authenticate(array $params, string $redirectUri): AuthResultDto
    {
        $code = $params['code'] ?? null;

        if (! is_string($code) || $code === '') {
            throw new ProviderAuthException("{$this->name()} did not return an authorization code.");
        }

        $body = $this->call(
            fn (): Response => $this->http()->get($this->graphUrl('oauth/access_token'), [
                'client_id' => $this->requireConfig('client_id'),
                'client_secret' => $this->requireConfig('client_secret'),
                'redirect_uri' => $redirectUri,
                'code' => $code,
            ]),
            'exchanging the authorization code',
        );

        $token = $body['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new ProviderAuthException("{$this->name()} did not return an access token.");
        }

        return new AuthResultDto(internalId: self::SIGN_IN_ID, name: $this->name(), token: $token);
    }

    /**
     * @return list<array{value: string, label: string, picture: ?string}>
     */
    public function selectableChannels(AuthResultDto $auth): array
    {
        return array_map(fn (array $account): array => [
            'value' => $account['id'],
            'label' => '@'.$account['username'],
            'picture' => $account['picture'],
        ], $this->assignedAccounts($auth->token));
    }

    public function channelFor(AuthResultDto $auth, string $value): AuthResultDto
    {
        // Re-lists instead of trusting the browser's value (the contract's
        // rule), at the cost of one more Graph call per chosen account.
        foreach ($this->assignedAccounts($auth->token) as $account) {
            if ($account['id'] === $value) {
                return new AuthResultDto(
                    internalId: $account['id'],
                    name: '@'.$account['username'],
                    token: $auth->token,
                    picture: $account['picture'],
                );
            }
        }

        throw new ProviderPermanentException("This {$this->name()} account is not available to connect.");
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
     * Every account of `/me/assigned_instagram_accounts`, walked by the
     * `after` cursor — never by the `next` URL, which is a value from a
     * response and would have to be trusted as a request target. At most
     * ACCOUNTS_MAX_PAGES pages are read, so a token that reaches more than
     * ACCOUNTS_PAGE_SIZE x ACCOUNTS_MAX_PAGES accounts is silently cut off.
     *
     * The picture is requested with the rest, but is the one field not
     * documented for this edge; an unknown field is a 400, and losing an
     * avatar must not lose the channel, so the listing is retried without
     * it (the channel then simply has no picture) and the later pages keep
     * the reduced list.
     *
     * @return list<array{id: string, username: string, picture: ?string}>
     */
    private function assignedAccounts(string $token): array
    {
        $fields = self::ACCOUNT_FIELDS_WITH_PICTURE;
        $accounts = [];
        $after = null;

        for ($page = 0; $page < self::ACCOUNTS_MAX_PAGES; $page++) {
            try {
                $body = $this->accountsPage($token, $fields, $after);
            } catch (ProviderPermanentException $e) {
                if ($fields === self::ACCOUNT_FIELDS) {
                    throw $e;
                }

                $fields = self::ACCOUNT_FIELDS;
                $body = $this->accountsPage($token, $fields, $after);
            }

            $data = $body['data'] ?? [];

            foreach (is_array($data) ? $data : [] as $account) {
                $id = is_array($account) ? $account['id'] ?? null : null;
                $username = is_array($account) ? $account['username'] ?? null : null;

                if ((! is_string($id) && ! is_int($id)) || $id === '' || ! is_string($username) || $username === '') {
                    continue;
                }

                $accounts[] = [
                    'id' => (string) $id,
                    'username' => $username,
                    'picture' => $this->nonEmptyString($account['profile_picture_url'] ?? null),
                ];
            }

            $next = $body['paging']['cursors']['after'] ?? null;

            if (! is_string($next) || $next === '' || ! isset($body['paging']['next'])) {
                break;
            }

            $after = $next;
        }

        return $accounts;
    }

    /**
     * @return array<string, mixed>
     */
    private function accountsPage(string $token, string $fields, ?string $after): array
    {
        return $this->call(
            fn (): Response => $this->http()->get($this->graphUrl('me/assigned_instagram_accounts'), array_filter([
                'fields' => $fields,
                'limit' => self::ACCOUNTS_PAGE_SIZE,
                'after' => $after,
                'access_token' => $token,
            ])),
            'listing accounts',
        );
    }

    /**
     * Graph answers code 10 ("Access is denied because the instagram account
     * type is not business or creator") when a connected account has since
     * been switched back to a personal one: only reconnecting can fix it.
     *
     * @return list<int>
     */
    protected function extraAuthErrorCodes(): array
    {
        return [10];
    }

    /**
     * Unlike the other Meta providers this one is only usable with the
     * Configuration id as well: the dialog has no `scope` to fall back on.
     *
     * @return list<string>
     */
    protected function requiredConfigKeys(): array
    {
        return ['client_id', 'client_secret', 'login_config_id'];
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function configPrefix(): string
    {
        return 'services.instagram';
    }
}
