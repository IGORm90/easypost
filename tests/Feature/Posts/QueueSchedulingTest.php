<?php

use App\Enums\PostState;
use App\Models\Integration;
use App\Models\IntegrationTimeSlot;
use App\Models\Organization;
use App\Models\PostGroup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

/*
 * «В очередь» (`type=queue`): the client does not pick the time, the server
 * does, at the moment of saving. A time the client chose beforehand can
 * already be taken by someone else's save, so the choice has to be made here
 * and handed back (`queued_slot`), not trusted from a hint.
 */
beforeEach(function () {
    Queue::fake();
    config(['publishing.jitter_seconds' => 120]);
    Carbon::setTestNow(Carbon::parse('2026-08-10 08:00:00', 'UTC'));
});

afterEach(fn () => Carbon::setTestNow());

function queueSlot(Integration $integration, int $hour): void
{
    IntegrationTimeSlot::factory()->for($integration)->create(['minutes_from_week_start' => $hour * 60]);
}

/**
 * @param  list<Integration>  $integrations
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function queuePayload(array $integrations, array $extra = []): array
{
    return array_merge([
        'type' => 'queue',
        'posts' => array_map(fn (Integration $i) => ['integration_id' => $i->id, 'value' => [['content' => 'hello']]], $integrations),
    ], $extra);
}

it('puts the post on the next free slot as an ordinary scheduled group and reports the slot', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);
    queueSlot($integration, 10);

    $response = $this->postJson('/api/posts', queuePayload([$integration]));

    $response->assertCreated();
    expect($response->json('queued_slot'))->toBe('2026-08-10T10:00:00+00:00');

    $group = PostGroup::sole();
    expect($group->state)->toBe(PostState::SCHEDULED)
        // Stored at the slot ± jitter, exactly like a time picked by hand.
        ->and(abs($group->publish_date->diffInSeconds(Carbon::parse('2026-08-10 10:00:00', 'UTC'), absolute: true)))->toBeLessThanOrEqual(120);
});

it('does not report a queued_slot for the other types', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);

    $response = $this->postJson('/api/posts', [
        'type' => 'draft',
        'posts' => [['integration_id' => $integration->id, 'value' => [['content' => 'x']]]],
    ]);

    $response->assertCreated();
    expect($response->json())->not->toHaveKey('queued_slot');
});

it('sends the second post queued in a row to the following slot', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);
    queueSlot($integration, 10);
    queueSlot($integration, 14);

    $first = $this->postJson('/api/posts', queuePayload([$integration]));
    $second = $this->postJson('/api/posts', queuePayload([$integration]));

    expect($first->json('queued_slot'))->toBe('2026-08-10T10:00:00+00:00')
        ->and($second->json('queued_slot'))->toBe('2026-08-10T14:00:00+00:00');
});

it('takes a slot only when it is free on every selected channel', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    [$a, $b] = Integration::factory()->for($org)->count(2)->create(['provider_identifier' => 'fake']);
    queueSlot($a, 10);
    queueSlot($a, 14);
    queueSlot($b, 10);

    // B's only slot (Monday 10:00) is taken by an earlier post on B alone.
    $this->postJson('/api/posts', queuePayload([$b]))->assertCreated();

    $response = $this->postJson('/api/posts', queuePayload([$a, $b]));

    expect($response->json('queued_slot'))->toBe('2026-08-10T14:00:00+00:00');
});

it('refuses with a 422 when the channels have no free slot', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);

    $this->postJson('/api/posts', queuePayload([$integration]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['type'])
        ->assertJsonPath('errors.type.0', __('posts.queue.no_free_slot'));

    expect(PostGroup::count())->toBe(0);
});

it('does not take a publish_date: the server chooses the time', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);
    queueSlot($integration, 10);

    $this->postJson('/api/posts', queuePayload([$integration], ['publish_date' => now()->addDay()->toIso8601String()]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['publish_date']);
});

it('keeps a re-saved queued post on its own slot instead of pushing it further', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);
    queueSlot($integration, 10);
    queueSlot($integration, 14);

    $created = $this->postJson('/api/posts', queuePayload([$integration]));
    $id = $created->json('id');

    $updated = $this->putJson("/api/posts/{$id}", queuePayload([$integration]));

    $updated->assertOk();
    expect($updated->json('queued_slot'))->toBe('2026-08-10T10:00:00+00:00');
});

it('refuses a series that would end before the slot it is queued on', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);
    // The only slot is Monday 2026-08-10 10:00; the series ends the same morning.
    queueSlot($integration, 10);

    $this->postJson('/api/posts', queuePayload([$integration], [
        'repeat_unit' => 'DAY',
        'repeat_interval' => 1,
        'repeat_until' => '2026-08-10T09:00:00+00:00',
    ]))->assertStatus(422)->assertJsonValidationErrors(['repeat_until']);

    expect(PostGroup::count())->toBe(0);
});

it('lets a queued post repeat, the first run on the slot', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);
    queueSlot($integration, 10);

    $response = $this->postJson('/api/posts', queuePayload([$integration], [
        'repeat_unit' => 'DAY',
        'repeat_interval' => 1,
        'repeat_until' => '2026-08-20T00:00:00+00:00',
    ]));

    $response->assertCreated();
    expect(PostGroup::sole()->repeat_unit?->value)->toBe('DAY');
});
