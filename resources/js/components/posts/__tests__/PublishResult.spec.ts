import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import PublishResult from '../PublishResult.vue';
import { useIntegrationsStore } from '../../../stores/integrations';
import type { PostGroupApi } from '../../editor/types';

/**
 * The screen a settled group opens on: one card per channel saying how
 * that channel went, the release link where the network gave one, and
 * the two things a person does next. It reads `GET /posts/{group}` and
 * the channels store; it adds no endpoint of its own.
 */
const get = vi.fn();
const post = vi.fn();

vi.mock('../../../api/client', () => ({
    api: {
        get: (...args: unknown[]) => get(...args),
        post: (...args: unknown[]) => post(...args),
    },
}));

type Segment = PostGroupApi['posts'][number]['value'][number];

function segment(overrides: Partial<Segment> = {}): Segment {
    return {
        id: 's-1',
        content: 'Launch day',
        media_ids: [],
        order: 0,
        parent_post_id: null,
        state: 'PUBLISHED',
        release_url: 'https://t.me/news/42',
        error: null,
        published_at: '2026-12-17T10:00:00.000000Z',
        ...overrides,
    };
}

function group(channels: Array<{ id: string; value: Segment[] }>, state = 'PUBLISHED'): PostGroupApi {
    return {
        id: 'g-1',
        state,
        publish_date: '2026-12-17T10:00:00.000000Z',
        error: null,
        share_token: null,
        repeat_unit: null,
        repeat_interval: null,
        repeat_until: null,
        repeat_parent_id: null,
        tags: [],
        posts: channels.map((channel) => ({ integration_id: channel.id, settings: {}, value: channel.value })),
        created_at: '2026-12-17T09:00:00.000000Z',
        updated_at: '2026-12-17T10:00:00.000000Z',
    };
}

function seedChannels(): void {
    const store = useIntegrationsStore();
    const base = { picture: null, profile: null, settings: null, customer_name: null, group_name: null, disabled: false, refresh_needed: false, created_at: '', updated_at: '' };
    store.list = [
        { ...base, id: 'int-a', provider_identifier: 'telegram', name: 'Announcements' },
        { ...base, id: 'int-b', provider_identifier: 'bluesky', name: 'Studio Bluesky' },
    ];
    store.providers = [
        { identifier: 'telegram', name: 'Telegram' },
        { identifier: 'bluesky', name: 'Bluesky' },
    ] as typeof store.providers;
}

function respondWith(data: PostGroupApi): void {
    get.mockResolvedValue({ data });
}

function makeRouter() {
    return createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/calendar', name: 'home', component: { template: '<div />' } },
            { path: '/posts/new', name: 'post-create', component: { template: '<div />' } },
            { path: '/posts/:id/edit', name: 'post-edit', component: { template: '<div />' } },
        ],
    });
}

async function mountResult(groupId = 'g-1') {
    const router = makeRouter();
    await router.push('/calendar');
    await router.isReady();

    const w = mount(PublishResult, { props: { groupId }, global: { plugins: [router] } });
    await flushPromises();

    return { w, router };
}

beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    setActivePinia(createPinia());
    seedChannels();
    get.mockReset();
    post.mockReset();
});

afterEach(() => {
    vi.useRealTimers();
});

it('shows one card per channel with the network name and a link to the published post', async () => {
    respondWith(group([{ id: 'int-a', value: [segment()] }]));

    const { w } = await mountResult();

    const cards = w.findAll('[data-test="channel-card"]');
    expect(cards).toHaveLength(1);
    expect(cards[0].text()).toContain('Announcements');
    expect(cards[0].text()).toContain('Published');

    const link = cards[0].get('a[data-test="open-in-network"]');
    expect(link.attributes('href')).toBe('https://t.me/news/42');
    expect(link.text()).toContain('Telegram');
    expect(link.attributes('target')).toBe('_blank');
    expect(link.attributes('rel')).toContain('noopener');
});

it('offers no link, and no error, for a published post whose network gave no address', async () => {
    respondWith(group([{ id: 'int-a', value: [segment({ release_url: null })] }]));

    const { w } = await mountResult();

    expect(w.find('[data-test="open-in-network"]').exists()).toBe(false);
    expect(w.get('[data-test="channel-card"]').text()).toContain('Published');
});

it('says what went wrong on a failed channel and keeps the published channel as it is', async () => {
    respondWith(
        group(
            [
                { id: 'int-a', value: [segment()] },
                { id: 'int-b', value: [segment({ id: 's-2', state: 'ERROR', release_url: null, published_at: null, error: 'Rate limit hit, try again later' })] },
            ],
            'ERROR',
        ),
    );

    const { w } = await mountResult();

    const [ok, failed] = w.findAll('[data-test="channel-card"]');
    expect(ok.text()).toContain('Published');
    expect(failed.text()).toContain('Failed');
    expect(failed.text()).toContain('Rate limit hit, try again later');
    expect(failed.find('a[data-test="open-in-network"]').exists()).toBe(false);
});

it('reports a thread that went out only in part, and links the first segment', async () => {
    respondWith(
        group(
            [
                {
                    id: 'int-b',
                    value: [
                        segment({ id: 's-1', release_url: 'https://bsky.app/profile/a/post/1' }),
                        segment({ id: 's-2', order: 1, state: 'PUBLISHED', release_url: 'https://bsky.app/profile/a/post/2' }),
                        segment({ id: 's-3', order: 2, state: 'ERROR', release_url: null, published_at: null, error: 'Boom' }),
                    ],
                },
            ],
            'ERROR',
        ),
    );

    const { w } = await mountResult();

    const card = w.get('[data-test="channel-card"]');
    expect(card.text()).toContain('2 of 3 parts published');
    expect(card.text()).toContain('Failed');
    expect(card.get('a[data-test="open-in-network"]').attributes('href')).toBe('https://bsky.app/profile/a/post/1');
});

it('keeps a card for a channel that has since been removed', async () => {
    respondWith(group([{ id: 'int-gone', value: [segment()] }]));

    const { w } = await mountResult();

    expect(w.get('[data-test="channel-card"]').text()).toContain('Channel removed');
});

it('makes "New post" the one primary action when everything went out', async () => {
    respondWith(group([{ id: 'int-a', value: [segment()] }]));

    const { w, router } = await mountResult();

    expect(w.find('[data-test="retry"]').exists()).toBe(false);
    await w.get('[data-test="new-post"]').trigger('click');
    await flushPromises();

    expect(router.currentRoute.value.name).toBe('post-create');
});

it('makes "Retry" the primary action when something failed, and a retry settles in place', async () => {
    const failed = group([{ id: 'int-a', value: [segment({ state: 'ERROR', release_url: null, published_at: null, error: 'Boom' })] }], 'ERROR');
    const queued = group([{ id: 'int-a', value: [segment({ state: 'QUEUE', release_url: null, published_at: null })] }], 'QUEUE');
    const done = group([{ id: 'int-a', value: [segment()] }]);
    // The retry answers with the group already back in the queue; only the polling afterwards reads it again.
    get.mockResolvedValueOnce({ data: failed }).mockResolvedValue({ data: done });
    post.mockResolvedValue({ data: queued });

    const { w } = await mountResult();

    expect(w.find('[data-test="new-post"]').exists()).toBe(false);
    await w.get('[data-test="retry"]').trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/posts/g-1/retry');
    expect(w.get('[data-test="channel-card"]').text()).toContain('Queued');

    // Still unsettled: it keeps asking until the group lands somewhere.
    await vi.advanceTimersByTimeAsync(3000);
    await flushPromises();

    expect(w.get('[data-test="channel-card"]').text()).toContain('Published');
    expect(w.find('[data-test="new-post"]').exists()).toBe(true);

    // Settled: no further requests.
    const calls = get.mock.calls.length;
    await vi.advanceTimersByTimeAsync(10000);
    expect(get.mock.calls.length).toBe(calls);
});

it('stops asking for the group once the screen is left', async () => {
    const queued = group([{ id: 'int-a', value: [segment({ state: 'QUEUE', release_url: null, published_at: null })] }], 'QUEUE');
    respondWith(queued);

    const { w } = await mountResult();
    w.unmount();

    const calls = get.mock.calls.length;
    await vi.advanceTimersByTimeAsync(10000);
    expect(get.mock.calls.length).toBe(calls);
});

it('offers "Edit" only for a failed group nothing of which has gone out', async () => {
    respondWith(group([{ id: 'int-a', value: [segment({ state: 'ERROR', release_url: null, published_at: null, error: 'Boom' })] }], 'ERROR'));
    const untouched = await mountResult();
    expect(untouched.w.find('[data-test="edit"]').exists()).toBe(true);

    respondWith(
        group(
            [
                { id: 'int-a', value: [segment()] },
                { id: 'int-b', value: [segment({ id: 's-2', state: 'ERROR', release_url: null, published_at: null, error: 'Boom' })] },
            ],
            'ERROR',
        ),
    );
    const partial = await mountResult();
    expect(partial.w.find('[data-test="edit"]').exists()).toBe(false);
});

it('duplicates the group and opens the copy in the editor', async () => {
    respondWith(group([{ id: 'int-a', value: [segment()] }]));
    post.mockResolvedValue({ data: { id: 'g-2' } });

    const { w, router } = await mountResult();
    await w.get('[data-test="duplicate"]').trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/posts/g-1/duplicate');
    expect(router.currentRoute.value.fullPath).toBe('/posts/g-2/edit');
});

it('shows what was posted: the text, under the cards', async () => {
    respondWith(group([{ id: 'int-a', value: [segment({ content: 'Launch day is here' })] }]));

    const { w } = await mountResult();

    expect(w.get('[data-test="post-content"]').text()).toContain('Launch day is here');
});
