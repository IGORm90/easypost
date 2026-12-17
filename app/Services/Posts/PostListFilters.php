<?php

namespace App\Services\Posts;

use App\Enums\PostListSort;
use App\Enums\PostState;
use Carbon\CarbonInterface;

/**
 * Everything `GET /api/posts` can narrow or order by, carried as one value
 * so CalendarService::list() does not grow a positional parameter per
 * filter. Built by PostListRequest::filters(); nothing here is validated
 * again — the request already did that.
 */
final readonly class PostListFilters
{
    /**
     * @param  list<string>  $tagIds
     * @param  list<string>  $integrationIds
     * @param  list<string>  $providers
     */
    public function __construct(
        public PostListSort $sort,
        public ?PostState $state = null,
        public ?string $customer = null,
        public array $tagIds = [],
        public array $integrationIds = [],
        public array $providers = [],
        public ?CarbonInterface $from = null,
        public ?CarbonInterface $to = null,
        public ?string $search = null,
    ) {}
}
