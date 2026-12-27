<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * This app's OWN operational alert channel (Laravel's 'slack' log
     * driver, config/logging.php) — not a publishing channel. There is
     * no publishing counterpart any more: the provider that let end
     * users connect their own workspace was removed along with the
     * Mastodon and Discord ones.
     */
    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * Block 5's eight networks. Every one of them is a standard OAuth 2.0
     * client credential pair, registered per deployment — see README.md
     * for how to obtain each. The redirect URI is the same for all of
     * them (`services.integrations_redirect_url`): the SPA receives the
     * provider's redirect and posts the code back, so a provider never
     * needs a URL of its own.
     *
     * Machine identifiers, not brand names: X is 'twitter' and Threads is
     * 'meta-threads' because the guard in
     * tests/Unit/Architecture/ProviderIsolationTest.php matches a
     * provider's name as a substring of any quoted string, and 'x' /
     * 'threads' collide with vocabulary this app already owns. The names
     * users see come from each provider's name().
     */
    'twitter' => [
        'client_id' => env('TWITTER_CLIENT_ID'),
        'client_secret' => env('TWITTER_CLIENT_SECRET'),
    ],

    'linkedin' => [
        'client_id' => env('LINKEDIN_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
        /*
         * Sent as the `LinkedIn-Version` header (YYYYMM) on every /rest
         * call. LinkedIn retires each version about a year after release,
         * after which calls fail — bump it yearly (README).
         */
        // `?:`, not env()'s default: a `LINKEDIN_API_VERSION=` line left
        // empty in .env would otherwise read as '' and fail every call.
        'api_version' => env('LINKEDIN_API_VERSION') ?: '202611',
        /*
         * Waiting for an uploaded video to become AVAILABLE happens inside
         * the publish job, so attempts × delay must stay well inside the
         * 90s Horizon publish timeout together with the upload itself.
         */
        'video_poll_max_attempts' => (int) env('LINKEDIN_VIDEO_POLL_MAX_ATTEMPTS', 10),
        'video_poll_delay_seconds' => (int) env('LINKEDIN_VIDEO_POLL_DELAY_SECONDS', 3),
    ],

    'tiktok' => [
        // TikTok calls the app's id a `client_key`; it is not `client_id`.
        'client_key' => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        /*
         * Whether TikTok has audited this app's Content Posting API access.
         * Until it has, TikTok accepts only private posts (privacy
         * `SELF_ONLY`) from private accounts, so the editor offers nothing
         * else (GLOSSARY: «Приватный режим сети»). Flip it only after TikTok
         * confirms the audit — a wrong `true` just turns every post into a
         * refusal at publish time.
         */
        'audited' => (bool) env('TIKTOK_AUDITED', false),
        /*
         * The upload and the wait for TikTok's verdict happen inside the
         * 90s Horizon publish timeout, so chunks × upload time plus
         * attempts × delay must stay well inside it. Chunks are 5-64 MB
         * for TikTok; the last one absorbs the remainder.
         */
        'chunk_size_bytes' => (int) env('TIKTOK_CHUNK_SIZE_BYTES', 10_000_000),
        'status_poll_max_attempts' => (int) env('TIKTOK_STATUS_POLL_MAX_ATTEMPTS', 12),
        'status_poll_delay_seconds' => (int) env('TIKTOK_STATUS_POLL_DELAY_SECONDS', 5),
        /*
         * How long after post() began the wait for TikTok's verdict may
         * continue. Under the 90s Horizon publish timeout on purpose: a job
         * killed at the timeout is run again, and a second run would start a
         * second upload of a video TikTok already has.
         */
        'publish_budget_seconds' => (int) env('TIKTOK_PUBLISH_BUDGET_SECONDS', 75),
    ],

    'reddit' => [
        'client_id' => env('REDDIT_CLIENT_ID'),
        'client_secret' => env('REDDIT_CLIENT_SECRET'),
        /*
         * Reddit blocks on User-Agent harder than on request rate, and a
         * generic or absent one is refused outright. It must identify the
         * app and a contact account, e.g.
         * 'easypost/1.0 by /u/your-account'.
         */
        'user_agent' => env('REDDIT_USER_AGENT'),
    ],

    /*
     * Settings shared by the Meta providers. One block on purpose: PHP keeps
     * only the last of two identical keys in an array literal, so a second
     * 'meta' entry would silently drop the first (ServicesConfigTest).
     *
     * `graph_version` is the Graph API version shared by Facebook Page and
     * Instagram (Threads is versioned independently). Meta removes old
     * versions on a schedule, so it is env-driven.
     *
     * The container_poll_* pair tunes InstagramProvider/ThreadsProvider's
     * container-poll loop
     * (App\Social\Providers\PublishesViaMetaContainers::awaitContainer()),
     * not per-network credentials. Left at Laravel config defaults here
     * rather than env vars — the production values are chosen to fit
     * comfortably inside the 90s Horizon publish timeout (see
     * BoundsHttpTimeouts) even for a slow-transcoding video, and only a
     * test needs to shrink them (to avoid a real 27s sleep asserting the
     * "never finishes" case).
     */
    'meta' => [
        'graph_version' => env('META_GRAPH_VERSION', 'v26.0'),
        'container_poll_max_attempts' => 10,
        'container_poll_delay_seconds' => 3,
    ],

    /*
     * Facebook Page, Instagram and Threads are configured separately: a
     * deployment may hold review approval for one and not the others, and
     * sharing one env pair would make that indistinguishable from a
     * misconfiguration. `instagram` takes the Meta app's own id and secret
     * (Unified Login, docs/adr/0003): the same values as `facebook_page`
     * when both networks live in one app, but its own keys so each can move
     * to a different app independently.
     */
    'facebook_page' => [
        'client_id' => env('FACEBOOK_PAGE_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_PAGE_CLIENT_SECRET'),
        // Facebook Login for Business configuration id. When set, the login
        // dialog uses it instead of a scope list.
        'login_config_id' => env('FACEBOOK_PAGE_LOGIN_CONFIG_ID'),
    ],

    'instagram' => [
        'client_id' => env('INSTAGRAM_CLIENT_ID'),
        'client_secret' => env('INSTAGRAM_CLIENT_SECRET'),
        // Facebook Login for Business configuration id of the Instagram
        // configuration (permissions and token expiry live there). Required:
        // the Unified Login dialog has no scope list to fall back on.
        'login_config_id' => env('INSTAGRAM_LOGIN_CONFIG_ID'),
    ],

    'meta_threads' => [
        'client_id' => env('META_THREADS_CLIENT_ID'),
        'client_secret' => env('META_THREADS_CLIENT_SECRET'),
        // Documented hosts are threads.com / graph.threads.com. The
        // pre-rename threads.net pair still resolves, so a live problem
        // with the new hosts is rolled back through env, without a release.
        'authorize_host' => env('META_THREADS_AUTHORIZE_HOST', 'threads.com'),
        'graph_host' => env('META_THREADS_GRAPH_HOST', 'graph.threads.com'),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URI'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // Generic OpenID Connect. laravel/socialite has no built-in generic
    // OIDC driver, so this is consumed by the custom one registered in
    // AppServiceProvider (App\Services\Auth\Socialite\OidcProvider) —
    // points at whatever OIDC-compliant identity provider the deployment
    // configures (Okta, Keycloak, Azure AD, ...).
    'oidc' => [
        'client_id' => env('OIDC_CLIENT_ID'),
        'client_secret' => env('OIDC_CLIENT_SECRET'),
        'redirect' => env('OIDC_REDIRECT_URI'),
        'base_url' => env('OIDC_BASE_URL'),
    ],

    // Where SocialAuthController::callback() sends the browser after a
    // successful OAuth login. Deliberately read from config (never from a
    // request parameter) so the callback can't be turned into an open
    // redirect by an attacker-supplied `?redirect=` value.
    'oauth_spa_redirect_url' => env('OAUTH_SPA_REDIRECT_URL', env('APP_URL', 'http://localhost')),

    // The SPA page that receives a provider's OAuth redirect when
    // connecting a channel (Task 13), passed as `redirect_uri` to
    // SocialProviderInterface::generateAuthUrl()/authenticate(). That page
    // reads `code`/`state` (or whatever the provider appended) from its
    // own URL and POSTs them to
    // `/api/integrations/{provider}/callback` — this backend never
    // receives the provider's redirect directly, so (unlike
    // oauth_spa_redirect_url above) there is no open-redirect concern
    // here: this URL is never used in an HTTP redirect response, only
    // handed to the provider as the target for ITS redirect.
    'integrations_redirect_url' => env(
        'INTEGRATIONS_REDIRECT_URL',
        rtrim(env('OAUTH_SPA_REDIRECT_URL', env('APP_URL', 'http://localhost')), '/').'/integrations/callback'
    ),

];
