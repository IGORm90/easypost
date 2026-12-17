<?php

use App\Enums\PostState;
use App\Models\Integration;
use App\Models\IntegrationTimeSlot;
use App\Models\Organization;
use App\Models\Post;
use App\Models\PostGroup;
use Illuminate\Support\Carbon;

/*
 * GET /api/queue — the «Очередь» page: for every channel, its upcoming slots
 * and which of them already hold a post. The occupancy rule is the one
 * SlotFinderService uses to pick a slot (±jitter window, scheduled / queued /
 * published only), or the page would show a slot as free that «В очередь»
 * will refuse to use.
 */
beforeEach(function () {
    config(['publishing.jitter_seconds' => 120]);
    // Monday 2026-08-10 08:00 UTC.
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));
});

afterEach(fn () => Carbon::setTestNow());

function overviewSlot(Integration $integration, int $day, int $hour): void
{
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => $day * 24 * 60 + $hour * 60]);
}

function overviewPost(Organization $org, Integration $integration, string $at, string $content, PostState $state = PostState::SCHEDULED): PostGroup
{
    $group = PostGroup::factory()->for($org)->create(['state' => $state, 'publish_date' => Carbon::parse($at, 'UTC')]);
    Post::factory()->for($group, 'group')->create([
        'organization_id' => $org->id,
        'integration_id' => $integration->id,
        'state' => $state,
        'order' => 0,
        'content' => $content,
    ]);

    return $group;
}

it('lists each channel\'s upcoming slots in order, marking the ones that hold a post', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['name' => 'My channel']);
    overviewSlot($integration, 0, 10);
    overviewSlot($integration, 0, 14);
    // Stored at the slot ± jitter, as every scheduled post is.
    $group = overviewPost($org, $integration, '2026-08-10 10:01:30', 'Hello world');

    $response = $this->getJson('/api/queue?weeks=1');

    $response->assertOk();
    expect($response->json('0.id'))->toBe($integration->id)
        ->and($response->json('0.name'))->toBe('My channel')
        ->and($response->json('0.slots.0'))->toBe([
            'at' => '2026-08-10T10:00:00+00:00',
            'post_group_id' => $group->id,
            'state' => 'SCHEDULED',
            'excerpt' => 'Hello world',
        ])
        ->and($response->json('0.slots.1'))->toBe([
            'at' => '2026-08-10T14:00:00+00:00',
            'post_group_id' => null,
            'state' => null,
            'excerpt' => null,
        ]);
});

it('covers as many weeks as asked, and only the future', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create();
    overviewSlot($integration, 0, 6);  // Monday 06:00 — already past this week
    overviewSlot($integration, 0, 10);

    /** @var list<array<string, mixed>> $one */
    $one = $this->getJson('/api/queue?weeks=1')->json('0.slots');
    /** @var list<array<string, mixed>> $two */
    $two = $this->getJson('/api/queue?weeks=2')->json('0.slots');

    expect(array_column($one, 'at'))->toBe(['2026-08-10T10:00:00+00:00'])
        ->and(array_column($two, 'at'))->toBe(['2026-08-10T10:00:00+00:00', '2026-08-17T06:00:00+00:00', '2026-08-17T10:00:00+00:00']);
});

it('does not count a draft or a failed post as holding a slot', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create();
    overviewSlot($integration, 0, 10);
    overviewSlot($integration, 0, 14);
    overviewPost($org, $integration, '2026-08-10 10:00:00', 'draft', PostState::DRAFT);
    overviewPost($org, $integration, '2026-08-10 14:00:00', 'failed', PostState::ERROR);

    /** @var list<array<string, mixed>> $slots */
    $slots = $this->getJson('/api/queue?weeks=1')->json('0.slots');

    expect(array_column($slots, 'post_group_id'))->toBe([null, null]);
});

it('keeps a channel with no slots in the answer, with none listed', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create();

    $response = $this->getJson('/api/queue');

    expect($response->json('0.id'))->toBe($integration->id)->and($response->json('0.slots'))->toBe([]);
});

it('shows only this organization\'s channels, and a post of another channel does not fill the slot', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $mine = Integration::factory()->for($org)->create();
    $other = Integration::factory()->for($org)->create();
    $foreign = Integration::factory()->for(Organization::factory()->create())->create();
    overviewSlot($mine, 0, 10);
    overviewSlot($foreign, 0, 10);
    overviewPost($org, $other, '2026-08-10 10:00:00', 'elsewhere');

    $response = $this->getJson('/api/queue?weeks=1');

    /** @var list<array<string, mixed>> $rows */
    $rows = $response->json();
    $ids = array_column($rows, 'id');
    sort($ids);
    $expected = [$mine->id, $other->id];
    sort($expected);

    expect($ids)->toBe($expected);
    $row = $rows[array_search($mine->id, array_column($rows, 'id'), true)];
    expect($row['slots'][0]['post_group_id'])->toBeNull();
});

it('refuses a weeks value outside 1..4', function () {
    actingAsMember(Organization::factory()->create());

    $this->getJson('/api/queue?weeks=0')->assertStatus(422)->assertJsonValidationErrors(['weeks']);
    $this->getJson('/api/queue?weeks=5')->assertStatus(422)->assertJsonValidationErrors(['weeks']);
});

it('needs a signed-in member', function () {
    $this->getJson('/api/queue')->assertUnauthorized();
});

it('gives the channel\'s whole weekly schedule as stored, for the page to edit', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create();
    overviewSlot($integration, 2, 9);
    overviewSlot($integration, 0, 10);

    $slots = $this->getJson('/api/queue?weeks=1')->json('0.time_slots');

    // Every slot of the week, not just the upcoming ones listed in `slots`,
    // in the UTC minutes-from-Monday form PUT /api/integrations/{id} takes.
    expect($slots)->toBe([10 * 60, 2 * 24 * 60 + 9 * 60]);
});

it('says whether the caller may change the schedule', function (string $role, bool $allowed) {
    $org = Organization::factory()->create();
    actingAsMember($org, $role);
    Integration::factory()->for($org)->create();

    expect($this->getJson('/api/queue')->json('0.can_manage'))->toBe($allowed);
})->with([['ADMIN', true], ['USER', false]]);
