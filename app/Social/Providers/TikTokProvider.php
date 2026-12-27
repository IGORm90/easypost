<?php

namespace App\Social\Providers;

use App\Models\Integration;
use App\Social\Contracts\DeclaresPostSettings;
use App\Social\Contracts\ExclusiveAccount;
use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\SocialProviderInterface;
use App\Social\Contracts\SupportsOptions;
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
use App\Social\Exceptions\ProviderRateLimitException;
use App\Social\Exceptions\ProviderTransientException;
use App\Social\Exceptions\UnknownProviderOptionException;
use App\Support\Exceptions\UnsafeRemoteHostException;
use App\Support\SafeRemoteHost;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * TikTok adapter: Direct Post of one video to one creator account.
 * OAuth 2.0 authorization-code grant (Login Kit v2) against ONE app-level
 * client registered by the operator (config('services.tiktok')) with the
 * Content Posting API product. Not ManualTokenAuth / DeclaresAuthFields, so
 * the SPA goes straight to TikTok.
 *
 * Direct Post, not "upload to inbox": an inbox upload only drops a draft
 * the customer must finish inside TikTok, which is a worse product than
 * posting from TikTok itself. Direct Post is what makes EasyPost worth
 * using, and it is also the mode TikTok gates behind an audit — until the
 * app passes it, posts are private-only (config('services.tiktok.audited'),
 * GLOSSARY: «Приватный режим сети»).
 *
 * SupportsRefresh: the access token lives hours and the refresh token
 * ROTATES — every refresh returns a new one and invalidates the old —
 * so the new pair is always handed back and persisted whole.
 *
 * "Released" means TikTok accepted the video, not that it finished
 * processing it (docs/adr/0005-tiktok-release-is-acceptance.md).
 */
class TikTokProvider implements DeclaresPostSettings, ExclusiveAccount, ReportsConfiguration, SocialProviderInterface, SupportsOptions, SupportsRefresh
{
    use BoundsHttpTimeouts, ReadsMediaFiles;

    private const string AUTHORIZE_URL = 'https://www.tiktok.com/v2/auth/authorize/';

    private const string TOKEN_URL = 'https://open.tiktokapis.com/v2/oauth/token/';

    private const string USERINFO_URL = 'https://open.tiktokapis.com/v2/user/info/';

    private const string API_BASE = 'https://open.tiktokapis.com/v2/post/publish';

    /**
     * Every privacy level this adapter knows how to label and send, in the
     * order TikTok's own composer lists them. A level TikTok adds later is
     * not offered until it is added here with its label.
     */
    private const array PRIVACY_LEVELS = ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR', 'SELF_ONLY'];

    /**
     * What a customer is told for each `fail_reason` TikTok documents. A
     * reason missing from here is still a failure, just without a sentence.
     */
    private const array FAILURE_DETAILS = [
        'auth_removed' => 'the access to this TikTok account was removed. Reconnect the channel.',
        'internal' => 'TikTok had a problem on its side.',
        'duration_check_failed' => 'its length is outside what this TikTok account may post.',
        'file_format_check_failed' => 'the file format is not supported. Use MP4 with H.264.',
        'frame_rate_check_failed' => 'the frame rate must be between 23 and 60 fps.',
        'spam_risk' => 'TikTok flagged it as risky.',
        'spam_risk_text' => 'TikTok flagged it as risky.',
        'spam_risk_too_many_posts' => 'this TikTok account has reached its limit of posts made through apps for today.',
        'spam_risk_user_banned_from_posting' => 'this TikTok account is banned from posting.',
    ];

    /**
     * Comma-separated, and deliberately only these two. `user.info.profile`
     * would add the @username, but every scope has to appear in the demo
     * video of TikTok's app review, and this channel does not need it.
     */
    private const string SCOPES = 'user.info.basic,video.publish';

    public function identifier(): string
    {
        return 'tiktok';
    }

    public function name(): string
    {
        return 'TikTok';
    }

    /**
     * - 2200 characters: TikTok's caption limit. TikTok counts UTF-16 code
     *   units while the editor counts code points, so an emoji outside the
     *   BMP is one to the editor and two to TikTok; post() refuses an
     *   over-long caption itself, before any request goes out.
     * - One mp4 video, required: TikTok has no text-only posts and no
     *   threads. Photo carousels need a verified, non-redirecting media URL
     *   prefix and are not offered yet.
     * - 256 MB: TikTok takes 4 GB, but the upload runs inside the 90 s
     *   publish job. A placeholder until a Sandbox run measures what fits.
     */
    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            maxCharacters: 2200,
            maxImages: 0,
            maxVideos: 1,
            supportsThreads: false,
            supportsScheduling: false,
            allowedMimeTypes: ['video/mp4'],
            maxFileSizeBytes: 256_000_000,
            allowsMixedMedia: false,
            maxThreadLength: 1,
            supportedMarks: [],
            requiresMedia: true,
        );
    }

    public function isConfigured(): bool
    {
        foreach (['client_key', 'client_secret'] as $key) {
            $value = config("services.tiktok.{$key}");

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
            'client_key' => $this->requireConfig('client_key'),
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return new AuthUrlDto(url: self::AUTHORIZE_URL.'?'.$query);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function authenticate(array $params, string $redirectUri): AuthResultDto
    {
        // The customer pressed "Cancel" on TikTok's consent screen: TikTok
        // redirects back with `error` and no code.
        if (is_string($params['error'] ?? null) && $params['error'] !== '') {
            throw new ProviderAuthException('TikTok sign-in was cancelled or refused.');
        }

        $code = $params['code'] ?? null;

        if (! is_string($code) || $code === '') {
            throw new ProviderAuthException('TikTok did not return an authorization code.');
        }

        $body = $this->api()->json(
            fn (): Response => $this->http()->asForm()->post(self::TOKEN_URL, [
                'client_key' => $this->requireConfig('client_key'),
                'client_secret' => $this->requireConfig('client_secret'),
                'code' => $code,
                'grant_type' => 'authorization_code',
                'redirect_uri' => $redirectUri,
            ]),
            'exchanging the authorization code',
            auth: true,
        );

        $tokens = $this->tokensFrom($body);

        // TikTok lets the customer untick individual scopes on its consent
        // screen. A channel without video.publish would be created, shown as
        // connected, and then fail every post, so it is refused here, where
        // the customer is still looking at the connect button.
        if (! in_array('video.publish', $this->grantedScopes($body), true)) {
            throw new ProviderAuthException('TikTok did not grant the video.publish permission. Connect again and leave "Post content to your TikTok account" ticked.');
        }

        $openId = $body['open_id'] ?? null;

        if (! is_string($openId) || $openId === '') {
            throw new ProviderAuthException('TikTok did not return a creator id.');
        }

        $me = $this->api()->json(
            fn (): Response => $this->http()->withToken($tokens['access'])->get(self::USERINFO_URL, [
                'fields' => 'open_id,display_name,avatar_url',
            ]),
            'fetching the creator profile',
            auth: true,
        );

        $displayName = $me['data']['user']['display_name'] ?? null;
        $avatar = $me['data']['user']['avatar_url'] ?? null;

        return new AuthResultDto(
            internalId: $openId,
            name: is_string($displayName) && $displayName !== '' ? $displayName : 'TikTok creator',
            token: $tokens['access'],
            refreshToken: $tokens['refresh'],
            expiresAt: $tokens['expiresAt'],
            picture: is_string($avatar) && $avatar !== '' ? $avatar : null,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{access: string, refresh: string|null, expiresAt: CarbonImmutable|null}
     */
    private function tokensFrom(array $body): array
    {
        $access = $body['access_token'] ?? null;
        $refresh = $body['refresh_token'] ?? null;
        $expiresIn = $body['expires_in'] ?? null;

        if (! is_string($access) || $access === '') {
            throw new ProviderAuthException('TikTok did not return an access token.');
        }

        return [
            'access' => $access,
            'refresh' => is_string($refresh) && $refresh !== '' ? $refresh : null,
            'expiresAt' => is_int($expiresIn) || is_float($expiresIn) ? CarbonImmutable::now()->addSeconds((int) $expiresIn) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<string>
     */
    private function grantedScopes(array $body): array
    {
        $scope = $body['scope'] ?? null;

        return is_string($scope) ? array_values(array_filter(array_map('trim', explode(',', $scope)))) : [];
    }

    /**
     * The refresh token rotates: the one sent here is dead the moment this
     * succeeds, and the answer carries its replacement, which is returned
     * so TokenRefreshService persists both halves together under its
     * per-channel lock. A channel with no refresh token cannot be renewed
     * at all, so that is a reconnect problem, decided without a request.
     */
    public function refresh(Integration $i): AuthResultDto
    {
        $refreshToken = (string) $i->refresh_token;

        if ($refreshToken === '') {
            throw new ProviderAuthException('This TikTok channel has no refresh token and has to be reconnected.');
        }

        $body = $this->api()->json(
            fn (): Response => $this->http()->asForm()->post(self::TOKEN_URL, [
                'client_key' => $this->requireConfig('client_key'),
                'client_secret' => $this->requireConfig('client_secret'),
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
            ]),
            'refreshing the access token',
            auth: true,
        );

        $tokens = $this->tokensFrom($body);

        return new AuthResultDto(
            internalId: (string) $i->internal_id,
            name: (string) $i->name,
            token: $tokens['access'],
            refreshToken: $tokens['refresh'],
            expiresAt: $tokens['expiresAt'],
        );
    }

    /**
     * What TikTok's posting guidelines make the customer decide, per post:
     * who may see the video (no default), which interactions are allowed
     * (all off until switched on), the commercial-content disclosure, and
     * the confirmation of TikTok's terms before anything is sent.
     *
     * Per-field rules cannot say "a disclosure needs at least one of its two
     * boxes" or "branded content cannot be private" — the validator sees one
     * field at a time — so those two are checked in post() (settingsFor()).
     *
     * @return list<array{key: string, type: 'text'|'textarea'|'select'|'toggle', required: bool, rules: list<string>, option?: string, dependsOn?: string}>
     */
    public function postSettings(): array
    {
        $toggle = function (string $key, bool $required = false, string $rule = 'boolean', ?string $dependsOn = null): array {
            $field = ['key' => $key, 'type' => 'toggle', 'required' => $required, 'rules' => [$rule]];

            // A box that only exists while another switch is on: the editor
            // shows it then, and switches it back off with its parent.
            return $dependsOn === null ? $field : [...$field, 'dependsOn' => $dependsOn];
        };

        return [
            [
                'key' => 'privacy_level',
                'type' => 'select',
                'required' => true,
                'option' => 'privacy_levels',
                'rules' => ['string', 'in:'.implode(',', $this->offeredPrivacyLevels())],
            ],
            $toggle('allow_comment'),
            $toggle('allow_duet'),
            $toggle('allow_stitch'),
            $toggle('commercial_disclosure'),
            $toggle('brand_organic', dependsOn: 'commercial_disclosure'),
            $toggle('brand_content', dependsOn: 'commercial_disclosure'),
            $toggle('consent', required: true, rule: 'accepted'),
        ];
    }

    /**
     * @param  array<string, string>  $context
     * @return array<int, array{value: string, label: string}>
     */
    public function options(Integration $integration, string $option, array $context = []): array
    {
        if ($option !== 'privacy_levels') {
            throw UnknownProviderOptionException::forOption($this->identifier(), $option);
        }

        $offered = $this->offeredPrivacyLevels();

        $levels = array_values(array_filter(
            $this->creatorPrivacyLevels((string) $integration->token),
            fn (string $level): bool => in_array($level, $offered, true),
        ));

        return array_map(
            fn (string $level): array => ['value' => $level, 'label' => (string) trans("providers.privacy_levels.{$level}")],
            $levels,
        );
    }

    /**
     * Nothing here is picked once per channel: the one list this provider
     * has (privacy levels) is a per-post choice, declared in postSettings().
     *
     * @return array<string, string>
     */
    public function settingOptions(): array
    {
        return [];
    }

    /**
     * Until TikTok has audited the app it accepts only private posts
     * (GLOSSARY: «Приватный режим сети»), so that is all that is offered —
     * in the editor, in validation and again in post().
     *
     * @return list<string>
     */
    private function offeredPrivacyLevels(): array
    {
        return config('services.tiktok.audited') === true ? self::PRIVACY_LEVELS : ['SELF_ONLY'];
    }

    /**
     * The order is the safety argument, so it is spelled out:
     *
     *  1. everything that can be refused without TikTok is refused first;
     *  2. the creator is asked again, right before the post (the customer's
     *     privacy choice may be days old). Failing here is retryable —
     *     nothing has been started;
     *  3. the init, then the upload. From the moment the init request is
     *     SENT, TikTok may have accepted it and there is no idempotency key,
     *     so a retryable failure here must never reach the pipeline: it
     *     would run the whole post again and publish it twice;
     *  4. the status poll, which can only end the post well, or by TikTok's
     *     explicit FAILED (awaitPublish()).
     *
     * @param  array<int, PostPayloadDto>  $chain
     * @return array<int, PostResultDto>
     */
    public function post(Integration $integration, array $chain): array
    {
        if (count($chain) !== 1) {
            throw new ProviderPermanentException('TikTok publishes exactly one video per channel; threads are not supported.');
        }

        $payload = $chain[0];

        if ($payload->replyToReleaseId !== null) {
            throw new ProviderPermanentException('TikTok cannot continue an earlier post; threads are not supported.');
        }

        $startedAt = CarbonImmutable::now();

        $media = $this->video($payload);
        $size = $this->sizeOf($media);
        $settings = $this->settingsFor($payload);
        $this->assertCaptionFits($payload->content);

        $token = (string) $integration->token;

        $this->assertCreatorStillOffers($token, $settings['privacy_level']);

        $chunk = $this->chunkSize($size);

        ['publish_id' => $publishId, 'upload_url' => $uploadUrl] = $this->startUpload($token, $payload->content, $settings, $size, $chunk);

        $this->uploadFile($media, $uploadUrl, $size, $chunk);

        $this->awaitPublish($token, $publishId, $startedAt);

        return [new PostResultDto(releaseId: $publishId, releaseUrl: null)];
    }

    private function video(PostPayloadDto $payload): MediaDto
    {
        if (count($payload->media) !== 1) {
            throw new ProviderPermanentException('A TikTok post needs exactly one video.');
        }

        $media = $payload->media[0];

        if ($media->mimeType !== 'video/mp4') {
            throw new ProviderPermanentException('TikTok posts take an mp4 video; this file is '.$media->mimeType.'.');
        }

        return $media;
    }

    /**
     * Sent to TikTok in the init, so a wrong size is a video that never
     * assembles: an unreadable or empty file is refused before the upload
     * is started, never sent as 0.
     */
    private function sizeOf(MediaDto $media): int
    {
        $size = $media->sizeBytes ?? (is_file($media->path) ? filesize($media->path) : false);

        if (! is_int($size) || $size <= 0) {
            throw new ProviderPermanentException('The video file could not be read for upload to TikTok.');
        }

        return $size;
    }

    /**
     * The controls TikTok's guidelines make the customer decide: nothing is
     * defaulted here, because a default would be the "settings the user did
     * not pick" the guidelines forbid. The editor enforces the same rules
     * (DeclaresPostSettings), so reaching a refusal here means a post saved
     * before the rules, or a client that skipped them.
     *
     * @return array{privacy_level: string, allow_comment: bool, allow_duet: bool, allow_stitch: bool, brand_organic: bool, brand_content: bool}
     */
    private function settingsFor(PostPayloadDto $payload): array
    {
        $settings = $payload->settings;
        $privacy = $settings['privacy_level'] ?? null;

        if (! is_string($privacy) || $privacy === '') {
            throw new ProviderPermanentException('A TikTok post needs a privacy level chosen by the customer.');
        }

        if (! $this->isOn($settings['consent'] ?? false)) {
            throw new ProviderPermanentException('A TikTok post needs the customer\'s confirmation of TikTok\'s music usage and posting terms.');
        }

        // Until TikTok has audited the app it accepts only private posts
        // (GLOSSARY: «Приватный режим сети»). Saying so here is the same
        // sentence the editor shows; sending it would only fetch a bare
        // 403 from TikTok after the file went up.
        if ($privacy !== 'SELF_ONLY' && config('services.tiktok.audited') !== true) {
            throw new ProviderPermanentException('TikTok only accepts private ("only me") posts from EasyPost until TikTok has audited the app.');
        }

        // The two boxes sit behind the disclosure toggle: a tick left in them
        // after the toggle was switched off must not label the post.
        $disclosed = $this->isOn($settings['commercial_disclosure'] ?? false);
        $organic = $disclosed && $this->isOn($settings['brand_organic'] ?? false);
        $branded = $disclosed && $this->isOn($settings['brand_content'] ?? false);

        // The two rules between controls that a one-field validator cannot
        // state (TikTok's guidelines): a disclosure must say what it
        // discloses, and a paid partnership cannot be private.
        if ($disclosed && ! $organic && ! $branded) {
            throw new ProviderPermanentException('The commercial-content disclosure is on but names neither "Your brand" nor "Branded content".');
        }

        if ($branded && $privacy === 'SELF_ONLY') {
            throw new ProviderPermanentException('Branded content cannot be private: choose who may see the video, or take the branded-content label off.');
        }

        return [
            'privacy_level' => $privacy,
            'allow_comment' => $this->isOn($settings['allow_comment'] ?? false),
            'allow_duet' => $this->isOn($settings['allow_duet'] ?? false),
            'allow_stitch' => $this->isOn($settings['allow_stitch'] ?? false),
            'brand_organic' => $organic,
            'brand_content' => $branded,
        ];
    }

    /**
     * A switch as PostValidationService reads it. Its `boolean` and
     * `accepted` rules pass true, 1, "1" and "on", so a post carrying any
     * of them is valid, and reading only `=== true` here would turn a
     * disclosed post into an undisclosed one — the one direction TikTok's
     * rules punish. Anything FILTER_VALIDATE_BOOLEAN does not call true is
     * off.
     */
    private function isOn(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * TikTok counts a caption in UTF-16 code units, the editor in code
     * points, so an emoji outside the BMP is one to the editor and two to
     * TikTok. Refused here, before any request, rather than as a 400 from
     * TikTok after the file has been sent.
     */
    private function assertCaptionFits(string $caption): void
    {
        $units = intdiv(strlen(mb_convert_encoding($caption, 'UTF-16LE', 'UTF-8')), 2);
        $max = $this->capabilities()->maxCharacters;

        if ($units > $max) {
            throw new ProviderPermanentException("The caption is {$units} characters by TikTok's count (an emoji counts as two), over TikTok's limit of {$max}.");
        }
    }

    /**
     * The customer chose the privacy level when composing, possibly days
     * ago, from what the account offered then. If the account no longer
     * offers it (it went from public to private), posting would publish with
     * a setting the customer did not pick under today's rules, and quietly
     * substituting another level would be worse. Refused for a person to
     * look at. The lookup itself may be retried: nothing has started.
     */
    private function assertCreatorStillOffers(string $token, string $privacy): void
    {
        if (! in_array($privacy, $this->creatorPrivacyLevels($token), true)) {
            throw new ProviderPermanentException("TikTok no longer offers the privacy level {$privacy} for this account. Open the post and choose the privacy level again.");
        }
    }

    /**
     * The privacy levels this creator's account offers right now, as TikTok
     * lists them. Creator info is rate-limited (20 a minute per token) and
     * TikTok's guidelines want it fetched whenever the posting form is
     * rendered, which is why the editor asks through options() and post()
     * asks again before it sends anything.
     *
     * @return list<string>
     */
    private function creatorPrivacyLevels(string $token): array
    {
        $body = $this->api()->json(
            fn (): Response => $this->http()->withToken($token)->post(self::API_BASE.'/creator_info/query/'),
            'checking the creator',
        );

        $levels = $body['data']['privacy_level_options'] ?? [];

        return is_array($levels) ? array_values(array_filter($levels, 'is_string')) : [];
    }

    /**
     * @param  array{privacy_level: string, allow_comment: bool, allow_duet: bool, allow_stitch: bool, brand_organic: bool, brand_content: bool}  $settings
     * @return array{publish_id: string, upload_url: string}
     */
    private function startUpload(string $token, string $caption, array $settings, int $size, int $chunk): array
    {
        try {
            $init = $this->api()->json(
                fn (): Response => $this->http()->withToken($token)->post(self::API_BASE.'/video/init/', [
                    'post_info' => [
                        'privacy_level' => $settings['privacy_level'],
                        'title' => $caption,
                        // The customer opts IN to an interaction; TikTok's flags opt OUT.
                        'disable_comment' => ! $settings['allow_comment'],
                        'disable_duet' => ! $settings['allow_duet'],
                        'disable_stitch' => ! $settings['allow_stitch'],
                        'brand_content_toggle' => $settings['brand_content'],
                        'brand_organic_toggle' => $settings['brand_organic'],
                    ],
                    'source_info' => [
                        'source' => 'FILE_UPLOAD',
                        'video_size' => $size,
                        'chunk_size' => $chunk,
                        'total_chunk_count' => intdiv($size, $chunk),
                    ],
                ]),
                'starting the upload',
            );
        } catch (ProviderTransientException) {
            // Not retryable, and not "TikTok is down": the request may have
            // got through. See post().
            throw new ProviderPermanentException('TikTok did not confirm that the upload was started. It may have been, so it is not tried again automatically: check your TikTok account before posting this again.');
        }

        $publishId = $init['data']['publish_id'] ?? null;
        $url = $init['data']['upload_url'] ?? null;

        if (! is_string($publishId) || $publishId === '' || ! is_string($url) || $url === '') {
            throw new ProviderPermanentException('TikTok started the upload but did not return a publish id and an upload url.');
        }

        return ['publish_id' => $publishId, 'upload_url' => $url];
    }

    /**
     * Whole file in chunks of $chunk bytes; the last chunk takes the
     * remainder, so none is smaller than TikTok's minimum.
     *
     * The upload url is a host TIKTOK'S RESPONSE named, not one this app
     * configured, so — like LinkedIn's — it is validated and DNS-pinned
     * before this server sends a customer's video there. The access token
     * is deliberately NOT sent: the url carries its own credentials.
     *
     * A failure here is not retried by the pipeline either: if the last
     * chunk reached TikTok and only its answer was lost, TikTok publishes
     * the video, and a second run would publish it again.
     */
    private function uploadFile(MediaDto $media, string $uploadUrl, int $size, int $chunk): void
    {
        try {
            [, $pin] = SafeRemoteHost::assertSafeUrlPinned($uploadUrl, ['https']);
        } catch (UnsafeRemoteHostException $e) {
            throw new ProviderPermanentException('TikTok upload target is not a safe host: '.$e->getMessage());
        }

        $count = intdiv($size, $chunk);
        $stream = $this->fileStream($media);

        try {
            for ($index = 0; $index < $count; $index++) {
                $first = $index * $chunk;
                $last = $index === $count - 1 ? $size - 1 : $first + $chunk - 1;
                fseek($stream, $first);
                $bytes = (string) fread($stream, $last - $first + 1);

                $this->api()->response(
                    fn (): Response => $this->uploadHttp()->withOptions($pin)
                        ->withHeaders(['Content-Range' => "bytes {$first}-{$last}/{$size}"])
                        ->withBody($bytes, $media->mimeType)
                        ->put($uploadUrl),
                    'uploading the video',
                );
            }
        } catch (ProviderTransientException|ProviderRateLimitException) {
            throw new ProviderPermanentException('The video upload to TikTok was interrupted. It may have reached TikTok, so it is not tried again automatically: check your TikTok account before posting this again.');
        } finally {
            fclose($stream);
        }
    }

    private function chunkSize(int $size): int
    {
        $configured = (int) config('services.tiktok.chunk_size_bytes', 10_000_000);

        return max(1, min($size, $configured));
    }

    /**
     * Polls TikTok's status inside the publish job's budget
     * (config('services.tiktok.status_poll_*'), 12 × 5 s by default, and
     * never past `publish_budget_seconds` since post() began).
     *
     * Only two answers end the post badly: FAILED, which means nothing was
     * published, so failing the post is honest. Everything else ends it
     * well, INCLUDING running out of attempts while TikTok is still
     * processing, and INCLUDING a status endpoint that errors: by now the
     * file is with TikTok, and raising anything retryable here would send
     * the post back through the pipeline to be initialised, uploaded and
     * published a second time. That trade — a late TikTok-side rejection
     * goes unseen, a double publish never happens — is
     * docs/adr/0005-tiktok-release-is-acceptance.md.
     */
    private function awaitPublish(string $token, string $publishId, CarbonImmutable $startedAt): void
    {
        $attempts = max(1, (int) config('services.tiktok.status_poll_max_attempts', 12));
        $delay = max(0, (int) config('services.tiktok.status_poll_delay_seconds', 5));
        $deadline = $startedAt->addSeconds(max(1, (int) config('services.tiktok.publish_budget_seconds', 75)));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $data = $this->fetchStatus($token, $publishId);

            if (($data['status'] ?? null) === 'PUBLISH_COMPLETE') {
                return;
            }

            if (($data['status'] ?? null) === 'FAILED') {
                throw $this->failureFor(is_string($data['fail_reason'] ?? null) ? $data['fail_reason'] : 'unknown');
            }

            // The first look above is always taken. After it, the wait is
            // bounded by what the upload left of the publish job's time: a
            // job killed at 90 s is run again, and running this post again
            // would start a second upload of a video TikTok already has.
            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                return;
            }

            if ($attempt < $attempts && $delay > 0) {
                sleep($delay);
            }
        }
    }

    /**
     * @return array<string, mixed> TikTok's `data`, or [] when the check itself failed — see awaitPublish()
     */
    private function fetchStatus(string $token, string $publishId): array
    {
        try {
            $body = $this->api()->json(
                fn (): Response => $this->http()->withToken($token)->post(self::API_BASE.'/status/fetch/', ['publish_id' => $publishId]),
                'checking the publish status',
            );
        } catch (ProviderException) {
            return [];
        }

        $data = $body['data'] ?? [];

        /** @var array<string, mixed> */
        return is_array($data) ? $data : [];
    }

    /**
     * TikTok's `fail_reason` is the only account of why a post that was
     * accepted still did not appear. `internal` is TikTok's own outage and
     * nothing was published, so only that one may be retried.
     */
    private function failureFor(string $reason): ProviderException
    {
        $detail = self::FAILURE_DETAILS[$reason] ?? null;
        $message = "TikTok could not publish the video ({$reason})".($detail === null ? '.' : ": {$detail}");

        return match ($reason) {
            'auth_removed' => new ProviderAuthException($message),
            'internal' => new ProviderTransientException($message),
            default => new ProviderPermanentException($message),
        };
    }

    private function api(): ProviderCall
    {
        return new ProviderCall($this->name(), new TikTokErrors);
    }

    private function requireConfig(string $key): string
    {
        $value = config("services.tiktok.{$key}");

        if (! is_string($value) || $value === '') {
            throw new ProviderPermanentException("TikTok is not configured: missing services.tiktok.{$key}.");
        }

        return $value;
    }
}
