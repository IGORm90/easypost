<?php

use App\Enums\OrganizationRole;
use App\Models\Integration;
use App\Models\IntegrationTimeSlot;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Services\Posts\PostGroupService;
use App\Support\OrganizationContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

afterEach(function () {
    OrganizationContext::clear();
    Carbon::setTestNow();
});

it('gives two parallel «В очередь» saves different slots', function () {
    // Sequential HTTP calls can never reproduce this: each one fully commits
    // before the next starts. See raceConcurrently() in tests/Pest.php.
    config(['database.connections.race' => config('database.connections.pgsql')]);
    DB::purge('race');
    Queue::fake();

    $owner = raceCreate(User::class, ['name' => 'Queue Race Owner', 'email' => 'queue-race-owner-'.Str::random(10).'@example.com', 'password' => 'irrelevant-hash']);
    $organization = raceCreate(Organization::class, ['name' => 'Queue Race Co', 'slug' => 'queue-race-co-'.Str::lower(Str::random(10)), 'owner_id' => $owner->id, 'plan' => 'pro']);
    raceCreate(OrganizationUser::class, ['organization_id' => $organization->id, 'user_id' => $owner->id, 'role' => OrganizationRole::ADMIN]);
    $integration = raceCreate(Integration::class, [
        'organization_id' => $organization->id,
        'provider_identifier' => 'fake',
        'internal_id' => 'queue-race-channel',
        'name' => 'Queue Race Channel',
        'token' => 'race-token',
        'refresh_token' => 'race-refresh',
        'settings' => [],
    ]);

    // Five slots on Monday, an hour apart — far wider than the jitter, so a
    // post's stored time identifies which slot it took.
    foreach ([6, 7, 8, 9, 10] as $hour) {
        raceCreate(IntegrationTimeSlot::class, ['integration_id' => $integration->id, 'minutes_from_week_start' => $hour * 60]);
    }

    Carbon::setTestNow(Carbon::parse('2026-08-10 05:00:00', 'UTC'));

    $organizationId = $organization->id;
    $integrationId = $integration->id;
    $racerCount = 5;

    try {
        $racers = array_map(
            fn () => function () use ($organizationId, $integrationId) {
                OrganizationContext::set(Organization::findOrFail($organizationId));

                app(PostGroupService::class)->create([
                    'type' => 'queue',
                    'posts' => [['integration_id' => $integrationId, 'value' => [['content' => 'race']]]],
                ]);
            },
            range(1, $racerCount),
        );

        $results = raceConcurrently($racers);

        expect(array_unique($results))->toBe([0 => 'ok']);

        $hours = DB::connection('race')->table('post_groups')
            ->where('organization_id', $organizationId)
            ->pluck('publish_date')
            ->map(fn (string $date) => Carbon::parse($date, 'UTC')->addMinutes(30)->startOfHour()->format('H'))
            ->all();

        expect($hours)->toHaveCount($racerCount)
            ->and(array_unique($hours))->toHaveCount($racerCount);
    } finally {
        $postGroupIds = DB::connection('race')->table('post_groups')->where('organization_id', $organizationId)->pluck('id');
        DB::connection('race')->table('posts')->whereIn('post_group_id', $postGroupIds)->delete();
        DB::connection('race')->table('post_groups')->where('organization_id', $organizationId)->delete();
        DB::connection('race')->table('integration_time_slots')->where('integration_id', $integrationId)->delete();
        DB::connection('race')->table('integrations')->where('organization_id', $organizationId)->delete();
        DB::connection('race')->table('organization_user')->where('organization_id', $organizationId)->delete();
        DB::connection('race')->table('organizations')->where('id', $organizationId)->delete();
        DB::connection('race')->table('users')->where('id', $owner->id)->delete();
    }
});
