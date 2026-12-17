<?php

use App\Enums\PostState;
use App\Models\Integration;
use App\Models\IntegrationTimeSlot;
use App\Models\Organization;
use App\Models\Post;
use App\Models\PostGroup;
use App\Services\Posts\Exceptions\NoFreeSlotException;
use App\Services\Posts\SlotFinderService;
use App\Support\OrganizationContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

/*
 * Task 21: SlotFinderService. `minutes_from_week_start` is anchored to
 * Monday 00:00 UTC (see resources/js/utils/timeSlots.ts' docblock, which
 * Task 17 established for the editor) — the slot finder must agree with
 * that anchor exactly, so these tests pin "now" to a known UTC instant
 * and assert against UTC instants directly, never depending on the
 * machine's local timezone.
 *
 * Deliberately placed under tests/Feature (not tests/Unit, despite the
 * task-21 brief's suggested path): it needs real Integration/PostGroup/
 * Post rows and RefreshDatabase, and tests/Unit/Posts/PostGroupLifecycleTest.php's
 * docblock documents that adding RefreshDatabase ad hoc to a tests/Unit
 * file previously corrupted rollback for every test after it in the same
 * process — Feature is where every other DB-touching Posts test already
 * lives.
 */

afterEach(function () {
    OrganizationContext::clear();
    Carbon::setTestNow();
});

it('returns the next free slot skipping occupied ones', function () {
    $org = Organization::factory()->create();
    OrganizationContext::set($org);

    // Freeze "now" at Monday 2026-08-10 08:00 UTC, so both of this
    // week's slots (10:00 and 14:00) are still in the future.
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $integration = Integration::factory()->for($org)->create();
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 10 * 60]);
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 14 * 60]);

    $group = PostGroup::factory()->for($org)->create([
        'state' => PostState::QUEUE,
        'publish_date' => Carbon::parse('2026-08-10 10:00:00', 'UTC'),
    ]);
    Post::factory()->for($group, 'group')->create([
        'organization_id' => $org->id,
        'integration_id' => $integration->id,
        'state' => PostState::QUEUE,
    ]);

    $slot = app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 1)[0];

    expect($slot->eq(Carbon::parse('2026-08-10 14:00:00', 'UTC')))->toBeTrue();
});

it('treats a SCHEDULED group as occupying its slot, not only QUEUE', function () {
    // Durable-scheduling rewrite: almost every real upcoming post sits
    // at SCHEDULED, not QUEUE (which now means "claimed right now" — a
    // window normally lasting seconds) — see isOccupied()'s docblock.
    $org = Organization::factory()->create();
    OrganizationContext::set($org);

    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $integration = Integration::factory()->for($org)->create();
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 10 * 60]);
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 14 * 60]);

    $group = PostGroup::factory()->for($org)->create([
        'state' => PostState::SCHEDULED,
        'publish_date' => Carbon::parse('2026-08-10 10:00:00', 'UTC'),
    ]);
    Post::factory()->for($group, 'group')->create([
        'organization_id' => $org->id,
        'integration_id' => $integration->id,
        'state' => PostState::SCHEDULED,
    ]);

    $slot = app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 1)[0];

    expect($slot->eq(Carbon::parse('2026-08-10 14:00:00', 'UTC')))->toBeTrue();
});

/*
 * «Кобальт» editor: the composer offers several free slots as buttons,
 * not just the single next one. Same search, same "occupied" rule — it
 * simply keeps going until it has collected `$count` instants.
 */
it('lists the next free slots in order, skipping occupied ones and rolling into the next week', function () {
    $org = Organization::factory()->create();
    OrganizationContext::set($org);

    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $integration = Integration::factory()->for($org)->create();
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 10 * 60]);
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 14 * 60]);

    $group = PostGroup::factory()->for($org)->create([
        'state' => PostState::SCHEDULED,
        'publish_date' => Carbon::parse('2026-08-10 10:00:00', 'UTC'),
    ]);
    Post::factory()->for($group, 'group')->create([
        'organization_id' => $org->id,
        'integration_id' => $integration->id,
        'state' => PostState::SCHEDULED,
    ]);

    $slots = app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 3);

    expect(array_map(fn (Carbon $slot) => $slot->utc()->toIso8601String(), $slots))->toBe([
        '2026-08-10T14:00:00+00:00',
        '2026-08-17T10:00:00+00:00',
        '2026-08-17T14:00:00+00:00',
    ]);
});

/*
 * PostGroupService::applyJitter() stores a scheduled post at slot ±
 * `publishing.jitter_seconds`, so the row a slot's occupant leaves behind
 * is never at the slot's exact instant. An exact-equality "occupied" check
 * saw that slot as free again, and two posts put "in the queue" in a row
 * landed on the same slot.
 */
it('treats a slot as occupied by a post jittered to either side of it', function (int $offsetSeconds) {
    config(['publishing.jitter_seconds' => 120]);

    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $integration = Integration::factory()->for($org)->create();
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 10 * 60]);
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 14 * 60]);

    $group = PostGroup::factory()->for($org)->create([
        'state' => PostState::SCHEDULED,
        'publish_date' => Carbon::parse('2026-08-10 10:00:00', 'UTC')->addSeconds($offsetSeconds),
    ]);
    Post::factory()->for($group, 'group')->create([
        'organization_id' => $org->id,
        'integration_id' => $integration->id,
        'state' => PostState::SCHEDULED,
    ]);

    $slot = app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 1)[0];

    expect($slot->eq(Carbon::parse('2026-08-10 14:00:00', 'UTC')))->toBeTrue();
})->with([-120, -37, 97, 120]);

it('does not treat a post just outside the jitter window as occupying the slot', function () {
    config(['publishing.jitter_seconds' => 120]);

    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $integration = Integration::factory()->for($org)->create();
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => 10 * 60]);

    $group = PostGroup::factory()->for($org)->create([
        'state' => PostState::SCHEDULED,
        'publish_date' => Carbon::parse('2026-08-10 10:02:01', 'UTC'),
    ]);
    Post::factory()->for($group, 'group')->create([
        'organization_id' => $org->id,
        'integration_id' => $integration->id,
        'state' => PostState::SCHEDULED,
    ]);

    $slot = app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 1)[0];

    expect($slot->eq(Carbon::parse('2026-08-10 10:00:00', 'UTC')))->toBeTrue();
});

/*
 * «В очередь»: one publish instant for a whole post, so the candidates come
 * from every selected channel's slots and a candidate only counts when it is
 * free on ALL of them.
 */
function occupyChannelAt(Organization $org, Integration $integration, string $at, PostState $state = PostState::SCHEDULED): PostGroup
{
    $group = PostGroup::factory()->for($org)->create([
        'state' => $state,
        'publish_date' => Carbon::parse($at, 'UTC'),
    ]);
    Post::factory()->for($group, 'group')->create([
        'organization_id' => $org->id,
        'integration_id' => $integration->id,
        'state' => $state,
    ]);

    return $group;
}

function slotAt(Integration $integration, int $hour): void
{
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => $hour * 60]);
}

/**
 * @param  list<Carbon>  $slots
 * @return list<string>
 */
function slotIsos(array $slots): array
{
    return array_map(fn (Carbon $slot) => $slot->utc()->toIso8601String(), $slots);
}

it('draws candidates from the union of every selected channel\'s slots', function () {
    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $a = Integration::factory()->for($org)->create();
    $b = Integration::factory()->for($org)->create();
    slotAt($a, 10);
    slotAt($b, 12);

    $slots = app(SlotFinderService::class)->findNextFreeSlots([$a->id, $b->id], 2);

    expect(slotIsos($slots))->toBe(['2026-08-10T10:00:00+00:00', '2026-08-10T12:00:00+00:00']);
});

it('skips a candidate that is occupied on any one of the selected channels', function () {
    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $a = Integration::factory()->for($org)->create();
    $b = Integration::factory()->for($org)->create();
    slotAt($a, 10);
    slotAt($b, 12);
    // Monday 10:00 is A's slot but B is busy then; Monday 12:00 is B's slot
    // but A is busy then. Each knocks the instant out for the whole post.
    occupyChannelAt($org, $b, '2026-08-10 10:00:00');
    occupyChannelAt($org, $a, '2026-08-10 12:00:00');

    $slots = app(SlotFinderService::class)->findNextFreeSlots([$a->id, $b->id], 1);

    expect(slotIsos($slots))->toBe(['2026-08-17T10:00:00+00:00']);
});

it('does not let a channel with no slots of its own produce candidates, but still checks it for occupancy', function () {
    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $withSlots = Integration::factory()->for($org)->create();
    $without = Integration::factory()->for($org)->create();
    slotAt($withSlots, 10);
    slotAt($withSlots, 14);
    occupyChannelAt($org, $without, '2026-08-10 10:00:00');

    $slots = app(SlotFinderService::class)->findNextFreeSlots([$withSlots->id, $without->id], 1);

    expect(slotIsos($slots))->toBe(['2026-08-10T14:00:00+00:00']);
});

it('does not count the excluded group as occupying a slot', function () {
    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $integration = Integration::factory()->for($org)->create();
    slotAt($integration, 10);
    slotAt($integration, 14);
    $own = occupyChannelAt($org, $integration, '2026-08-10 10:00:00');

    $slots = app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 1, $own->id);

    expect(slotIsos($slots))->toBe(['2026-08-10T10:00:00+00:00']);
});

it('leaves out a slot too close to now to survive its own jitter', function () {
    config(['publishing.jitter_seconds' => 120]);
    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    // 10:00 is 60s away: jittered −120s it would already be in the past.
    Carbon::setTestNow(Carbon::parse('2026-08-10 09:59:00', 'UTC'));

    $integration = Integration::factory()->for($org)->create();
    slotAt($integration, 10);
    slotAt($integration, 14);

    $slots = app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 1);

    expect(slotIsos($slots))->toBe(['2026-08-10T14:00:00+00:00']);
});

it('refuses when no selected channel has any slot', function () {
    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    $integration = Integration::factory()->for($org)->create();

    app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 1);
})->throws(NoFreeSlotException::class);

it('refuses when every slot in the next 60 days is taken', function () {
    config(['publishing.jitter_seconds' => 120]);
    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));

    $integration = Integration::factory()->for($org)->create();
    slotAt($integration, 10);
    // Mondays 10:00 from 2026-08-10 up to the 60-day edge (2026-10-09 08:00).
    foreach (['08-10', '08-17', '08-24', '08-31', '09-07', '09-14', '09-21', '09-28', '10-05'] as $day) {
        occupyChannelAt($org, $integration, "2026-{$day} 10:00:00");
    }

    // 2026-10-12 would be free, but it lies beyond the 60-day horizon.
    app(SlotFinderService::class)->findNextFreeSlots([$integration->id], 1);
})->throws(NoFreeSlotException::class);

it('answers 403-style refusal for a channel of another organization', function () {
    $org = Organization::factory()->create();
    OrganizationContext::set($org);
    $foreign = Integration::factory()->for(Organization::factory()->create())->create();

    app(SlotFinderService::class)->findNextFreeSlots([$foreign->id], 1);
})->throws(AuthorizationException::class);
