import { mount } from '@vue/test-utils';
import PostList from '../PostList.vue';
import { i18n } from '../../../i18n';
import type { PostListRow } from '../../../stores/posts';

function row(overrides: Partial<PostListRow> = {}): PostListRow {
    return {
        id: 'group-1',
        state: 'QUEUE',
        publish_date: '2026-08-20T09:00:00.000000Z',
        share_token: null,
        preview: 'Launch announcement',
        channels: [{ id: 'int-1', provider_identifier: 'telegram', name: 'Team channel', picture: null, release_url: null }],
        tags: [],
        comments_count: 0,
        repeats: false,
        ...overrides,
    };
}

beforeEach(() => {
    i18n.global.locale.value = 'en';
});

function mountList(rows: PostListRow[], timezone = 'UTC') {
    return mount(PostList, {
        props: { entries: rows, timezone, stateFilter: 'all' },
        global: { plugins: [i18n] },
    });
}

/*
 * The runner's TZ is pinned to America/Chicago, so a component grouping
 * by the browser's own day would put this 23:30Z post under 2026-08-20
 * and pass a naive assertion. Sydney is +10, which makes the correct
 * answer a different date from both UTC and Chicago.
 */
it('groups rows by the day they fall on in the viewer timezone', () => {
    const w = mountList(
        [
            row({ id: 'a', publish_date: '2026-08-20T23:30:00.000000Z' }),
            row({ id: 'b', publish_date: '2026-08-21T02:00:00.000000Z' }),
        ],
        'Australia/Sydney',
    );

    // Both instants are the 21st in Sydney — one heading, two rows.
    const headings = w.findAll('[data-test="day-heading"]');
    expect(headings).toHaveLength(1);
    expect(headings[0].text()).toContain('21');
    expect(w.findAll('[data-test="post-row"]')).toHaveLength(2);
});

it('names the state in text, not only in colour', () => {
    const w = mountList([row({ state: 'PUBLISHED' })]);

    expect(w.text()).toContain('Published');
});

it('offers no delete action on a published row', async () => {
    const published = mountList([row({ state: 'PUBLISHED' })]);
    await published.get('[aria-haspopup="menu"]').trigger('click');
    expect(published.text()).not.toContain('Remove');

    const scheduled = mountList([row({ state: 'QUEUE' })]);
    await scheduled.get('[aria-haspopup="menu"]').trigger('click');
    expect(scheduled.text()).toContain('Remove');
});

it('emits edit with the group id when a row is clicked', async () => {
    const w = mountList([row()]);

    await w.get('[data-test="post-row"] button').trigger('click');

    expect(w.emitted('edit')?.[0]).toEqual(['group-1']);
});

it('shows the channel names and the comment count', () => {
    const w = mountList([
        row({
            comments_count: 3,
            channels: [
                { id: 'int-1', provider_identifier: 'telegram', name: 'Team channel', picture: null, release_url: null },
                { id: 'int-2', provider_identifier: 'bluesky', name: 'Public feed', picture: null, release_url: null },
            ],
        }),
    ]);

    expect(w.text()).toContain('Team channel');
    expect(w.text()).toContain('Public feed');
    expect(w.text()).toContain('3');
});

it('explains an empty result in terms of the filter that produced it', () => {
    const drafts = mount(PostList, {
        props: { entries: [], timezone: 'UTC', stateFilter: 'DRAFT' },
        global: { plugins: [i18n] },
    });
    expect(drafts.text()).toContain('No drafts');

    const everything = mount(PostList, {
        props: { entries: [], timezone: 'UTC', stateFilter: 'all' },
        global: { plugins: [i18n] },
    });
    expect(everything.text()).toContain('No posts yet');
});

it('survives a row that lost its publish date instead of rendering an invalid day', () => {
    const w = mountList([row({ publish_date: null })]);

    expect(w.findAll('[data-test="post-row"]')).toHaveLength(1);
    expect(w.text()).toContain('No date');
    expect(w.text()).not.toContain('Invalid');
});

// Block 4, color.md §4: the same rule the share indicator follows — a
// repeating post is marked by an icon AND real text, never by colour.
it('marks a repeating post with text beside an icon, not with colour', () => {
    const repeating = mountList([row({ repeats: true })]);
    const plain = mountList([row()]);

    expect(repeating.text()).toContain('Repeating post');
    expect(plain.text()).not.toContain('Repeating post');
    expect(repeating.findAll('svg').length).toBeGreaterThan(plain.findAll('svg').length);
});

/*
 * An explanation of why a status tab is empty ("No drafts. Anything you
 * start without scheduling lands here.") is only true while that tab is
 * the whole story. With a search or a channel on top, an empty list means
 * "nothing matched", and the way out is to relax the filters.
 */
it('says nothing was found, and offers a reset, when other filters are narrowing an empty list', async () => {
    const w = mount(PostList, {
        props: { entries: [], timezone: 'UTC', stateFilter: 'DRAFT', filtered: true },
        global: { plugins: [i18n] },
    });

    expect(w.text()).toContain('Nothing found');
    expect(w.text()).not.toContain('No drafts');

    await w.get('[data-test="reset-filters"]').trigger('click');
    expect(w.emitted('reset')).toHaveLength(1);
});

it('offers no reset when the empty state is the plain explanation', () => {
    const w = mount(PostList, {
        props: { entries: [], timezone: 'UTC', stateFilter: 'DRAFT' },
        global: { plugins: [i18n] },
    });

    expect(w.find('[data-test="reset-filters"]').exists()).toBe(false);
});

/*
 * A published row links straight to the post on its network, one link per
 * channel that gave an address. It never invents one: a channel without
 * a link (a private chat, a network that has none) simply has no icon.
 */
describe('the link to the post on its network', () => {
    const channel = (id: string, name: string, releaseUrl: string | null) => ({ id, provider_identifier: 'telegram', name, picture: null, release_url: releaseUrl });

    it('shows one link per channel that has an address, opening in a new tab', () => {
        const w = mountList([
            row({ state: 'PUBLISHED', channels: [channel('a', 'News', 'https://t.me/news/42'), channel('b', 'Private', null)] }),
        ]);

        const links = w.findAll('a[data-test="release-link"]');
        expect(links).toHaveLength(1);
        expect(links[0].attributes('href')).toBe('https://t.me/news/42');
        expect(links[0].attributes('target')).toBe('_blank');
        expect(links[0].attributes('rel')).toContain('noopener');
        // Icon-only, so the name is real text for a screen reader.
        expect(links[0].text()).toContain('News');
    });

    it('shows none on a row that has not published', () => {
        const w = mountList([row({ state: 'QUEUE', channels: [channel('a', 'News', 'https://t.me/news/42')] })]);

        expect(w.find('a[data-test="release-link"]').exists()).toBe(false);
    });
});
