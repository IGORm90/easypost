<?php

use App\Models\Integration;
use App\Services\Posts\PostValidationService;
use App\Social\Contracts\DeclaresPostSettings;
use App\Social\Contracts\SupportsOptions;
use App\Social\Dto\MediaDto;
use App\Social\Dto\PostPayloadDto;
use App\Social\Exceptions\ProviderPermanentException;
use App\Social\Exceptions\UnknownProviderOptionException;
use App\Social\ProviderRegistry;
use App\Social\Providers\TikTokProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * What a TikTok post must carry, and what the editor may offer for it.
 *
 * TikTok's posting guidelines decide most of this: the privacy level has NO
 * default and may only be one the account offers, every interaction is off
 * until the customer turns it on, the commercial-content disclosure is off
 * until switched on, and the customer must explicitly confirm TikTok's terms
 * before anything is sent. The editor renders what the provider declares
 * (DeclaresPostSettings), SupportsOptions supplies the privacy list the
 * account offers right now, and PostValidationService is the one judge —
 * scheduling and publishing reach the same verdict.
 */

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.tiktok.client_key' => 'tt-client-key',
        'services.tiktok.client_secret' => 'tt-client-secret',
        'services.tiktok.audited' => false,
    ]);
});

function tikTokSettingsProvider(): TikTokProvider
{
    $provider = app(ProviderRegistry::class)->get('tiktok');

    assert($provider instanceof TikTokProvider);

    return $provider;
}

/** Not persisted and not factory-made: validation needs no database. */
function tikTokChannel(): Integration
{
    return (new Integration)->forceFill([
        'organization_id' => (string) Str::ulid(),
        'provider_identifier' => 'tiktok',
        'internal_id' => 'open-id-1',
        'name' => 'Maria Creator',
        'token' => 'act.old',
        'refresh_token' => 'rft.old',
        'settings' => [],
    ]);
}

/**
 * @param  array<string, mixed>  $settings
 * @return list<string> the codes of the post-setting errors only: the video itself is not what these tests are about
 */
function tikTokSettingErrors(array $settings): array
{
    $chain = [new PostPayloadDto(
        content: 'caption',
        media: [new MediaDto(path: '/tmp/x.mp4', mimeType: 'video/mp4', sizeBytes: 1000)],
        settings: $settings,
    )];

    return collect(app(PostValidationService::class)->validate(tikTokChannel(), $chain))
        ->filter(fn (array $error) => str_starts_with($error['code'], 'post_setting_'))
        ->map(fn (array $error) => $error['code'].':'.$error['limit'])
        ->values()
        ->all();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tikTokValidSettings(array $overrides = []): array
{
    return array_merge(['privacy_level' => 'SELF_ONLY', 'consent' => true], $overrides);
}

// --- the declaration -------------------------------------------------------

it('declares the controls TikTok requires, in the order the customer meets them', function () {
    $provider = tikTokSettingsProvider();

    expect($provider)->toBeInstanceOf(DeclaresPostSettings::class)
        ->and($provider)->toBeInstanceOf(SupportsOptions::class);

    $fields = collect($provider->postSettings())->keyBy('key');

    expect($fields->keys()->all())->toBe([
        'privacy_level', 'allow_comment', 'allow_duet', 'allow_stitch',
        'commercial_disclosure', 'brand_organic', 'brand_content', 'consent',
    ]);

    // The privacy level is the one choice with no default, so it is a
    // required select whose list comes from the account.
    expect($fields['privacy_level'])->toMatchArray(['type' => 'select', 'required' => true, 'option' => 'privacy_levels']);

    // Everything else is a switch, and a switch has an answer from the first
    // render (off); only the confirmation must be ticked.
    foreach (['allow_comment', 'allow_duet', 'allow_stitch', 'commercial_disclosure', 'brand_organic', 'brand_content'] as $key) {
        expect($fields[$key])->toMatchArray(['type' => 'toggle', 'required' => false]);
    }

    expect($fields['consent'])->toMatchArray(['type' => 'toggle', 'required' => true]);
});

it('hangs the two brand boxes off the disclosure switch, so the editor shows them only when it is on', function () {
    $fields = collect(tikTokSettingsProvider()->postSettings())->keyBy('key');

    // TikTok's guidelines: the disclosure toggle is off by default and,
    // only when it is on, two boxes appear.
    expect($fields['brand_organic']['dependsOn'])->toBe('commercial_disclosure')
        ->and($fields['brand_content']['dependsOn'])->toBe('commercial_disclosure')
        ->and($fields['commercial_disclosure'])->not->toHaveKey('dependsOn');
});

// --- validation: the one judge ---------------------------------------------

it('accepts a post carrying a private level and the confirmation', function () {
    expect(tikTokSettingErrors(tikTokValidSettings()))->toBe([]);
});

it('rejects a post with no privacy level: there is no default to fall back on', function () {
    expect(tikTokSettingErrors(['consent' => true]))->toBe(['post_setting_required:privacy_level']);
});

it('rejects a post the customer has not confirmed', function (array $settings, string $expected) {
    expect(tikTokSettingErrors($settings))->toBe([$expected]);
})->with([
    'no confirmation at all' => [['privacy_level' => 'SELF_ONLY'], 'post_setting_required:consent'],
    'the box left unticked' => [['privacy_level' => 'SELF_ONLY', 'consent' => false], 'post_setting_invalid:consent'],
]);

it('rejects a privacy level TikTok does not have', function () {
    expect(tikTokSettingErrors(tikTokValidSettings(['privacy_level' => 'EVERYONE_AND_THEIR_DOG'])))
        ->toBe(['post_setting_invalid:privacy_level']);
});

it('offers only the private level until TikTok has audited the app, and every level after', function () {
    $public = tikTokValidSettings(['privacy_level' => 'PUBLIC_TO_EVERYONE']);

    // Until the audit, TikTok refuses anything else (GLOSSARY: «Приватный
    // режим сети»); say so while the customer is still in the editor.
    expect(tikTokSettingErrors($public))->toBe(['post_setting_invalid:privacy_level']);

    config(['services.tiktok.audited' => true]);

    expect(tikTokSettingErrors($public))->toBe([]);
});

it('refuses a switch that is not a switch', function () {
    expect(tikTokSettingErrors(tikTokValidSettings(['allow_comment' => 'maybe'])))->toBe(['post_setting_invalid:allow_comment']);
});

// --- options: what this account offers right now ---------------------------

/** @param list<string> $levels */
function fakeTikTokCreator(array $levels): void
{
    Http::fake([
        'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response([
            'data' => ['creator_nickname' => 'Maria Creator', 'privacy_level_options' => $levels],
            'error' => ['code' => 'ok', 'message' => '', 'log_id' => 'l'],
        ]),
    ]);
}

it('lists the privacy levels the account offers, in the order TikTok would show them', function () {
    config(['services.tiktok.audited' => true]);
    fakeTikTokCreator(['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY']);

    $options = tikTokSettingsProvider()->options(tikTokChannel(), 'privacy_levels');

    expect($options)->toBe([
        ['value' => 'PUBLIC_TO_EVERYONE', 'label' => 'Everyone'],
        ['value' => 'MUTUAL_FOLLOW_FRIENDS', 'label' => 'Friends (people you follow back)'],
        ['value' => 'SELF_ONLY', 'label' => 'Only me'],
    ]);

    Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/post/publish/creator_info/query/'
        && $request->hasHeader('Authorization', 'Bearer act.old'));
});

it('offers only "Only me" while the app is unaudited, even to a public account', function () {
    fakeTikTokCreator(['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY']);

    expect(tikTokSettingsProvider()->options(tikTokChannel(), 'privacy_levels'))
        ->toBe([['value' => 'SELF_ONLY', 'label' => 'Only me']]);
});

it('labels the levels in the language of the interface', function () {
    config(['services.tiktok.audited' => true]);
    fakeTikTokCreator(['FOLLOWER_OF_CREATOR', 'SELF_ONLY']);

    app()->setLocale('ru');

    expect(tikTokSettingsProvider()->options(tikTokChannel(), 'privacy_levels'))->toBe([
        ['value' => 'FOLLOWER_OF_CREATOR', 'label' => 'Подписчики'],
        ['value' => 'SELF_ONLY', 'label' => 'Только я'],
    ]);
});

it('says nothing it does not know: a level TikTok adds tomorrow is not offered', function () {
    config(['services.tiktok.audited' => true]);
    fakeTikTokCreator(['SELF_ONLY', 'SOME_NEW_LEVEL']);

    expect(array_column(tikTokSettingsProvider()->options(tikTokChannel(), 'privacy_levels'), 'value'))->toBe(['SELF_ONLY']);
});

it('answers 404 for a list it does not have', function () {
    Http::fake();

    expect(fn () => tikTokSettingsProvider()->options(tikTokChannel(), 'subreddits'))->toThrow(UnknownProviderOptionException::class);

    Http::assertNothingSent();
});

it('lets a creator lookup that TikTok refuses surface as the refusal it is', function () {
    Http::fake([
        'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => [], 'error' => ['code' => 'spam_risk_user_banned_from_posting']], 200),
    ]);

    expect(fn () => tikTokSettingsProvider()->options(tikTokChannel(), 'privacy_levels'))->toThrow(ProviderPermanentException::class);
});

it('has no setting the customer picks from a list once, per channel', function () {
    expect(tikTokSettingsProvider()->settingOptions())->toBe([]);
});
