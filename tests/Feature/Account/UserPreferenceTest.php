<?php

use App\Enums\OrganizationRole;
use App\Models\Integration;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Support\Str;

/*
 * Block 5 of the Post Bridge plan: a place to keep what the app should
 * remember about a person. `GET /api/me/preferences` answers with every
 * key and its default filled in; `PUT /api/me/preferences/{key}` writes
 * one. Which scope a key lives in (the person, or the person inside one
 * organization) is decided by the key, never by the client.
 */

const REMEMBERED = 'editor.remembered_channels';
const SCHEDULE_MODE = 'editor.schedule_mode';

// Writing runs through `deny_while_impersonating`, which reads the session —
// and Sanctum only starts one for requests that look like the SPA (see
// LoginTest.php for the same header).
beforeEach(function () {
    $this->withHeader('Referer', config('app.url'));
});

/**
 * The whole answer as an array. `assertJsonPath()` and `json($key)` read a
 * dot as "go one level deeper", and every key here contains dots.
 *
 * @return array<string, mixed>
 */
function preferences(): array
{
    return test()->getJson('/api/me/preferences')->assertOk()->json();
}

it('answers with every key and its default when nothing was saved', function () {
    actingAsMember(Organization::factory()->create());

    $this->getJson('/api/me/preferences')
        ->assertOk()
        ->assertExactJson([
            REMEMBERED => ['enabled' => false, 'integration_ids' => []],
            SCHEDULE_MODE => 'at',
        ]);
});

it('stores a value and hands it back', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $channel = Integration::factory()->for($org)->create();

    $this->putJson('/api/me/preferences/'.REMEMBERED, ['value' => ['enabled' => true, 'integration_ids' => [$channel->id]]])
        ->assertOk()
        ->assertExactJson(['key' => REMEMBERED, 'value' => ['enabled' => true, 'integration_ids' => [$channel->id]]]);

    $this->putJson('/api/me/preferences/'.SCHEDULE_MODE, ['value' => 'queue'])->assertOk();

    expect(preferences())->toBe([
        REMEMBERED => ['enabled' => true, 'integration_ids' => [$channel->id]],
        SCHEDULE_MODE => 'queue',
    ]);
});

it('keeps one row however often the same key is written, in either scope', function () {
    $org = Organization::factory()->create();
    $user = actingAsMember($org);

    $this->putJson('/api/me/preferences/'.SCHEDULE_MODE, ['value' => 'queue'])->assertOk();
    $this->putJson('/api/me/preferences/'.SCHEDULE_MODE, ['value' => 'at'])->assertOk();
    $this->putJson('/api/me/preferences/'.REMEMBERED, ['value' => ['enabled' => true, 'integration_ids' => []]])->assertOk();
    $this->putJson('/api/me/preferences/'.REMEMBERED, ['value' => ['enabled' => false, 'integration_ids' => []]])->assertOk();

    expect(UserPreference::query()->where('user_id', $user->id)->where('key', SCHEDULE_MODE)->count())->toBe(1);
    expect(UserPreference::query()->where('user_id', $user->id)->where('key', REMEMBERED)->count())->toBe(1);
    expect(UserPreference::query()->where('user_id', $user->id)->where('key', SCHEDULE_MODE)->value('value'))->toBe('at');
});

it('keeps an organization-scoped key apart per organization and a user-scoped key shared', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    $user = actingAsMember($orgA);
    $orgB->addMember($user, OrganizationRole::USER);
    $channelA = Integration::factory()->for($orgA)->create();

    $this->putJson('/api/me/preferences/'.REMEMBERED, ['value' => ['enabled' => true, 'integration_ids' => [$channelA->id]]])->assertOk();
    $this->putJson('/api/me/preferences/'.SCHEDULE_MODE, ['value' => 'queue'])->assertOk();

    $this->withHeader('X-Organization', $orgB->id);

    expect(preferences())->toBe([
        REMEMBERED => ['enabled' => false, 'integration_ids' => []],
        SCHEDULE_MODE => 'queue',
    ]);
});

it('never shows one user the preferences of another', function () {
    $org = Organization::factory()->create();
    $first = actingAsMember($org);
    $this->putJson('/api/me/preferences/'.SCHEDULE_MODE, ['value' => 'queue'])->assertOk();

    $second = User::factory()->create();
    $org->addMember($second, OrganizationRole::USER);
    $this->actingAs($second);

    expect(preferences()[SCHEDULE_MODE])->toBe('at');
    expect(UserPreference::query()->where('user_id', $first->id)->count())->toBe(1);
});

it('clears the remembered list when the switch is turned off', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $channel = Integration::factory()->for($org)->create();

    $this->putJson('/api/me/preferences/'.REMEMBERED, ['value' => ['enabled' => false, 'integration_ids' => [$channel->id]]])
        ->assertOk()
        ->assertJsonPath('value', ['enabled' => false, 'integration_ids' => []]);

    expect(preferences()[REMEMBERED]['integration_ids'])->toBe([]);
});

it('refuses an unknown key', function () {
    actingAsMember(Organization::factory()->create());

    $this->putJson('/api/me/preferences/no.such.key', ['value' => 'x'])->assertStatus(422)->assertJsonValidationErrors('key');
});

it('refuses a value the key does not accept', function (string $key, mixed $value, string $errorOn) {
    actingAsMember(Organization::factory()->create());

    $this->putJson('/api/me/preferences/'.$key, ['value' => $value])->assertStatus(422)->assertJsonValidationErrors($errorOn);
})->with([
    'mode outside the allowed ones' => [SCHEDULE_MODE, 'now', 'value'],
    'mode of the wrong type' => [SCHEDULE_MODE, ['queue'], 'value'],
    'channels as a bare list' => [REMEMBERED, ['01HZ0000000000000000000000'], 'value'],
    'a stray key next to the two it takes' => [REMEMBERED, ['enabled' => true, 'integration_ids' => [], 'extra' => 1], 'value'],
    'enabled that is not a boolean' => [REMEMBERED, ['enabled' => 'yes', 'integration_ids' => []], 'value.enabled'],
    'an id that is not a ULID' => [REMEMBERED, ['enabled' => true, 'integration_ids' => ['not-a-ulid']], 'value.integration_ids.0'],
    'the same id twice' => [REMEMBERED, ['enabled' => true, 'integration_ids' => ['01HZ0000000000000000000000', '01HZ0000000000000000000000']], 'value.integration_ids.0'],
    'a missing value' => [SCHEDULE_MODE, null, 'value'],
]);

it('refuses more than 100 remembered channels', function () {
    actingAsMember(Organization::factory()->create());
    $ids = collect(range(1, 101))->map(fn () => (string) Str::ulid())->all();

    $this->putJson('/api/me/preferences/'.REMEMBERED, ['value' => ['enabled' => true, 'integration_ids' => $ids]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('value.integration_ids');
});

it('does not check that remembered channels exist — the editor drops the dead ones when it reads', function () {
    actingAsMember(Organization::factory()->create());
    $foreign = (string) Str::ulid();

    $this->putJson('/api/me/preferences/'.REMEMBERED, ['value' => ['enabled' => true, 'integration_ids' => [$foreign]]])->assertOk();
});

it('refuses to write while impersonating, but still reads', function () {
    actingAsMember(Organization::factory()->create());

    $this->withSession(['impersonator_id' => 'someone'])
        ->putJson('/api/me/preferences/'.SCHEDULE_MODE, ['value' => 'queue'])
        ->assertForbidden();

    $this->withSession(['impersonator_id' => 'someone'])->getJson('/api/me/preferences')->assertOk();
});

it('needs a signed-in member of the organization', function () {
    $this->getJson('/api/me/preferences')->assertUnauthorized();

    $this->actingAs(User::factory()->create())
        ->withHeader('X-Organization', Organization::factory()->create()->id)
        ->getJson('/api/me/preferences')
        ->assertForbidden();
});

it('drops a user\'s preferences with the user and an organization\'s with the organization', function () {
    $org = Organization::factory()->create();
    $user = actingAsMember($org);
    $this->putJson('/api/me/preferences/'.SCHEDULE_MODE, ['value' => 'queue'])->assertOk();
    $this->putJson('/api/me/preferences/'.REMEMBERED, ['value' => ['enabled' => true, 'integration_ids' => []]])->assertOk();

    $org->delete();
    expect(UserPreference::query()->where('key', REMEMBERED)->count())->toBe(0);
    expect(UserPreference::query()->where('key', SCHEDULE_MODE)->count())->toBe(1);

    $user->delete();
    expect(UserPreference::query()->count())->toBe(0);
});
