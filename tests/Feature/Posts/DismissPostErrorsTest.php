<?php

use App\Enums\PostState;
use App\Jobs\PublishPostJob;
use App\Models\Integration;
use App\Models\Organization;
use App\Models\Post;
use App\Models\PostGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;

/*
 * The calendar's failed-publication banner is closable for good: closing it
 * stamps `post_groups.error_dismissed_at` on the groups it showed, and the
 * SPA hides any group that carries the stamp. The stamp belongs to ONE
 * failure — the moment the group re-enters the publish pipeline it must go
 * back to null, so the next failure of the same post is a new, unread error
 * rather than one that is silently born hidden.
 */

// The dismiss route sits behind `deny_while_impersonating`, which reads the
// session; a stateful (SPA-like) request is what gives it one.
beforeEach(function () {
    $this->withHeader('Referer', config('app.url'));
});

/** A failed group with one failed segment that the owner has already dismissed. */
function dismissedFailedGroup(Organization $org, ?Integration $integration = null): PostGroup
{
    $integration ??= Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);

    $group = PostGroup::factory()->create([
        'organization_id' => $org->id,
        'state' => PostState::ERROR,
        'publish_date' => now()->subHour(),
        'error' => 'the channel rejected the post',
        'error_dismissed_at' => now()->subMinutes(5),
    ]);
    Post::create([
        'post_group_id' => $group->id,
        'organization_id' => $org->id,
        'integration_id' => $integration->id,
        'order' => 0,
        'content' => 'failed segment',
        'settings' => [],
        'state' => PostState::ERROR,
        'error' => 'auth token expired',
    ]);

    return $group;
}

it('clears the dismissal when a dismissed failure is retried', function () {
    Queue::fake();

    $org = Organization::factory()->create();
    actingAsMember($org);
    $group = dismissedFailedGroup($org);

    $this->postJson("/api/posts/{$group->id}/retry")->assertOk();

    expect($group->fresh()->error_dismissed_at)->toBeNull();
    Queue::assertPushed(fn (PublishPostJob $job): bool => $job->postGroupId === $group->id);
});

it('clears the dismissal when a dismissed failure is edited back into the pipeline', function () {
    Queue::fake();

    $org = Organization::factory()->create();
    actingAsMember($org);
    $integration = Integration::factory()->for($org)->create(['provider_identifier' => 'fake']);
    $group = dismissedFailedGroup($org, $integration);

    $this->putJson("/api/posts/{$group->id}", [
        'type' => 'schedule',
        'publish_date' => now()->addDay()->toIso8601String(),
        'posts' => [['integration_id' => $integration->id, 'value' => [['content' => 'retry']]]],
    ])->assertOk();

    expect($group->fresh()->state)->toBe(PostState::SCHEDULED)
        ->and($group->fresh()->error_dismissed_at)->toBeNull();
});

it('keeps the dismissal when a failed group is only dragged to another date', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $group = dismissedFailedGroup($org);

    // A date-only move leaves the group in ERROR — nothing was re-attempted,
    // so there is no new failure to announce and the stamp must survive.
    $this->patchJson("/api/posts/{$group->id}/date", [
        'publish_date' => now()->addDay()->toIso8601String(),
    ])->assertOk();

    expect($group->fresh()->state)->toBe(PostState::ERROR)
        ->and($group->fresh()->error_dismissed_at)->not->toBeNull();
});

// --- POST /api/posts/errors/dismiss ------------------------------------------

/**
 * A failed, not-yet-dismissed group.
 *
 * @param  array<string, mixed>  $attributes
 */
function unreadFailedGroup(Organization $org, array $attributes = []): PostGroup
{
    return PostGroup::factory()->create([
        'organization_id' => $org->id,
        'state' => PostState::ERROR,
        'publish_date' => now()->subHour(),
        'error' => 'the channel rejected the post',
        ...$attributes,
    ]);
}

it('stamps the groups the banner showed and answers 204', function () {
    $org = Organization::factory()->create();
    actingAsMember($org, 'USER');
    $first = unreadFailedGroup($org);
    $second = unreadFailedGroup($org);
    $unseen = unreadFailedGroup($org);

    $this->postJson('/api/posts/errors/dismiss', ['ids' => [$first->id, $second->id]])
        ->assertNoContent();

    expect($first->fresh()->error_dismissed_at)->not->toBeNull()
        ->and($second->fresh()->error_dismissed_at)->not->toBeNull()
        // A failure that landed after the banner was drawn was never seen, so it
        // must stay unread.
        ->and($unseen->fresh()->error_dismissed_at)->toBeNull();
});

it('is idempotent and keeps the original dismissal time', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $group = unreadFailedGroup($org, ['error_dismissed_at' => now()->subHour()]);
    $original = $group->fresh()->error_dismissed_at;

    $this->postJson('/api/posts/errors/dismiss', ['ids' => [$group->id]])->assertNoContent();

    expect($group->fresh()->error_dismissed_at->equalTo($original))->toBeTrue();
});

it('silently skips another organization\'s groups, unknown ids and groups no longer in ERROR', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);
    $foreign = unreadFailedGroup(Organization::factory()->create());
    $retried = unreadFailedGroup($org, ['state' => PostState::QUEUE]);
    $mine = unreadFailedGroup($org);

    $this->postJson('/api/posts/errors/dismiss', [
        'ids' => [$foreign->id, $retried->id, $mine->id, '01unknownid'],
    ])->assertNoContent();

    expect($mine->fresh()->error_dismissed_at)->not->toBeNull()
        ->and($foreign->fresh()->error_dismissed_at)->toBeNull()
        ->and($retried->fresh()->error_dismissed_at)->toBeNull();
});

it('rejects a payload without an ids array', function () {
    $org = Organization::factory()->create();
    actingAsMember($org);

    $this->postJson('/api/posts/errors/dismiss', [])->assertUnprocessable();
    $this->postJson('/api/posts/errors/dismiss', ['ids' => 'x'])->assertUnprocessable();
});

it('requires authentication', function () {
    $this->postJson('/api/posts/errors/dismiss', ['ids' => []])->assertUnauthorized();
});

it('is registered ahead of the {group} wildcard and tagged deny_while_impersonating', function () {
    $route = app('router')->getRoutes()->match(
        Request::create('/api/posts/errors/dismiss', 'POST'),
    );

    // The refusal itself is DenyWhileImpersonating's job and is proven once,
    // centrally, in ImpersonationTest; here we only pin that this route has it.
    expect($route->uri())->toBe('api/posts/errors/dismiss')
        ->and($route->gatherMiddleware())->toContain('deny_while_impersonating');
});
