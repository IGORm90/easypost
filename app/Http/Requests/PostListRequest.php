<?php

namespace App\Http\Requests;

use App\Enums\PostListSort;
use App\Enums\PostState;
use App\Services\Posts\PostListFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates GET /api/posts (Block 2) — the paginated list view.
 *
 * No verb prefix in the name, unlike StorePostRequest/UpdatePostRequest:
 * those prefixes mark the writing requests. This is a read, same as
 * CalendarRequest/PostErrorsRequest/FindSlotRequest.
 *
 * `tags[]`/`customer` are deliberately left unchecked for existence, and
 * carry the exact names GET /api/calendar already uses: the grid/list
 * toggle sits on one screen and shares those two filter controls, so a
 * caller holding calendar filter state can reuse it here verbatim.
 * CalendarService resolves `tags[]` against the current organization's
 * own Tag rows (see its docblock for why a foreign id must yield zero
 * results rather than a 422 or a silently dropped filter).
 *
 * `state` accepts 'all' plus every PostState case, and the case list is
 * DERIVED from the enum rather than spelled out — a new state cannot be
 * forgotten here. An unknown value is a 422 on purpose: falling back to
 * "no filter" would answer a question the caller did not ask, and the one
 * screen this feeds is the one people use to find posts that failed.
 *
 * `integration[]`/`provider[]` match a group when ANY of its posts went
 * to such a channel/network. An id that is not in this organization is
 * not an error: the tenant scope on the relation makes it match nothing,
 * which is the same answer an id that never existed gets.
 *
 * `from`/`to` are dates in the calendar's own spelling — the SPA sends
 * the start and the end of a local day with its UTC offset, since an
 * organization carries no timezone of its own. An inverted range is a
 * 422, not an empty page the caller has to puzzle over.
 *
 * `per_page`'s ceiling is a validation rule, not a clamp: `?per_page=100000`
 * must be refused, not quietly turned into a request for a hundred
 * thousand rows plus their eager-loaded posts, channels and tags.
 */
class PostListRequest extends FormRequest
{
    /** Rows per page when the caller does not say. */
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    public const MAX_SEARCH_LENGTH = 100;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'state' => ['sometimes', 'string', Rule::in(['all', ...array_column(PostState::cases(), 'value')])],
            'customer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'tags' => ['sometimes', 'array'],
            'tags.*' => ['string'],
            'integration' => ['sometimes', 'array'],
            'integration.*' => ['string'],
            'provider' => ['sometimes', 'array'],
            'provider.*' => ['string'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date', 'after_or_equal:from'],
            'sort' => ['sometimes', 'string', Rule::in(PostListSort::values())],
            'q' => ['sometimes', 'nullable', 'string', 'min:2', 'max:'.self::MAX_SEARCH_LENGTH],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * The requested state, or null for "every state" — both an absent
     * parameter and the explicit 'all' the SPA sends for its All segment.
     */
    public function state(): ?PostState
    {
        $state = $this->string('state')->toString();

        return $state === '' || $state === 'all' ? null : PostState::from($state);
    }

    /**
     * The requested ordering. Without an explicit `sort`, drafts list by
     * last edit — a draft's own date is usually the stamp of its creation
     * and says little about what someone is currently working on — and
     * everything else by its date, newest first.
     */
    public function sort(): PostListSort
    {
        if ($this->filled('sort')) {
            return PostListSort::from($this->string('sort')->toString());
        }

        return $this->state() === PostState::DRAFT ? PostListSort::UPDATED_AT_DESC : PostListSort::PUBLISH_AT_DESC;
    }

    /**
     * `from`/`to` are normalised to UTC here because they are later bound
     * into a raw `where`, and Laravel formats a bound Carbon as a plain
     * `Y-m-d H:i:s` without converting it: `09:30+03:00` would be compared
     * as 09:30 UTC, three hours late.
     */
    public function filters(): PostListFilters
    {
        return new PostListFilters(
            sort: $this->sort(),
            state: $this->state(),
            customer: $this->filled('customer') ? $this->string('customer')->toString() : null,
            tagIds: array_values((array) $this->input('tags', [])),
            integrationIds: array_values((array) $this->input('integration', [])),
            providers: array_values((array) $this->input('provider', [])),
            from: $this->filled('from') ? $this->date('from')?->utc() : null,
            to: $this->filled('to') ? $this->date('to')?->utc() : null,
            search: $this->filled('q') ? trim($this->string('q')->toString()) : null,
        );
    }

    public function perPage(): int
    {
        return (int) $this->input('per_page', self::DEFAULT_PER_PAGE);
    }
}
