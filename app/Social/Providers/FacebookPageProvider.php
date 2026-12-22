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
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Facebook Page adapter. OAuth 2.0 against ONE Meta app registered by
 * the operator (config('services.facebook_page')) — deliberately NOT
 * ManualTokenAuth and NOT DeclaresAuthFields, so `GET /api/providers`
 * reports `auth_type: 'oauth'` with an empty `auth_fields`, which is
 * what lets the SPA's fast-connect branch skip the connect modal
 * entirely (Channels/Index.vue::beginConnect()).
 *
 * A channel is a PAGE, not the person who signed in (docs/adr/0001):
 * one sign-in can own many pages, so this provider implements
 * RequiresChannelSelection and the callback creates no channel on its own.
 * `authenticate()` returns the long-lived USER token only as the
 * credential the choice is made with; `selectableChannels()` lists the
 * pages the user can publish to and `channelFor()` builds the channel for
 * each one ticked.
 *
 * Token strategy — the one thing worth getting right here: a PAGE token
 * obtained from a long-lived user token has no expiry. That is the token
 * stored as `integrations.token`, with `expiresAt = null`, so there is
 * nothing to refresh (no SupportsRefresh): re-exchanging a long-lived user
 * token would only hand back a token with the same ~60 day life, which is
 * how the earlier "store the user token" design killed channels after two
 * months. The user token itself is never stored on a channel. A revoked
 * grant surfaces as Graph error 190/460/467 on the next publish, which
 * MetaGraphErrors maps to ProviderAuthException — the channel is flagged
 * for reconnection.
 *
 * PKCE (UsesOAuth2Pkce) is not required by Facebook Login's server-side
 * flow, but is used anyway — one authorization-code flow shared across
 * every Block 5 network rather than a bespoke one for the networks that
 * happen not to need it. Whether Facebook accepts the extra parameter is
 * only provable against the live app.
 */
class FacebookPageProvider implements ReportsConfiguration, RequiresChannelSelection, SocialProviderInterface
{
    use BoundsHttpTimeouts, ReadsMediaFiles, UsesMetaGraph, UsesOAuth2Pkce;

    private const string SCOPES = 'pages_show_list,pages_manage_posts,pages_read_engagement';

    /** The page task that allows publishing; pages where the user lacks it cannot be channels. */
    private const string PUBLISH_TASK = 'CREATE_CONTENT';

    /** `/me/accounts` page size, and a cap so a runaway cursor cannot loop forever. */
    private const int ACCOUNTS_PAGE_SIZE = 100;

    private const int ACCOUNTS_MAX_PAGES = 10;

    public function identifier(): string
    {
        return 'facebook-page';
    }

    public function name(): string
    {
        return 'Facebook Page';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            maxCharacters: 63_206,
            maxImages: 1,
            maxVideos: 0,
            supportsThreads: false,
            supportsScheduling: false,
            allowedMimeTypes: ['image/jpeg', 'image/png', 'image/gif'],
            maxFileSizeBytes: 10_000_000,
            allowsMixedMedia: false,
            maxThreadLength: 1,
            supportedMarks: [],
            requiresMedia: false,
            requiresAltText: false,
        );
    }

    /**
     * With a Facebook Login for Business configuration (it carries the
     * permissions and the token type), the dialog takes `config_id` INSTEAD
     * of `scope`; without one the classic scope list is sent.
     *
     * @param  array<string, mixed>  $params  Unused: nothing must be chosen before the redirect for this provider.
     */
    public function generateAuthUrl(string $state, string $redirectUri, array $params = []): AuthUrlDto
    {
        $verifier = $this->pkceVerifier();
        $configId = config('services.facebook_page.login_config_id');

        $query = http_build_query([
            'client_id' => $this->requireConfig('client_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'response_type' => 'code',
            ...(is_string($configId) && $configId !== '' ? ['config_id' => $configId] : ['scope' => self::SCOPES]),
            'code_challenge' => $this->pkceChallenge($verifier),
            'code_challenge_method' => 'S256',
        ]);

        return new AuthUrlDto(url: $this->facebookDialogUrl().'?'.$query, extra: ['code_verifier' => $verifier]);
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

        $verifier = $params['code_verifier'] ?? null;

        $body = $this->call(
            fn (): Response => $this->http()->get($this->graphUrl('oauth/access_token'), array_filter([
                'client_id' => $this->requireConfig('client_id'),
                'client_secret' => $this->requireConfig('client_secret'),
                'redirect_uri' => $redirectUri,
                'code' => $code,
                'code_verifier' => is_string($verifier) && $verifier !== '' ? $verifier : null,
            ])),
            'exchanging the authorization code',
        );

        $shortLivedToken = $body['access_token'] ?? null;

        if (! is_string($shortLivedToken) || $shortLivedToken === '') {
            throw new ProviderAuthException("{$this->name()} did not return an access token.");
        }

        return $this->userAuthFromShortLivedToken($shortLivedToken);
    }

    /**
     * @return list<array{value: string, label: string, picture: ?string}>
     */
    public function selectableChannels(AuthResultDto $auth): array
    {
        return array_map(fn (array $page): array => [
            'value' => $page['id'],
            'label' => $page['name'],
            'picture' => $page['picture'],
        ], $this->publishablePages($auth->token));
    }

    public function channelFor(AuthResultDto $auth, string $value): AuthResultDto
    {
        foreach ($this->publishablePages($auth->token) as $page) {
            if ($page['id'] === $value) {
                return new AuthResultDto(
                    internalId: $page['id'],
                    name: $page['name'],
                    token: $page['access_token'],
                    picture: $page['picture'],
                );
            }
        }

        throw new ProviderPermanentException("This {$this->name()} page is not available to connect.");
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
        // never legitimately be a resumed chain — a non-null anchor here
        // means something upstream broke the "one segment, one channel"
        // invariant, and publishing anyway would attach an unrelated
        // reply relationship this network does not model for pages.
        if ($payload->replyToReleaseId !== null) {
            throw new ProviderPermanentException("{$this->name()} posts cannot be attached to a previous post.");
        }

        $pageId = (string) $integration->internal_id;
        $pageToken = (string) $integration->token;
        $media = $payload->media[0] ?? null;

        $result = $media !== null
            ? $this->publishPhoto($pageId, $pageToken, $payload, $media)
            : $this->publishFeed($pageId, $pageToken, $payload);

        return [0 => new PostResultDto(
            releaseId: $result->releaseId,
            releaseUrl: $this->permalinkOf($pageToken, $result->releaseId),
        )];
    }

    private function publishFeed(string $pageId, string $pageToken, PostPayloadDto $payload): PostResultDto
    {
        $body = $this->call(
            fn (): Response => $this->http()->asForm()->post($this->graphUrl("{$pageId}/feed"), [
                'message' => $payload->content,
                'access_token' => $pageToken,
            ]),
            'publishing a post',
        );

        return $this->resultFromId($body, 'post');
    }

    private function publishPhoto(string $pageId, string $pageToken, PostPayloadDto $payload, MediaDto $media): PostResultDto
    {
        $body = $this->call(
            fn (): Response => $this->uploadHttp()->asMultipart()->post($this->graphUrl("{$pageId}/photos"), [
                ['name' => 'caption', 'contents' => $payload->content],
                ['name' => 'access_token', 'contents' => $pageToken],
                [
                    'name' => 'source',
                    'contents' => $this->fileStream($media),
                    'filename' => $media->filename(),
                    'headers' => $this->fileHeaders($media),
                ],
            ]),
            'publishing a photo post',
        );

        // /photos returns { id, post_id } — post_id is the feed story's
        // id and what a customer would recognise as "the post"; id alone
        // identifies only the photo attachment.
        $releaseId = $body['post_id'] ?? $body['id'] ?? null;

        if (! is_string($releaseId) || $releaseId === '') {
            throw new ProviderPermanentException("The {$this->name()} API did not return a post id.");
        }

        return new PostResultDto(releaseId: $releaseId);
    }

    /**
     * Best effort: the post is already published (a terminal state), so a
     * failed lookup must never fail the publish — the pipeline would retry
     * and publish a customer's post twice. The link is simply absent.
     */
    private function permalinkOf(string $pageToken, string $releaseId): ?string
    {
        try {
            $body = $this->call(
                fn (): Response => $this->http()->get($this->graphUrl($releaseId), ['fields' => 'permalink_url', 'access_token' => $pageToken]),
                'fetching the post permalink',
            );
        } catch (ProviderException) {
            return null;
        }

        $permalink = $body['permalink_url'] ?? null;

        return is_string($permalink) && $permalink !== '' ? $permalink : null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function resultFromId(array $body, string $context): PostResultDto
    {
        $id = $body['id'] ?? null;

        if (! is_string($id) || $id === '') {
            throw new ProviderPermanentException("The {$this->name()} API did not return a {$context} id.");
        }

        return new PostResultDto(releaseId: $id);
    }

    /**
     * Every page of `/me/accounts` the user may publish to. Pages are
     * walked by the `after` cursor — never by the `next` URL, which is a
     * value from a response and would have to be trusted as a request
     * target.
     *
     * @return list<array{id: string, name: string, access_token: string, picture: ?string}>
     */
    private function publishablePages(string $userToken): array
    {
        $pages = [];
        $skipped = [];
        $returned = 0;
        $after = null;

        for ($requests = 0; $requests < self::ACCOUNTS_MAX_PAGES; $requests++) {
            $body = $this->call(
                fn (): Response => $this->http()->get($this->graphUrl('me/accounts'), array_filter([
                    'fields' => 'id,name,picture{url},access_token,tasks',
                    'limit' => self::ACCOUNTS_PAGE_SIZE,
                    'after' => $after,
                    'access_token' => $userToken,
                ])),
                'listing pages',
            );

            $data = $body['data'] ?? [];

            foreach (is_array($data) ? $data : [] as $page) {
                if (! is_array($page)) {
                    continue;
                }

                $returned++;
                $tasks = is_array($page['tasks'] ?? null) ? $page['tasks'] : [];

                // The reason is recorded because "no channels" is otherwise
                // indistinguishable between "the user ticked no page", "the
                // role cannot publish" and "Meta omitted a field".
                $reason = match (true) {
                    ! is_string($page['id'] ?? null) || ! is_string($page['name'] ?? null) => 'missing_id_or_name',
                    ! is_string($page['access_token'] ?? null) => 'missing_access_token',
                    ! in_array(self::PUBLISH_TASK, $tasks, true) => 'no_publish_task',
                    default => null,
                };

                if ($reason !== null) {
                    // Ids, reasons and task names only — never a token.
                    $skipped[] = ['id' => is_string($page['id'] ?? null) ? $page['id'] : null, 'reason' => $reason, 'tasks' => $tasks];

                    continue;
                }

                $picture = $page['picture']['data']['url'] ?? null;

                $pages[] = [
                    'id' => $page['id'],
                    'name' => $page['name'],
                    'access_token' => $page['access_token'],
                    'picture' => is_string($picture) && $picture !== '' ? $picture : null,
                ];
            }

            $next = $body['paging']['cursors']['after'] ?? null;

            if (! is_string($next) || $next === '' || ! isset($body['paging']['next'])) {
                break;
            }

            $after = $next;
        }

        if ($pages === []) {
            Log::warning('Facebook page listing returned no publishable page.', [
                'returned' => $returned,
                'publishable' => 0,
                'skipped' => $skipped,
                // An empty listing with nothing skipped means Meta granted this
                // token no page at all; what it WAS granted is the next question.
                // Not named `token`: RedactSensitiveContext blanks any key matching
                // /token|secret|…/, which would hide exactly this diagnosis.
                'grant' => $this->inspectToken($userToken),
            ]);
        }

        return $pages;
    }

    /**
     * Diagnostics only: what Meta says the user token is allowed to do
     * (`debug_token`: validity, scopes, and per-scope target page ids). Used
     * solely to explain an empty page listing, so it must never fail the
     * sign-in — any error becomes a note in the log instead. The app token
     * (`id|secret`) authorises the call; it and the user token stay out of the
     * returned array, which is written to the log.
     *
     * @return array<string, mixed>
     */
    private function inspectToken(string $userToken): array
    {
        try {
            $body = $this->call(
                fn (): Response => $this->http()->get($this->graphUrl('debug_token'), [
                    'input_token' => $userToken,
                    'access_token' => $this->requireConfig('client_id').'|'.$this->requireConfig('client_secret'),
                ]),
                'inspecting the user token',
            );
        } catch (ProviderException $e) {
            return ['inspection_failed' => $e->getMessage()];
        }

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];

        return [
            'is_valid' => $data['is_valid'] ?? null,
            'type' => $data['type'] ?? null,
            'scopes' => $data['scopes'] ?? null,
            'granular_scopes' => $data['granular_scopes'] ?? null,
            'error' => $data['error'] ?? null,
        ];
    }

    private function userAuthFromShortLivedToken(string $shortLivedToken): AuthResultDto
    {
        $body = $this->call(
            fn (): Response => $this->http()->get($this->graphUrl('oauth/access_token'), [
                'grant_type' => 'fb_exchange_token',
                'client_id' => $this->requireConfig('client_id'),
                'client_secret' => $this->requireConfig('client_secret'),
                'fb_exchange_token' => $shortLivedToken,
            ]),
            'exchanging the long-lived token',
        );

        $token = $body['access_token'] ?? null;
        $expiresIn = $body['expires_in'] ?? null;

        // Meta's short-lived, code-exchange token lives about an hour; the
        // page tokens derived LATER from the long-lived user token are the
        // ones with no expiry, so the swap has to happen before the user's
        // choice is made.
        if (! is_string($token) || $token === '') {
            throw new ProviderAuthException("{$this->name()} did not return a long-lived access token.");
        }

        $me = $this->call(
            fn (): Response => $this->http()->get($this->graphUrl('me'), ['fields' => 'id,name', 'access_token' => $token]),
            'fetching the account profile',
        );

        $id = $me['id'] ?? null;
        $name = $me['name'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($name) || $name === '') {
            throw new ProviderAuthException("{$this->name()} did not return an account id/name.");
        }

        return new AuthResultDto(
            internalId: $id,
            name: $name,
            token: $token,
            expiresAt: is_int($expiresIn) || is_float($expiresIn) ? CarbonImmutable::now()->addSeconds((int) $expiresIn) : null,
        );
    }

    protected function configPrefix(): string
    {
        return 'services.facebook_page';
    }
}
