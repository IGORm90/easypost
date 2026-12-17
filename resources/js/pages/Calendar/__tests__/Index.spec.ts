import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { usePostsStore } from '../../../stores/posts';
import type { PostListRow } from '../../../stores/posts';
import CalendarIndex from '../Index.vue';
import TagFilter from '../../../components/calendar/TagFilter.vue';
import TagManager from '../../../components/tags/TagManager.vue';
import ViewSwitcher from '../../../components/calendar/ViewSwitcher.vue';
import DisplayModeSwitcher from '../../../components/calendar/DisplayModeSwitcher.vue';
import ListFilters from '../../../components/calendar/ListFilters.vue';
import StateFilter from '../../../components/calendar/StateFilter.vue';
import PostList from '../../../components/calendar/PostList.vue';
import ChannelLanes from '../../../components/calendar/ChannelLanes.vue';
import CalendarStats from '../../../components/calendar/CalendarStats.vue';
import { emptyListFilters } from '../../../utils/postListFilters';
import en from '../../../i18n/en.json';

const get = vi.fn();

vi.mock('../../../api/client', () => ({
    api: {
        get: (...args: unknown[]) => get(...args),
        post: vi.fn(),
        put: vi.fn(),
        patch: vi.fn(),
        delete: vi.fn(),
    },
}));

// Same reasoning as the media page spec: AppLayout drags in the whole
// app chrome, and CalendarGrid drags in FullCalendar, which happy-dom
// cannot render. This spec is about the tag-management seam.
vi.mock('../../../layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));
vi.mock('../../../components/calendar/CalendarGrid.vue', () => ({
    default: { template: '<div />' },
}));
vi.mock('../../../components/calendar/PublishErrorBanner.vue', () => ({
    default: { name: 'PublishErrorBanner', template: '<div />' },
}));

function tag(id: string, name: string) {
    return { id, name, color: '#0F726B', post_groups_count: 0 };
}

beforeEach(() => {
    setActivePinia(createPinia());
    get.mockReset();
    get.mockImplementation((url: string) => {
        if (url === '/tags') {
            return Promise.resolve({ data: [tag('t-1', 'Launch'), tag('t-2', 'Promo')] });
        }

        // GET /api/posts is the one endpoint here that answers with a
        // paginated envelope rather than a bare array — mirroring it
        // matters, because the store reads `data.meta` to decide whether
        // another page exists.
        if (url === '/posts') {
            return Promise.resolve({ data: { data: [], meta: { current_page: 1, last_page: 1 } } });
        }

        return Promise.resolve({ data: [] });
    });
});

/*
 * The page reads and writes `?mode=`/`?state=` (Block 2), so it now needs
 * a real router — `test-setup.ts` installs i18n globally but nothing
 * else, and `useRoute()` returns undefined without one. A memory router,
 * not the app's: this spec is about the page, not about navigation.
 */
function makeRouter() {
    return createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/', name: 'home', component: { template: '<div />' } },
            { path: '/posts/new', name: 'post-create', component: { template: '<div />' } },
            { path: '/posts/:id/edit', name: 'post-edit', component: { template: '<div />' } },
            { path: '/posts/:id/result', name: 'post-result', component: { template: '<div />' } },
        ],
    });
}

async function mountPage(query: Record<string, string> = {}) {
    const router = makeRouter();
    await router.push({ path: '/', query });
    await router.isReady();

    const w = mount(CalendarIndex, { global: { plugins: [router], stubs: { teleport: true } } });
    await flushPromises();

    return { w, router };
}

it('offers a way into tag management from the calendar', async () => {
    const { w } = await mountPage();

    expect(w.findComponent(TagManager).exists()).toBe(true);
});

/*
 * The filter is a list of ids, and the tags behind them can be deleted
 * from the very modal this page opens. Left alone, the calendar would go
 * on filtering by an id that no longer exists and show an empty month
 * with nothing on screen explaining why.
 */
it('drops a deleted tag from the active filter when the tag list comes back without it', async () => {
    const { w } = await mountPage();

    w.findComponent(TagFilter).vm.$emit('update:modelValue', ['t-1', 't-2']);
    await flushPromises();
    expect(w.findComponent(TagFilter).props('modelValue')).toEqual(['t-1', 't-2']);

    get.mockImplementation((url: string) => {
        if (url === '/tags') {
            return Promise.resolve({ data: [tag('t-1', 'Launch')] });
        }

        return Promise.resolve({ data: [] });
    });

    w.findComponent(TagManager).vm.$emit('changed');
    await flushPromises();

    expect(w.findComponent(TagFilter).props('modelValue')).toEqual(['t-1']);
});

/*
 * Block 2: the grid/list toggle.
 */
it('keeps the grid one click away, with no list and no state filter in sight', async () => {
    const { w } = await mountPage({ mode: 'grid' });

    expect(w.findComponent(PostList).exists()).toBe(false);
    expect(w.findComponent(StateFilter).exists()).toBe(false);
    expect(w.findComponent(ViewSwitcher).exists()).toBe(true);
});

it('swaps the grid for the list, and hides the controls that only mean something for a grid', async () => {
    const { w } = await mountPage();

    w.findComponent(DisplayModeSwitcher).vm.$emit('update:modelValue', 'list');
    await flushPromises();

    expect(w.findComponent(PostList).exists()).toBe(true);
    expect(w.findComponent(StateFilter).exists()).toBe(true);
    // Month/week/day is a zoom level of the grid, and the error banner is
    // scoped to the range the (now unmounted) grid last reported.
    expect(w.findComponent(ViewSwitcher).exists()).toBe(false);
    expect(w.findComponent({ name: 'PublishErrorBanner' }).exists()).toBe(false);
});

it('requests the list from the API when the list is shown', async () => {
    const { w } = await mountPage();
    get.mockClear();

    w.findComponent(DisplayModeSwitcher).vm.$emit('update:modelValue', 'list');
    await flushPromises();

    expect(get).toHaveBeenCalledWith('/posts', expect.objectContaining({ params: expect.objectContaining({ page: 1 }) }));
});

it('puts the mode and the state filter in the query string, so the link can be forwarded', async () => {
    const { w, router } = await mountPage();

    w.findComponent(DisplayModeSwitcher).vm.$emit('update:modelValue', 'list');
    await flushPromises();
    expect(router.currentRoute.value.query.mode).toBe('list');

    w.findComponent(StateFilter).vm.$emit('update:modelValue', 'ERROR');
    await flushPromises();
    expect(router.currentRoute.value.query.state).toBe('ERROR');
});

it('opens straight into the filtered list when the URL says so', async () => {
    const { w } = await mountPage({ mode: 'list', state: 'ERROR' });

    expect(w.findComponent(PostList).exists()).toBe(true);
    expect(w.findComponent(StateFilter).props('modelValue')).toBe('ERROR');
    expect(get).toHaveBeenCalledWith('/posts', expect.objectContaining({ params: expect.objectContaining({ state: 'ERROR' }) }));
});

it('falls back to sane defaults instead of an empty screen when the query is nonsense', async () => {
    const { w } = await mountPage({ mode: 'gallery', state: 'WHATEVER' });

    expect(w.findComponent(PostList).exists()).toBe(false);
    expect(w.findComponent(ChannelLanes).exists()).toBe(true);
});

/*
 * «Кобальт»: the week-by-channel lanes are the calendar's home view. The
 * lanes page through whole weeks themselves (FullCalendar is not mounted),
 * so the page owns the range — Monday 00:00 to the next Monday 00:00 in
 * the profile's timezone. No user is signed in here, so that zone is UTC.
 */
describe('the channel lanes', () => {
    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date('2026-11-11T10:00:00Z')); // a Wednesday
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    function calendarCalls(): unknown[] {
        return get.mock.calls.filter(([url]) => url === '/calendar').map(([, options]) => (options as { params: unknown }).params);
    }

    it('opens on the lanes for the current week, with every channel loaded', async () => {
        const { w } = await mountPage();

        expect(w.findComponent(ChannelLanes).exists()).toBe(true);
        expect(w.findComponent(ChannelLanes).props('days')[0]).toBe('2026-11-09');
        expect(w.findComponent(ViewSwitcher).exists()).toBe(false);
        expect(calendarCalls()).toContainEqual(expect.objectContaining({ from: '2026-11-09T00:00:00.000Z', to: '2026-11-16T00:00:00.000Z' }));
        expect(get).toHaveBeenCalledWith('/integrations');
    });

    it('pages to the next week and back to this one', async () => {
        const { w } = await mountPage();

        await w.get('[data-test="week-next"]').trigger('click');
        await flushPromises();
        expect(calendarCalls().at(-1)).toEqual(expect.objectContaining({ from: '2026-11-16T00:00:00.000Z' }));

        await w.get('[data-test="week-today"]').trigger('click');
        await flushPromises();
        expect(calendarCalls().at(-1)).toEqual(expect.objectContaining({ from: '2026-11-09T00:00:00.000Z' }));
    });

    it('shows the counters over the lanes and the grid, but not over the list', async () => {
        expect((await mountPage()).w.findComponent(CalendarStats).exists()).toBe(true);
        expect((await mountPage({ mode: 'grid' })).w.findComponent(CalendarStats).exists()).toBe(true);
        expect((await mountPage({ mode: 'list' })).w.findComponent(CalendarStats).exists()).toBe(false);
    });
});

/*
 * A failed load empties nothing — it just fails. Rendering the list's
 * empty state underneath the error toast would state as fact ("No
 * drafts") something the page has no idea about, which is worse than
 * saying nothing.
 */
it('does not claim the list is empty when the load failed', async () => {
    const { w } = await mountPage();

    get.mockImplementation((url: string) => {
        if (url === '/posts') {
            return Promise.reject(new Error('network'));
        }

        return Promise.resolve({ data: [] });
    });

    w.findComponent(DisplayModeSwitcher).vm.$emit('update:modelValue', 'list');
    await flushPromises();

    expect(w.text()).toContain('Could not load the list of posts.');
    expect(w.findComponent(PostList).exists()).toBe(false);
});

/*
 * Block 4. With lazy generation there is only ever ONE future occurrence
 * of a series, so deleting it is not "removing one of many" — it ends the
 * series outright, and nothing else on screen would say so afterwards.
 */
it('warns that deleting the pending occurrence ends the whole series', async () => {
    const confirm = vi.fn(() => false);
    Object.defineProperty(window, 'confirm', { value: confirm, writable: true, configurable: true });

    get.mockImplementation((url: string) => {
        if (url === '/tags') return Promise.resolve({ data: [] });
        if (url === '/posts') {
            return Promise.resolve({
                data: {
                    data: [
                        {
                            id: 'group-r',
                            state: 'QUEUE',
                            publish_date: '2026-08-20T09:00:00.000000Z',
                            share_token: null,
                            repeats: true,
                            preview: 'weekly',
                            channels: [],
                            tags: [],
                            comments_count: 0,
                        },
                    ],
                    meta: { current_page: 1, last_page: 1 },
                },
            });
        }
        return Promise.resolve({ data: [] });
    });

    const { w } = await mountPage({ mode: 'list' });

    w.findComponent(PostList).vm.$emit('remove', 'group-r');
    await flushPromises();

    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('stops the series'));
});

it('asks the ordinary question for a post that does not repeat', async () => {
    const confirm = vi.fn(() => false);
    Object.defineProperty(window, 'confirm', { value: confirm, writable: true, configurable: true });

    get.mockImplementation((url: string) => {
        if (url === '/tags') return Promise.resolve({ data: [] });
        if (url === '/posts') {
            return Promise.resolve({
                data: {
                    data: [
                        {
                            id: 'group-o',
                            state: 'QUEUE',
                            publish_date: '2026-08-20T09:00:00.000000Z',
                            share_token: null,
                            repeats: false,
                            preview: 'one-off',
                            channels: [],
                            tags: [],
                            comments_count: 0,
                        },
                    ],
                    meta: { current_page: 1, last_page: 1 },
                },
            });
        }
        return Promise.resolve({ data: [] });
    });

    const { w } = await mountPage({ mode: 'list' });

    w.findComponent(PostList).vm.$emit('remove', 'group-o');
    await flushPromises();

    expect(confirm).toHaveBeenCalledWith(expect.not.stringContaining('stops the series'));
});

/*
 * The editor moved off this page onto its own (/posts/new,
 * /posts/:id/edit), so the calendar only navigates there — it no longer
 * hosts a modal composer of its own.
 */
it('opens the post editor page for a new post', async () => {
    const { w, router } = await mountPage();

    await w.findAll('button').find((button) => button.text() === en.calendar.newPost)!.trigger('click');
    await flushPromises();

    expect(router.currentRoute.value.name).toBe('post-create');
});

it('opens the post editor page for the post a card was clicked on', async () => {
    const { w, router } = await mountPage({ mode: 'list' });

    w.findComponent(PostList).vm.$emit('edit', 'group-7');
    await flushPromises();

    expect(router.currentRoute.value.name).toBe('post-edit');
    expect(router.currentRoute.value.params.id).toBe('group-7');
});

function listRow(id: string, state: string): PostListRow {
    return { id, state, publish_date: '2026-12-17T10:00:00.000000Z', share_token: null, repeats: false, preview: 'x', channels: [], tags: [], comments_count: 0 };
}

/*
 * A group that has gone out (or failed) is answered by its result screen,
 * not by an editor that can no longer change it. A draft, a scheduled post
 * and a post still on its way keep opening the editor.
 */
it.each([['PUBLISHED'], ['ERROR']])('opens the result screen for a %s post', async (state) => {
    const { w, router } = await mountPage({ mode: 'list' });
    usePostsStore().list = [listRow('group-9', state)];

    w.findComponent(PostList).vm.$emit('edit', 'group-9');
    await flushPromises();

    expect(router.currentRoute.value.name).toBe('post-result');
    expect(router.currentRoute.value.params.id).toBe('group-9');
});

it.each([['DRAFT'], ['SCHEDULED'], ['QUEUE']])('keeps opening the editor for a %s post', async (state) => {
    const { w, router } = await mountPage({ mode: 'list' });
    usePostsStore().list = [listRow('group-9', state)];

    w.findComponent(PostList).vm.$emit('edit', 'group-9');
    await flushPromises();

    expect(router.currentRoute.value.name).toBe('post-edit');
});

/*
 * The list's second row of filters: channel, network, period, sort and
 * search. Like `mode` and `state` they live in the URL, so a filtered
 * list is a link that can be forwarded.
 */
describe('the list filters', () => {
    function postsCalls() {
        return get.mock.calls.filter(([url]) => url === '/posts');
    }

    it('shows them in the list only', async () => {
        expect((await mountPage({ mode: 'list' })).w.findComponent(ListFilters).exists()).toBe(true);
        expect((await mountPage({ mode: 'grid' })).w.findComponent(ListFilters).exists()).toBe(false);
    });

    it('opens the list already filtered when the URL says so, and asks the API for exactly that', async () => {
        const { w } = await mountPage({ mode: 'list', provider: 'x', integration: 'a', sort: 'publish_at_asc', q: 'launch', period: '30' });

        expect(w.findComponent(ListFilters).props('modelValue')).toMatchObject({
            period: '30',
            sort: 'publish_at_asc',
            q: 'launch',
            integrations: ['a'],
            providers: ['x'],
        });

        const params = postsCalls()[0][1].params;
        expect(params).toMatchObject({ page: 1, sort: 'publish_at_asc', q: 'launch', integration: ['a'], provider: ['x'] });
        // «Last 30 days» became whole days for the API, not a preset name.
        expect(params.from).toMatch(/T00:00:00\.000Z$/);
        expect(params.to).toMatch(/T23:59:59\.000Z$/);
        expect(params.period).toBeUndefined();
    });

    it('writes a changed filter to the URL and reloads the list from its first page', async () => {
        const { w, router } = await mountPage({ mode: 'list' });
        get.mockClear();

        w.findComponent(ListFilters).vm.$emit('update:modelValue', { ...emptyListFilters(), providers: ['x'], sort: 'updated_at_desc' });
        await flushPromises();

        expect(router.currentRoute.value.query).toMatchObject({ mode: 'list', provider: ['x'], sort: 'updated_at_desc' });
        expect(postsCalls()).toHaveLength(1);
        expect(postsCalls()[0][1].params).toMatchObject({ page: 1, provider: ['x'], sort: 'updated_at_desc' });
    });

    it('waits for a pause in typing before searching', async () => {
        vi.useFakeTimers();

        try {
            const { w, router } = await mountPage({ mode: 'list' });
            get.mockClear();

            w.findComponent(ListFilters).vm.$emit('update:modelValue', { ...emptyListFilters(), q: 'la' });
            w.findComponent(ListFilters).vm.$emit('update:modelValue', { ...emptyListFilters(), q: 'launch' });
            await vi.advanceTimersByTimeAsync(299);
            expect(postsCalls()).toHaveLength(0);

            await vi.advanceTimersByTimeAsync(1);
            await flushPromises();
            expect(postsCalls()).toHaveLength(1);
            expect(postsCalls()[0][1].params.q).toBe('launch');
            expect(router.currentRoute.value.query.q).toBe('launch');
        } finally {
            vi.useRealTimers();
        }
    });

    it('resets every filter — the tabs, the customer, the tags and these — in one go', async () => {
        const { w, router } = await mountPage({ mode: 'list', state: 'DRAFT', q: 'launch', provider: 'x' });
        w.findComponent(TagFilter).vm.$emit('update:modelValue', ['t-1']);
        await flushPromises();
        get.mockClear();

        w.findComponent(ListFilters).vm.$emit('reset');
        await flushPromises();

        expect(router.currentRoute.value.query).toEqual({ mode: 'list' });
        expect(w.findComponent(StateFilter).props('modelValue')).toBe('all');
        expect(w.findComponent(TagFilter).props('modelValue')).toEqual([]);
        expect(postsCalls().at(-1)?.[1].params.tags).toBeUndefined();
    });

    it('lets the list explain an empty state only while the status tab is the sole filter', async () => {
        const { w } = await mountPage({ mode: 'list', state: 'DRAFT' });
        expect(w.findComponent(PostList).props('filtered')).toBe(false);

        w.findComponent(ListFilters).vm.$emit('update:modelValue', { ...emptyListFilters(), q: 'launch' });
        await flushPromises();
        expect(w.findComponent(PostList).props('filtered')).toBe(true);
    });

    it('offers the channels the organization has, and only the networks among them', async () => {
        get.mockImplementation((url: string) => {
            if (url === '/integrations') {
                return Promise.resolve({
                    data: [
                        { id: 'a', name: 'A', provider_identifier: 'x', picture: null, disabled: false },
                        { id: 'b', name: 'B', provider_identifier: 'x', picture: null, disabled: true },
                        { id: 'c', name: 'C', provider_identifier: 'y', picture: null, disabled: false },
                    ],
                });
            }

            if (url === '/posts') {
                return Promise.resolve({ data: { data: [], meta: { current_page: 1, last_page: 1 } } });
            }

            return Promise.resolve({ data: [] });
        });

        const { w } = await mountPage({ mode: 'list' });

        // A disabled channel can still hold old posts, so it stays filterable.
        expect(w.findComponent(ListFilters).props('channels').map((c: { id: string }) => c.id)).toEqual(['a', 'b', 'c']);
        expect(w.findComponent(ListFilters).props('providers').map((p: { id: string }) => p.id)).toEqual(['x', 'y']);
    });

    it('follows the URL when it changes under the page — the Drafts shortcut, Back and Forward', async () => {
        // On the calendar itself: the same route, so the page is not remounted.
        const { w, router } = await mountPage();
        expect(w.findComponent(ListFilters).exists()).toBe(false);
        get.mockClear();

        await router.push({ path: '/', query: { mode: 'list', state: 'DRAFT' } });
        await flushPromises();

        expect(w.findComponent(PostList).exists()).toBe(true);
        expect(w.findComponent(StateFilter).props('modelValue')).toBe('DRAFT');
        expect(postsCalls()).toHaveLength(1);
        expect(postsCalls()[0][1].params.state).toBe('DRAFT');

        await router.push({ path: '/', query: { mode: 'list', state: 'DRAFT', q: 'launch', provider: 'x' } });
        await flushPromises();

        expect(w.findComponent(ListFilters).props('modelValue')).toMatchObject({ q: 'launch', providers: ['x'] });

        router.back();
        await flushPromises();

        expect(w.findComponent(ListFilters).props('modelValue')).toMatchObject({ q: '', providers: [] });
    });

    it('applies a reset at once, not after the search debounce, even when the tab is already "all"', async () => {
        vi.useFakeTimers();

        try {
            const { w, router } = await mountPage({ mode: 'list', q: 'launch' });
            get.mockClear();

            w.findComponent(ListFilters).vm.$emit('reset');
            await flushPromises();

            expect(router.currentRoute.value.query).toEqual({ mode: 'list' });
            expect(postsCalls()).toHaveLength(1);
            expect(postsCalls()[0][1].params.q).toBeUndefined();
        } finally {
            vi.useRealTimers();
        }
    });
});

