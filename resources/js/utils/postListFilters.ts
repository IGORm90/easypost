import { addDays } from './week';
import { zonedDayKey, zonedInputToUtcIso } from './zonedDateTime';

/**
 * The list view's filters beyond the state tabs, the customer and the
 * tags — the ones `GET /api/posts` grew in the "filters and sorting"
 * step. Three jobs, kept as pure functions so the URL contract is
 * testable without mounting a page:
 *
 *  - read the state from `route.query`, forgiving about anything it does
 *    not recognise (a mistyped link shows the unfiltered list, never an
 *    empty screen or a 422 from the API);
 *  - write it back, omitting every default so a clean list has a clean URL;
 *  - turn it into API parameters, which is where the profile timezone
 *    enters: «last 7 days» means whole days in the viewer's zone.
 */
export type ListPeriod = 'all' | '7' | '30' | '90' | 'custom';
export type ListSort = 'publish_at_desc' | 'publish_at_asc' | 'updated_at_desc';

export const LIST_PERIODS: ListPeriod[] = ['all', '7', '30', '90', 'custom'];
export const LIST_SORTS: ListSort[] = ['publish_at_desc', 'publish_at_asc', 'updated_at_desc'];

/** Shortest search the API accepts (`PostListRequest`). */
const MIN_SEARCH_LENGTH = 2;

export interface ListFilterState {
    period: ListPeriod;
    /** `YYYY-MM-DD`, only meaningful for `custom`; `''` is an open end. */
    from: string;
    to: string;
    /** `''` leaves the choice to the server (drafts by last edit, the rest by date). */
    sort: ListSort | '';
    q: string;
    integrations: string[];
    providers: string[];
}

export interface ListFilterParams {
    from?: string;
    to?: string;
    sort?: ListSort;
    q?: string;
    integration?: string[];
    provider?: string[];
}

type QueryValue = string | null | Array<string | null> | undefined;

export function emptyListFilters(): ListFilterState {
    return { period: 'all', from: '', to: '', sort: '', q: '', integrations: [], providers: [] };
}

function many(value: QueryValue): string[] {
    const items = Array.isArray(value) ? value : [value];

    return items.filter((item): item is string => typeof item === 'string' && item !== '');
}

function one(value: QueryValue): string {
    return many(value)[0] ?? '';
}

function dayKey(value: QueryValue): string {
    const key = one(value);

    return /^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/.test(key) ? key : '';
}

export function listFiltersFromQuery(query: Record<string, QueryValue>): ListFilterState {
    const period = one(query.period) as ListPeriod;
    const sort = one(query.sort) as ListSort;
    const custom = period === 'custom';

    return {
        period: LIST_PERIODS.includes(period) ? period : 'all',
        from: custom ? dayKey(query.from) : '',
        to: custom ? dayKey(query.to) : '',
        sort: LIST_SORTS.includes(sort) ? sort : '',
        q: one(query.q),
        integrations: many(query.integration),
        providers: many(query.provider),
    };
}

/** Only what differs from the default, so the caller can spread it over the route's other params. */
export function listFiltersToQuery(filters: ListFilterState): Record<string, string | string[]> {
    const query: Record<string, string | string[]> = {};

    if (filters.period !== 'all') {
        query.period = filters.period;
    }

    if (filters.period === 'custom') {
        if (filters.from) {
            query.from = filters.from;
        }

        if (filters.to) {
            query.to = filters.to;
        }
    }

    if (filters.sort) {
        query.sort = filters.sort;
    }

    if (filters.q) {
        query.q = filters.q;
    }

    if (filters.integrations.length) {
        query.integration = filters.integrations;
    }

    if (filters.providers.length) {
        query.provider = filters.providers;
    }

    return query;
}

/** The first instant of a local day, and the last whole second of it, as UTC ISO strings. */
function startOfDay(key: string, timeZone: string): string {
    return zonedInputToUtcIso(`${key}T00:00`, timeZone);
}

function endOfDay(key: string, timeZone: string): string {
    // zonedInputToUtcIso reads "HH:mm" and drops seconds, so the last
    // minute is converted and the remaining 59 s added back: the API's
    // `to` is inclusive, and midnight of the next day must stay outside it.
    return new Date(new Date(zonedInputToUtcIso(`${key}T23:59`, timeZone)).getTime() + 59_000).toISOString();
}

export function listFiltersToParams(filters: ListFilterState, timeZone: string, now: Date): ListFilterParams {
    const params: ListFilterParams = {};

    if (['7', '30', '90'].includes(filters.period)) {
        const today = zonedDayKey(now.toISOString(), timeZone);

        params.from = startOfDay(addDays(today, 1 - Number(filters.period)), timeZone);
        params.to = endOfDay(today, timeZone);
    } else if (filters.period === 'custom') {
        if (filters.from) {
            params.from = startOfDay(filters.from, timeZone);
        }

        if (filters.to) {
            params.to = endOfDay(filters.to, timeZone);
        }
    }

    if (filters.sort) {
        params.sort = filters.sort;
    }

    const q = filters.q.trim();

    if (q.length >= MIN_SEARCH_LENGTH) {
        params.q = q;
    }

    if (filters.integrations.length) {
        params.integration = filters.integrations;
    }

    if (filters.providers.length) {
        params.provider = filters.providers;
    }

    return params;
}

/**
 * Whether anything narrows the list — judged by what the request would
 * actually send, so a custom period with no dates, or a one-character
 * search the API refuses, does not turn a plain empty list into a
 * "nothing found" one. Sorting only reorders, so it does not count.
 */
export function hasListFilters(filters: ListFilterState): boolean {
    const customPeriod = filters.period === 'custom' && (filters.from !== '' || filters.to !== '');

    return (
        customPeriod ||
        ['7', '30', '90'].includes(filters.period) ||
        filters.q.trim().length >= MIN_SEARCH_LENGTH ||
        filters.integrations.length > 0 ||
        filters.providers.length > 0
    );
}
