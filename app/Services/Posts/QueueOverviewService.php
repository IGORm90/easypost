<?php

namespace App\Services\Posts;

use App\Enums\PostState;
use App\Models\Integration;
use App\Models\Post;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The «Очередь» page: every channel of the current organization with its
 * upcoming slots, each marked free or holding a post.
 *
 * "Holds a post" is deliberately the same rule SlotFinderService::isOccupied()
 * applies — a scheduled / queued / published post within the jitter window of
 * the slot, on that channel — so the page can never show a slot as free that
 * «В очередь» will then refuse to use, or the reverse. A draft or a failed
 * post holds nothing: it is not a commitment to that instant.
 */
class QueueOverviewService
{
    private const int EXCERPT_LENGTH = 120;

    public function __construct(private readonly SlotFinderService $slotFinder) {}

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     provider_identifier: string,
     *     picture: string|null,
     *     disabled: bool,
     *     can_manage: bool,
     *     time_slots: list<int>,
     *     slots: list<array{at: string, post_group_id: string|null, state: string|null, excerpt: string|null}>
     * }>
     */
    public function overview(int $weeks): array
    {
        // Org-scoped through BelongsToOrganization's global scope.
        $integrations = Integration::query()->with('timeSlots')->orderBy('name')->get();
        $window = (int) config('publishing.jitter_seconds');
        $slotsByIntegration = [];
        $first = null;
        $last = null;

        foreach ($integrations as $integration) {
            $slotsByIntegration[$integration->id] = $this->slotFinder->upcomingSlots($integration, $weeks);

            foreach ($slotsByIntegration[$integration->id] as $slot) {
                $first = $first === null || $slot->lessThan($first) ? $slot : $first;
                $last = $last === null || $slot->greaterThan($last) ? $slot : $last;
            }
        }

        $roots = $first === null || $last === null ? collect() : $this->rootPostsBetween(
            $integrations->modelKeys(),
            $first->copy()->subSeconds($window),
            $last->copy()->addSeconds($window),
        );

        return $integrations->map(fn (Integration $integration): array => [
            'id' => $integration->id,
            'name' => $integration->name,
            'provider_identifier' => $integration->provider_identifier,
            'picture' => $integration->picture,
            'disabled' => (bool) $integration->disabled,
            // The same rule PUT /api/integrations/{id} enforces, asked up front so
            // the page offers the schedule editor only to someone it will work for.
            'can_manage' => Gate::allows('manage', $integration),
            // The whole weekly schedule as stored (UTC minutes from Monday), not
            // just the upcoming slots below: it is what the page's editor edits.
            'time_slots' => $integration->timeSlots->pluck('minutes_from_week_start')->map(fn ($minutes): int => (int) $minutes)->sort()->values()->all(),
            'slots' => array_map(
                fn (Carbon $slot): array => $this->describe($slot, $roots->where('integration_id', $integration->id), $window),
                $slotsByIntegration[$integration->id],
            ),
        ])->all();
    }

    /**
     * First message of every post that holds a slot in the range.
     *
     * @param  list<int|string>  $integrationIds
     * @return Collection<int, Post>
     */
    private function rootPostsBetween(array $integrationIds, Carbon $from, Carbon $to): Collection
    {
        return Post::query()
            ->with('group')
            ->whereIn('integration_id', $integrationIds)
            ->where('order', 0)
            ->whereHas('group', fn ($query) => $query
                ->whereBetween('publish_date', [$from, $to])
                ->whereIn('state', [PostState::SCHEDULED, PostState::QUEUE, PostState::PUBLISHED]))
            ->get();
    }

    /**
     * @param  Collection<int, Post>  $channelRoots
     * @return array{at: string, post_group_id: string|null, state: string|null, excerpt: string|null}
     */
    private function describe(Carbon $slot, Collection $channelRoots, int $window): array
    {
        // Nearest one when two sit inside the window (slots closer than 2×jitter).
        $holder = $channelRoots
            ->filter(fn (Post $post): bool => abs($post->group->publish_date->diffInSeconds($slot, absolute: true)) <= $window)
            ->sortBy(fn (Post $post): float => abs($post->group->publish_date->diffInSeconds($slot, absolute: true)))
            ->first();

        return [
            'at' => $slot->copy()->utc()->toIso8601String(),
            'post_group_id' => $holder?->group->id,
            'state' => $holder?->group->state->value,
            'excerpt' => $holder === null ? null : Str::limit(trim(strip_tags($holder->content)), self::EXCERPT_LENGTH),
        ];
    }
}
