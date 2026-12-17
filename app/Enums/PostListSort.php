<?php

namespace App\Enums;

/**
 * The orderings `GET /api/posts` offers. Every one of them is completed by
 * `id DESC` in CalendarService::list() — a ULID, so unique — because
 * equal dates are the normal case and an ordering that is not total makes
 * LIMIT/OFFSET paging show one group twice and hide another.
 *
 * The `publish_at_*` pair orders by the same date the period filter uses
 * (`publish_date`, or `updated_at` for a dateless draft), so "last 30
 * days, oldest first" never disagrees with itself.
 */
enum PostListSort: string
{
    case PUBLISH_AT_DESC = 'publish_at_desc';
    case PUBLISH_AT_ASC = 'publish_at_asc';
    case UPDATED_AT_DESC = 'updated_at_desc';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
