<?php

namespace App\Social\Providers;

use App\Models\Integration;
use App\Social\Contracts\ProviderErrorAdapter;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\SocialProviderInterface;
use App\Social\Contracts\SupportsDeletion;
use App\Social\Contracts\SupportsMedia;
use App\Social\Dto\AuthResultDto;
use App\Social\Dto\AuthUrlDto;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Dto\PostResultDto;
use App\Social\Dto\ProviderCapabilities;
use App\Social\Exceptions\ProviderAuthException;
use App\Social\Exceptions\ProviderException;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\ProviderTransientException;
use App\Support\Exceptions\UnsafeRemoteHostException;
use App\Support\SafeRemoteHost;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * LinkedIn adapter for a PERSONAL PROFILE channel. OAuth 2.0
 * authorization-code grant against ONE app-level client registered by the
 * operator (config('services.linkedin')) with the two self-serve products
 * "Share on LinkedIn" (`w_member_social`) and "Sign in with LinkedIn using
 * OpenID Connect" (`openid`, `profile`) — neither needs LinkedIn's review,
 * which is the whole reason the profile ships before Pages. Not
 * ManualTokenAuth / DeclaresAuthFields, so the SPA skips the connect modal
 * and goes straight to LinkedIn, like Reddit.
 *
 * Deliberately NOT SupportsRefresh. LinkedIn issues programmatic refresh
 * tokens only to approved Marketing Developer Platform partners; a
 * Share-on-LinkedIn app gets a 60-day access token and nothing to renew
 * it with. Pretending otherwise (implementing refresh() to throw) would
 * put every LinkedIn channel into TokenRefreshService's sweep a week
 * before expiry only to mark it broken — instead the channel's sign-in
 * is renewed by reconnecting, which LinkedIn makes cheap (the consent
 * screen is skipped while the member is still signed in), and the app
 * warns ahead of time from `token_expires_at` (GLOSSARY: «Срок входа»).
 *
 * No PKCE: LinkedIn documents PKCE only for native apps on loopback
 * redirect URIs; the web 3-legged flow requires `client_secret` at the
 * token exchange, which is sent in the form body (not HTTP Basic).
 *
 * Company Pages are NOT this provider and must not become a branch in it.
 * They are a separate channel kind with their own sign-in: they need the
 * Community Management API, which LinkedIn grants only to an app that has
 * no other products — i.e. a second LinkedIn app with its own client id —
 * and a different author URN (`urn:li:organization:…`).
 */
class LinkedInProvider implements ReportsConfiguration, SocialProviderInterface, SupportsDeletion, SupportsMedia
{
    use BoundsHttpTimeouts, ReadsMediaFiles;

    private const string AUTHORIZE_URL = 'https://www.linkedin.com/oauth/v2/authorization';

    private const string TOKEN_URL = 'https://www.linkedin.com/oauth/v2/accessToken';

    private const string USERINFO_URL = 'https://api.linkedin.com/v2/userinfo';

    private const string SCOPES = 'openid profile w_member_social';

    private const string API_BASE = 'https://api.linkedin.com';

    public function identifier(): string
    {
        return 'linkedin';
    }

    public function name(): string
    {
        return 'LinkedIn';
    }

    /**
     * - 3000 characters: the Posts API documents no commentary limit (only
     *   a FIELD_LENGTH_TOO_LONG error); 3000 is the documented limit of
     *   the legacy UGC API and of LinkedIn's own composer, and refusing in
     *   the editor beats a 400 at publish time.
     * - No marks: LinkedIn's little text format has no bold/italic, and
     *   `*`, `_`, `~` are reserved characters it requires escaped.
     * - No threads: a LinkedIn post has no reply chain of its own.
     * - 100 MB: LinkedIn takes 500 MB video, but the upload runs inside
     *   the 90 s publish job, and the media import cap is 100 MB anyway.
     *   Raising it means moving the upload out of the publish job first.
     */
    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            maxCharacters: 3000,
            maxImages: 20,
            maxVideos: 1,
            supportsThreads: false,
            supportsScheduling: false,
            allowedMimeTypes: ['image/jpeg', 'image/png', 'image/gif', 'video/mp4'],
            maxFileSizeBytes: 100_000_000,
            allowsMixedMedia: false,
            maxThreadLength: 1,
            supportedMarks: [],
            requiresMedia: false,
        );
    }

    public function isConfigured(): bool
    {
        foreach (['client_id', 'client_secret'] as $key) {
            $value = config("services.linkedin.{$key}");

            if (! is_string($value) || $value === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $params  Unused: nothing is chosen before the redirect.
     */
    public function generateAuthUrl(string $state, string $redirectUri, array $params = []): AuthUrlDto
    {
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->requireConfig('client_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'scope' => self::SCOPES,
        ], '', '&', PHP_QUERY_RFC3986);

        return new AuthUrlDto(url: self::AUTHORIZE_URL.'?'.$query);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function authenticate(array $params, string $redirectUri): AuthResultDto
    {
        $code = $params['code'] ?? null;

        if (! is_string($code) || $code === '') {
            throw new ProviderAuthException('LinkedIn did not return an authorization code.');
        }

        $body = $this->api()->json(
            fn (): Response => $this->http()->asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'client_id' => $this->requireConfig('client_id'),
                'client_secret' => $this->requireConfig('client_secret'),
            ]),
            'exchanging the authorization code',
            auth: true,
        );

        $accessToken = $body['access_token'] ?? null;
        $expiresIn = $body['expires_in'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw new ProviderAuthException('LinkedIn did not return an access token.');
        }

        $me = $this->api()->json(
            fn (): Response => $this->http()->withToken($accessToken)->get(self::USERINFO_URL),
            'fetching the member profile',
            auth: true,
        );

        // `sub` is the member id the Posts API's author URN is built from
        // (`urn:li:person:{sub}`). It is also this channel's internal_id,
        // which is what makes a reconnect with the SAME profile renew the
        // existing channel and one with a different profile create a new
        // channel instead of silently re-pointing it (IntegrationService).
        $sub = $me['sub'] ?? null;
        $name = $me['name'] ?? null;
        $picture = $me['picture'] ?? null;

        if (! is_string($sub) || $sub === '') {
            throw new ProviderAuthException('LinkedIn did not return a member id.');
        }

        return new AuthResultDto(
            internalId: $sub,
            name: is_string($name) && $name !== '' ? $name : 'LinkedIn member',
            token: $accessToken,
            refreshToken: null,
            expiresAt: is_int($expiresIn) || is_float($expiresIn) ? CarbonImmutable::now()->addSeconds((int) $expiresIn) : null,
            picture: is_string($picture) && $picture !== '' ? $picture : null,
        );
    }

    /**
     * One segment, one post. capabilities() already tells the editor this
     * network has no threads, so a longer chain — or a resumed one, whose
     * first segment names a post to continue — can only reach here by a
     * bug upstream; publishing it as a detached second post would be the
     * wrong post on the customer's profile, so it is refused before any
     * request goes out.
     *
     * @param  array<int, PostPayloadDto>  $chain
     * @return array<int, PostResultDto>
     */
    public function post(Integration $integration, array $chain): array
    {
        if (count($chain) !== 1) {
            throw new ProviderPermanentException('LinkedIn publishes exactly one post per channel; threads are not supported.');
        }

        $payload = $chain[0];

        if ($payload->replyToReleaseId !== null) {
            throw new ProviderPermanentException('LinkedIn cannot continue an earlier post; threads are not supported.');
        }

        $body = [
            'author' => $this->authorUrn($integration),
            'commentary' => $this->commentary($payload->content),
            'visibility' => 'PUBLIC',
            'distribution' => [
                'feedDistribution' => 'MAIN_FEED',
                'targetEntities' => [],
                'thirdPartyDistributionChannels' => [],
            ],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ];

        $content = $this->content($payload->media);

        if ($content !== null) {
            $body['content'] = $content;
        }

        $token = (string) $integration->token;

        $response = $this->api()->response(
            fn (): Response => $this->rest($token)->post(self::API_BASE.'/rest/posts', $body),
            'creating the post',
        );

        // The post's id travels ONLY in this header of an empty 201. A
        // success without it is not something to record as published —
        // there would be nothing to link to or delete — so it is retried
        // like any other answer LinkedIn should not have given.
        $urn = $response->header('x-restli-id');

        if ($urn === '') {
            throw new ProviderTransientException('LinkedIn accepted the post but returned no post id.');
        }

        return [new PostResultDto(releaseId: $urn, releaseUrl: 'https://www.linkedin.com/feed/update/'.$urn.'/')];
    }

    /**
     * Turns the app's canonical body into LinkedIn "little text format".
     *
     * LinkedIn REQUIRES every reserved character escaped with a backslash,
     * "even if those characters are not used in one of the supported
     * elements" — an unescaped `(` or `@` gets the post refused or the
     * text after it swallowed. So every reserved character is escaped,
     * with one exception: a hashtag (`#` at the start of the text or after
     * whitespace, followed by a letter or digit) is copied whole, `_`
     * included, because an escaped `\#` publishes as plain text and the
     * customer's hashtag would silently stop being one. Mentions are not
     * supported (they need the person's URN), so `@` is always escaped.
     *
     * The app's own markup markers (`**`, `~~`, `` ` ``, `[text](url)`) are
     * not translated: this network has no marks (capabilities()), so they
     * reach the reader literally, which the editor already warns about.
     */
    private function commentary(string $content): string
    {
        $hashtag = '/(?<=^|\s)#[\p{L}\p{N}][\p{L}\p{N}_]*/u';
        $out = '';
        $offset = 0;

        if (preg_match_all($hashtag, $content, $matches, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($matches[0] as [$tag, $position]) {
                $out .= $this->escapeLittleText(substr($content, $offset, $position - $offset)).$tag;
                $offset = $position + strlen($tag);
            }
        }

        return $out.$this->escapeLittleText(substr($content, $offset));
    }

    private function escapeLittleText(string $text): string
    {
        return (string) preg_replace('/[\\\\|{}@\[\]()<>#*_~]/u', '\\\\$0', $text);
    }

    private function authorUrn(Integration $integration): string
    {
        return 'urn:li:person:'.$integration->internal_id;
    }

    /**
     * Registers the file with LinkedIn and uploads it, returning the media
     * with its `urn:li:image:…` / `urn:li:video:…` as the remote id that
     * post() then references. A video is also waited on until LinkedIn
     * reports it AVAILABLE: a post that references a video still
     * PROCESSING is refused, so publishing must not start before.
     */
    public function uploadMedia(Integration $integration, MediaDto $media): MediaDto
    {
        $token = (string) $integration->token;
        $owner = $this->authorUrn($integration);

        $urn = str_starts_with($media->mimeType, 'video/')
            ? $this->uploadVideo($token, $owner, $media)
            : $this->uploadImage($token, $owner, $media);

        return $media->withRemoteId($urn);
    }

    private function uploadImage(string $token, string $owner, MediaDto $media): string
    {
        $body = $this->api()->json(
            fn (): Response => $this->rest($token)->post(self::API_BASE.'/rest/images?action=initializeUpload', [
                'initializeUploadRequest' => ['owner' => $owner],
            ]),
            'registering an image upload',
        );

        $uploadUrl = $body['value']['uploadUrl'] ?? null;
        $image = $body['value']['image'] ?? null;

        if (! is_string($uploadUrl) || ! is_string($image) || $image === '') {
            throw new ProviderPermanentException('LinkedIn image upload registration did not include an upload url and image urn.');
        }

        $pin = $this->pinUploadHost($uploadUrl);

        $this->api()->response(
            fn (): Response => $this->uploadHttp()->withOptions($pin)->withToken($token)
                ->withBody(Utils::streamFor($this->fileStream($media)), $media->mimeType)
                ->put($uploadUrl),
            'uploading an image',
        );

        return $image;
    }

    /**
     * LinkedIn splits a video into the byte ranges IT chooses (4 MB parts),
     * each with its own upload url; finalizeUpload must then list every
     * part's ETag in the same order, or LinkedIn cannot assemble the file.
     */
    private function uploadVideo(string $token, string $owner, MediaDto $media): string
    {
        // initializeUpload is told the exact size, and LinkedIn cuts the
        // byte ranges from it: a wrong size means a video that never
        // assembles. A size that cannot be read is refused before the
        // upload is registered, not sent as 0.
        $size = $media->sizeBytes ?? (is_file($media->path) ? filesize($media->path) : false);

        if (! is_int($size) || $size <= 0) {
            throw new ProviderPermanentException('The video file could not be read for upload to LinkedIn.');
        }

        $body = $this->api()->json(
            fn (): Response => $this->rest($token)->post(self::API_BASE.'/rest/videos?action=initializeUpload', [
                'initializeUploadRequest' => [
                    'owner' => $owner,
                    'fileSizeBytes' => $size,
                    'uploadCaptions' => false,
                    'uploadThumbnail' => false,
                ],
            ]),
            'registering a video upload',
        );

        $instructions = $body['value']['uploadInstructions'] ?? null;
        $video = $body['value']['video'] ?? null;
        $uploadToken = $body['value']['uploadToken'] ?? '';

        if (! is_array($instructions) || $instructions === [] || ! is_string($video) || $video === '') {
            throw new ProviderPermanentException('LinkedIn video upload registration did not include upload instructions and a video urn.');
        }

        $stream = $this->fileStream($media);
        $etags = [];

        try {
            foreach ($instructions as $part) {
                $first = $part['firstByte'] ?? null;
                $last = $part['lastByte'] ?? null;
                $url = $part['uploadUrl'] ?? null;

                if (! is_int($first) || ! is_int($last) || $last < $first || ! is_string($url)) {
                    throw new ProviderPermanentException('LinkedIn video upload instructions were malformed.');
                }

                $pin = $this->pinUploadHost($url);
                fseek($stream, $first);
                $bytes = (string) fread($stream, $last - $first + 1);

                $response = $this->api()->response(
                    fn (): Response => $this->uploadHttp()->withOptions($pin)->withToken($token)
                        ->withBody($bytes, 'application/octet-stream')
                        ->put($url),
                    'uploading a video part',
                );

                $etags[] = $response->header('ETag');
            }
        } finally {
            fclose($stream);
        }

        $this->api()->response(
            fn (): Response => $this->rest($token)->post(self::API_BASE.'/rest/videos?action=finalizeUpload', [
                'finalizeUploadRequest' => [
                    'video' => $video,
                    'uploadToken' => is_string($uploadToken) ? $uploadToken : '',
                    'uploadedPartIds' => $etags,
                ],
            ]),
            'finalizing a video upload',
        );

        $this->awaitVideo($token, $video);

        return $video;
    }

    /**
     * Polls until the video is AVAILABLE, inside the publish job's budget
     * (config('services.linkedin.video_poll_*'), 10 × 3 s by default).
     * Still processing at the end is TRANSIENT, not permanent: the file is
     * fine and LinkedIn is just slow, so the publish is retried rather
     * than failed — and it is never published without its video.
     */
    private function awaitVideo(string $token, string $video): void
    {
        $attempts = max(1, (int) config('services.linkedin.video_poll_max_attempts', 10));
        $delay = max(0, (int) config('services.linkedin.video_poll_delay_seconds', 3));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $body = $this->api()->json(
                fn (): Response => $this->rest($token)->get(self::API_BASE.'/rest/videos/'.rawurlencode($video)),
                'checking video processing',
            );

            $status = $body['status'] ?? null;

            if ($status === 'AVAILABLE') {
                return;
            }

            if ($status === 'PROCESSING_FAILED') {
                throw new ProviderPermanentException('LinkedIn could not process the video.');
            }

            if ($attempt < $attempts && $delay > 0) {
                sleep($delay);
            }
        }

        throw new ProviderTransientException('LinkedIn is still processing the video.');
    }

    /**
     * Upload urls are hosts LINKEDIN'S RESPONSE named, not ones this app
     * configured, so — like Reddit's upload lease — they are validated and
     * DNS-pinned before this server sends a file (and a bearer token) there.
     *
     * @return array<string, mixed>
     */
    private function pinUploadHost(string $url): array
    {
        try {
            [, $pin] = SafeRemoteHost::assertSafeUrlPinned($url, ['https']);
        } catch (UnsafeRemoteHostException $e) {
            throw new ProviderPermanentException('LinkedIn media upload target is not a safe host: '.$e->getMessage());
        }

        return $pin;
    }

    /**
     * The `content` block of a post, or null for a text-only post. One
     * image or one video is `media`; two or more images are `multiImage`
     * (LinkedIn's minimum for it is 2). Alt text exists only for images.
     *
     * @param  array<int, MediaDto>  $media
     * @return array<string, mixed>|null
     */
    private function content(array $media): ?array
    {
        if ($media === []) {
            return null;
        }

        $items = [];

        foreach ($media as $item) {
            if ($item->remoteId === null || $item->remoteId === '') {
                throw new ProviderPermanentException('Media must be uploaded via uploadMedia() (SupportsMedia) before publishing to LinkedIn.');
            }

            $entry = ['id' => $item->remoteId];

            if (! str_starts_with($item->mimeType, 'video/') && $item->altText !== null && $item->altText !== '') {
                $entry['altText'] = $item->altText;
            }

            $items[] = $entry;
        }

        return count($items) === 1 ? ['media' => $items[0]] : ['multiImage' => ['images' => $items]];
    }

    /**
     * LinkedIn's delete is idempotent (a repeat answers 204), and a 404
     * means the post is already gone — deleted by the member on LinkedIn
     * itself — which is the outcome asked for, not a failure. Everything
     * else, an expired sign-in included, still fails as usual.
     */
    public function deletePost(Integration $integration, string $releaseId): void
    {
        $token = (string) $integration->token;
        $errors = new LinkedInErrors;

        $alreadyGone = new class($errors) implements ProviderErrorAdapter
        {
            public function __construct(private readonly LinkedInErrors $errors) {}

            public function failed(Response $response): bool
            {
                return $response->status() !== 404 && $this->errors->failed($response);
            }

            public function errorFor(Response $response, string $context, bool $auth): ProviderException
            {
                return $this->errors->errorFor($response, $context, $auth);
            }
        };

        (new ProviderCall($this->name(), $alreadyGone))->response(
            fn (): Response => $this->rest($token)
                ->withHeaders(['X-RestLi-Method' => 'DELETE'])
                ->delete(self::API_BASE.'/rest/posts/'.rawurlencode($releaseId)),
            'deleting the post',
        );
    }

    private function requireConfig(string $key): string
    {
        $value = config("services.linkedin.{$key}");

        if (! is_string($value) || $value === '') {
            throw new ProviderPermanentException("LinkedIn is not configured: missing services.linkedin.{$key}.");
        }

        return $value;
    }

    /**
     * Every call to the versioned REST API (`/rest/...`) must name the API
     * version it was written against. LinkedIn sunsets each monthly
     * version about a year after release, after which calls fail — hence
     * a config value the operator bumps (README), not a constant.
     */
    private function rest(string $token): PendingRequest
    {
        return $this->http()->withToken($token)->withHeaders([
            'LinkedIn-Version' => $this->requireConfig('api_version'),
            'X-Restli-Protocol-Version' => '2.0.0',
        ]);
    }

    private function api(): ProviderCall
    {
        return new ProviderCall($this->name(), new LinkedInErrors);
    }
}
