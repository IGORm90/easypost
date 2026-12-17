<?php

namespace App\Services\Posts;

use App\Enums\PostState;
use App\Models\Integration;
use App\Models\Post;
use App\Services\Posts\Exceptions\NoFreeSlotException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Picks the next free publish instants for a set of channels' weekly
 * recurring schedules — Task 21's `GET /api/posts/find-slot` and the
 * «В очередь» (`type=queue`) save, which must agree because the first is
 * the hint for the second.
 *
 * TIMEZONE: `IntegrationTimeSlot::minutes_from_week_start` is anchored to
 * **Monday 00:00 UTC**, not any user's or organization's local zone — see
 * resources/js/utils/timeSlots.ts' docblock, which Task 17's editor
 * already established this contract against. That anchor being fixed in
 * UTC (rather than "Monday in whatever zone the integration/organization
 * happens to be in") is exactly what this class needs to agree with: a
 * candidate instant is computed as `<Monday 00:00 UTC of some week> +
 * minutes_from_week_start minutes`, no timezone conversion involved at
 * any point. `users.timezone` is irrelevant here — it only matters for
 * *displaying* a slot to a human (the editor's job), never for computing
 * which UTC instant a stored integer means.
 *
 * DST: because the anchor is a fixed UTC weekly boundary rather than a
 * local-clock wall time, this class has NO skipped/repeated-hour problem
 * at all — "Monday + 600 minutes" always means the exact same UTC instant
 * every week, unconditionally. This is a deliberate consequence of the
 * Task 17 storage decision, not something this class had to solve itself;
 * if that decision is ever revisited (e.g. slots re-anchored to a
 * timezone-aware wall clock), this class's arithmetic below would need to
 * change to the local-to-UTC conversion described in localToUtcMinutes(),
 * DST ambiguity and all.
 */
class SlotFinderService
{
    /**
     * How far ahead a slot may be. A post "put in the queue" that lands
     * half a year out is not what anyone expects from the word; running out
     * of slots inside this horizon is a schedule that needs more times, and
     * is reported as such (NoFreeSlotException) rather than answered with a
     * far-future date.
     */
    private const int HORIZON_DAYS = 60;

    /**
     * The next `$count` free instants, earliest first, for ONE post going to
     * all of `$integrationIds` — a post group has a single publish_date, so
     * an instant counts only when it is free on every one of the channels.
     *
     * Candidates come from the UNION of the channels' slots (an intersection
     * would usually be empty); a channel with no slots of its own therefore
     * produces none, but is still checked for occupancy. `$excludeGroupId`
     * is the group being re-saved: its own current time must not read as
     * "taken", or re-saving a queued post would push it a slot further every
     * time.
     *
     * A candidate must be later than now plus the jitter window plus a
     * minute, so the jittered publish_date that is actually stored cannot
     * land in the past.
     *
     * Fewer than `$count` within the horizon returns what was found; finding
     * nothing at all throws.
     *
     * @param  list<string>  $integrationIds
     * @return list<Carbon>
     *
     * @throws NoFreeSlotException
     */
    public function findNextFreeSlots(array $integrationIds, int $count, ?string $excludeGroupId = null): array
    {
        // Org-scoped via BelongsToOrganization's global scope, same
        // pattern as PostGroupService::resolveIntegrations(): a
        // cross-tenant id is simply not found here even though it exists.
        // FindSlotRequest already refuses it (a 422 identical to a missing
        // id), so this 403 is a backstop for a caller that does not go
        // through that request.
        $integrationIds = array_values(array_unique($integrationIds));
        $integrations = Integration::query()->whereIn('id', $integrationIds)->get();

        if ($integrations->count() !== count($integrationIds)) {
            throw new AuthorizationException;
        }

        $minutes = $this->slotMinutes($integrations);

        $jitter = (int) config('publishing.jitter_seconds');
        $now = Carbon::now();
        $earliest = $now->copy()->addSeconds($jitter + 60);
        $latest = $now->copy()->addDays(self::HORIZON_DAYS);
        $weekStart = $this->weekStartUtc($now);
        $found = [];

        for ($week = 0; $minutes !== [] && $weekStart->copy()->addWeeks($week)->lessThanOrEqualTo($latest); $week++) {
            $candidateWeekStart = $weekStart->copy()->addWeeks($week);

            foreach ($minutes as $slotMinutes) {
                $candidate = $candidateWeekStart->copy()->addMinutes($slotMinutes);

                if ($candidate->lessThanOrEqualTo($earliest) || $candidate->greaterThan($latest)) {
                    continue;
                }

                if (! $this->isOccupied($integrationIds, $candidate, $jitter, $excludeGroupId)) {
                    $found[] = $candidate;

                    if (count($found) >= $count) {
                        return $found;
                    }
                }
            }
        }

        if ($found === []) {
            throw NoFreeSlotException::withinDays(self::HORIZON_DAYS);
        }

        return $found;
    }

    /**
     * One channel's slots from now to the end of the `$weeks`-th week of the
     * weekly grid (weeks run Monday 00:00 UTC to Monday, like the slots
     * themselves), earliest first — the «Очередь» page's rows. Unlike
     * findNextFreeSlots() it does not care whether a slot is taken: the page
     * wants to show the taken ones too.
     *
     * @return list<Carbon>
     */
    public function upcomingSlots(Integration $integration, int $weeks): array
    {
        $now = Carbon::now();
        $weekStart = $this->weekStartUtc($now);
        $minutes = $this->slotMinutes(collect([$integration]));
        $slots = [];

        for ($week = 0; $week < $weeks; $week++) {
            foreach ($minutes as $slotMinutes) {
                $candidate = $weekStart->copy()->addWeeks($week)->addMinutes($slotMinutes);

                if ($candidate->greaterThan($now)) {
                    $slots[] = $candidate;
                }
            }
        }

        return $slots;
    }

    /**
     * Every distinct minute-of-week any of the channels has a slot at,
     * ascending.
     *
     * @param  Collection<int, Integration>  $integrations
     * @return list<int>
     */
    private function slotMinutes(Collection $integrations): array
    {
        $minutes = [];

        foreach ($integrations as $integration) {
            foreach ($integration->timeSlots()->pluck('minutes_from_week_start') as $value) {
                $minutes[(int) $value] = (int) $value;
            }
        }

        sort($minutes);

        return $minutes;
    }

    /**
     * The most recent Monday 00:00 UTC on or before `$now` — the same
     * reference-week anchor resources/js/utils/timeSlots.ts'
     * `referenceMonday()` uses, expressed in PHP/Carbon instead of JS.
     */
    private function weekStartUtc(Carbon $now): Carbon
    {
        $utc = $now->copy()->utc()->startOfDay();

        // Carbon::dayOfWeekIso: Monday = 1 .. Sunday = 7.
        return $utc->subDays($utc->dayOfWeekIso - 1);
    }

    /**
     * "Occupied" is judged per channel, and the candidate is taken only if it
     * is free on EVERY one of `$integrationIds`: another PostGroup with a
     * segment on any of them within the jitter window of the candidate
     * blocks it, but a post scheduled to a channel NOT in the set at the same
     * moment does not — posting to two different networks at once is the
     * normal case (a cross-posted campaign), not a conflict. Only
     * SCHEDULED/QUEUE/PUBLISHED groups count: a DRAFT's `publish_date` is
     * optional, unvalidated placeholder data (see PostGroupService's
     * docblock), not a real commitment to that instant, so it must not
     * block a real scheduling decision.
     *
     * `SCHEDULED` (durable-scheduling rewrite): a post durably waiting
     * for its due date sits here for the whole time between scheduling
     * and publish — `QUEUE` now means "claimed, a job exists right now",
     * a window normally lasting seconds. Dropping `SCHEDULED` from this
     * list would mean almost every real upcoming post no longer counts
     * as occupying its slot at all, defeating this method's entire
     * purpose.
     *
     * @param  list<string>  $integrationIds
     */
    private function isOccupied(array $integrationIds, Carbon $candidate, int $window, ?string $excludeGroupId): bool
    {
        // A scheduled post is stored at its slot ± `publishing.jitter_seconds`
        // (PostGroupService::applyJitter), never at the slot's exact instant, so
        // "occupied" has to look at that whole window. Exact equality saw a
        // jittered post's slot as free and put the next post on top of it.
        return Post::query()
            ->whereIn('integration_id', $integrationIds)
            ->whereHas('group', function ($query) use ($candidate, $window, $excludeGroupId): void {
                $query->whereBetween('publish_date', [
                    $candidate->copy()->subSeconds($window),
                    $candidate->copy()->addSeconds($window),
                ])
                    ->whereIn('state', [PostState::SCHEDULED, PostState::QUEUE, PostState::PUBLISHED]);

                if ($excludeGroupId !== null) {
                    $query->where('post_groups.id', '!=', $excludeGroupId);
                }
            })
            ->exists();
    }
}
