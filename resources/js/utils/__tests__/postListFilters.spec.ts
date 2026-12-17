import {
    emptyListFilters,
    hasListFilters,
    listFiltersFromQuery,
    listFiltersToParams,
    listFiltersToQuery,
} from '../postListFilters';

// 2026-12-18 12:00 in Chicago (UTC-6 in December).
const NOW = new Date('2026-12-18T18:00:00Z');
const ZONE = 'America/Chicago';

describe('listFiltersFromQuery', () => {
    it('reads every filter from the query string', () => {
        const filters = listFiltersFromQuery({
            period: '30',
            sort: 'publish_at_asc',
            q: 'launch',
            integration: ['a', 'b'],
            provider: 'x',
        });

        expect(filters).toEqual({
            period: '30',
            from: '',
            to: '',
            sort: 'publish_at_asc',
            q: 'launch',
            integrations: ['a', 'b'],
            providers: ['x'],
        });
    });

    it('falls back to the defaults for values it does not know', () => {
        const filters = listFiltersFromQuery({ period: '365', sort: 'bogus', from: 'yesterday', to: '2026-13-45x' });

        expect(filters).toEqual(emptyListFilters());
    });

    it('keeps a custom period with its day keys and drops malformed ones', () => {
        expect(listFiltersFromQuery({ period: 'custom', from: '2026-12-01', to: '2026-12-10' })).toMatchObject({
            period: 'custom',
            from: '2026-12-01',
            to: '2026-12-10',
        });
        expect(listFiltersFromQuery({ period: 'custom', from: 'nope', to: '2026-12-10' })).toMatchObject({ from: '', to: '2026-12-10' });
    });

    it('ignores from/to when the period is not custom', () => {
        expect(listFiltersFromQuery({ period: '7', from: '2026-12-01', to: '2026-12-10' })).toMatchObject({ from: '', to: '' });
    });
});

describe('listFiltersToQuery', () => {
    it('writes nothing for the default state, so the URL stays clean', () => {
        expect(listFiltersToQuery(emptyListFilters())).toEqual({});
    });

    it('round-trips every filter', () => {
        const filters = {
            period: 'custom' as const,
            from: '2026-12-01',
            to: '2026-12-10',
            sort: 'updated_at_desc' as const,
            q: 'launch',
            integrations: ['a', 'b'],
            providers: ['x'],
        };

        expect(listFiltersFromQuery(listFiltersToQuery(filters))).toEqual(filters);
    });
});

describe('listFiltersToParams', () => {
    it('sends nothing for the default state', () => {
        expect(listFiltersToParams(emptyListFilters(), ZONE, NOW)).toEqual({});
    });

    it('turns a preset into whole local days ending today, in the profile timezone', () => {
        const params = listFiltersToParams({ ...emptyListFilters(), period: '7' }, ZONE, NOW);

        // Today (12-18) and the six days before it: 12-12 00:00 to 12-18 23:59:59 Chicago.
        expect(params.from).toBe('2026-12-12T06:00:00.000Z');
        expect(params.to).toBe('2026-12-19T05:59:59.000Z');
    });

    it('uses the profile timezone for "today", not the machine', () => {
        // 02:00 UTC on the 19th is still the 18th in Chicago.
        const params = listFiltersToParams({ ...emptyListFilters(), period: '7' }, ZONE, new Date('2026-12-19T02:00:00Z'));

        expect(params.to).toBe('2026-12-19T05:59:59.000Z');
    });

    it('turns a custom range into its first and last local instants, and allows an open end', () => {
        const both = listFiltersToParams({ ...emptyListFilters(), period: 'custom', from: '2026-12-01', to: '2026-12-10' }, ZONE, NOW);
        expect(both.from).toBe('2026-12-01T06:00:00.000Z');
        expect(both.to).toBe('2026-12-11T05:59:59.000Z');

        const open = listFiltersToParams({ ...emptyListFilters(), period: 'custom', from: '2026-12-01' }, ZONE, NOW);
        expect(open.from).toBe('2026-12-01T06:00:00.000Z');
        expect(open.to).toBeUndefined();
    });

    it('passes the remaining filters through under the names the API uses', () => {
        const params = listFiltersToParams(
            { ...emptyListFilters(), sort: 'publish_at_asc', q: '  launch ', integrations: ['a'], providers: ['x'] },
            ZONE,
            NOW,
        );

        expect(params).toEqual({ sort: 'publish_at_asc', q: 'launch', integration: ['a'], provider: ['x'] });
    });

    it('does not search for a single character, which the API would refuse', () => {
        expect(listFiltersToParams({ ...emptyListFilters(), q: 'a' }, ZONE, NOW)).toEqual({});
    });
});

describe('hasListFilters', () => {
    it('is false for the default state and true as soon as anything narrows it', () => {
        expect(hasListFilters(emptyListFilters())).toBe(false);
        expect(hasListFilters({ ...emptyListFilters(), q: 'xy' })).toBe(true);
        expect(hasListFilters({ ...emptyListFilters(), sort: 'publish_at_asc' })).toBe(false);
        expect(hasListFilters({ ...emptyListFilters(), providers: ['x'] })).toBe(true);
    });

    it('does not count what the request would not send', () => {
        // A custom period with no dates, and a search the API would refuse as too short, narrow nothing.
        expect(hasListFilters({ ...emptyListFilters(), period: 'custom' })).toBe(false);
        expect(hasListFilters({ ...emptyListFilters(), period: 'custom', to: '2026-12-10' })).toBe(true);
        expect(hasListFilters({ ...emptyListFilters(), q: 'a' })).toBe(false);
        expect(hasListFilters({ ...emptyListFilters(), q: 'ab' })).toBe(true);
    });
});
