import { mount, flushPromises } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import PostEditor from '../PostEditor.vue';
import { useAuthStore } from '../../../stores/auth';
import { useNoticeStore } from '../../../stores/notice';
import type { Integration, Provider } from '../../../stores/integrations';
import type { PostGroupApi } from '../types';
import ChannelPicker from '../ChannelPicker.vue';
import TagManager from '../../tags/TagManager.vue';
import TagFilter from '../../calendar/TagFilter.vue';
import MediaPicker from '../../media/MediaPicker.vue';
import en from '../../../i18n/en.json';

const get = vi.fn();
const post = vi.fn();
const put = vi.fn();

vi.mock('../../../api/client', () => ({
    api: {
        get: (...args: unknown[]) => get(...args),
        post: (...args: unknown[]) => post(...args),
        put: (...args: unknown[]) => put(...args),
    },
}));

function bluesky(): Integration {
    return {
        id: 'int-1',
        provider_identifier: 'bluesky',
        name: 'My Bluesky',
        picture: null,
        profile: null,
        settings: null,
        customer_name: null,
        group_name: null,
        disabled: false,
        refresh_needed: false,
        created_at: '',
        updated_at: '',
    };
}

function blueskyProvider(): Provider {
    return {
        identifier: 'bluesky',
        name: 'Bluesky',
        auth_type: 'oauth',
        auth_fields: [],
        settings_fields: [],
        post_settings: [],
        capabilities: {
            maxCharacters: 300,
            maxImages: 4,
            maxVideos: 1,
            supportsThreads: true,
            supportsScheduling: true,
            allowedMimeTypes: ['image/png'],
            maxFileSizeBytes: 5_000_000,
            allowsMixedMedia: false,
            maxThreadLength: 25,
            supportedMarks: [],
            requiresMedia: false,
            requiresAltText: false,
        },
    };
}

function axiosError(status: number, data: unknown = {}) {
    return { isAxiosError: true, response: { status, data } };
}

function groupApi(overrides: Partial<PostGroupApi> = {}): PostGroupApi {
    return {
        id: 'group-b',
        state: 'DRAFT',
        publish_date: null,
        error: null,
        share_token: null,
        repeat_unit: null,
        repeat_interval: null,
        repeat_until: null,
        repeat_parent_id: null,
        tags: [],
        posts: [
            {
                integration_id: 'int-1',
                settings: {},
                value: [
                    {
                        id: 'post-1',
                        content: "group B's own text",
                        media_ids: [],
                        order: 0,
                        parent_post_id: null,
                        state: 'DRAFT',
                        release_url: null,
                        error: null,
                        published_at: null,
                    },
                ],
            },
        ],
        created_at: '',
        updated_at: '',
        ...overrides,
    };
}

let groupFixtures: Record<string, PostGroupApi> = {};
/** What `GET /me/preferences` answers; a spec sets the keys it cares about. */
let preferenceFixture: Record<string, unknown> = {};

beforeEach(() => {
    setActivePinia(createPinia());
    get.mockReset();
    post.mockReset();
    put.mockReset();
    groupFixtures = { 'group-b': groupApi() };
    preferenceFixture = {
        'editor.remembered_channels': { enabled: false, integration_ids: [] },
        'editor.schedule_mode': 'at',
    };
    // A write answers with the value it was given, the way the server does when it has nothing to normalise.
    put.mockImplementation((url: string, body: { value: unknown }) =>
        url.startsWith('/me/preferences/') ? Promise.resolve({ data: { key: url.replace('/me/preferences/', ''), value: body.value } }) : Promise.reject(new Error(`unexpected PUT ${url}`)),
    );

    get.mockImplementation((url: string) => {
        if (url === '/integrations') return Promise.resolve({ data: [bluesky()] });
        if (url === '/providers') return Promise.resolve({ data: [blueskyProvider()] });
        if (url === '/sets') return Promise.resolve({ data: [] });
        if (url === '/me/preferences') return Promise.resolve({ data: preferenceFixture });
        // «В очередь»: the nearest-slot hint the schedule card asks for.
        if (url === '/posts/find-slot') return Promise.resolve({ data: { publish_date: '2026-08-20T09:00:00+00:00' } });
        if (url === '/signatures') return Promise.resolve({ data: [] });
        if (url === '/tags') return Promise.resolve({ data: [] });
        // Task 1.6: the comment thread mounts alongside an existing
        // group and reads its own endpoint. Answered before the group
        // branch below, which would otherwise treat
        // `/posts/group-b/comments` as a group id.
        if (url.startsWith('/posts/') && url.endsWith('/comments')) return Promise.resolve({ data: [] });
        if (url.startsWith('/posts/')) {
            const id = url.replace('/posts/', '');
            const fixture = groupFixtures[id];
            return fixture ? Promise.resolve({ data: fixture }) : Promise.reject(new Error(`no fixture for ${url}`));
        }
        return Promise.reject(new Error(`unexpected GET ${url}`));
    });
});

async function mountReady() {
    // Share and tag dialogs render through <Teleport to="body">; stubbing Teleport
    // keeps its content inline in the wrapper's own tree so plain
    // wrapper.find()/get() can reach it, instead of it landing in the
    // real document.body outside the component tree VTU walks.
    const w = mount(PostEditor, {
        props: { groupId: null },
        global: { stubs: { teleport: true } },
    });
    await flushPromises();
    return w;
}

async function selectChannelAndType(w: Awaited<ReturnType<typeof mountReady>>, text: string) {
    await w.get('[data-test="channel-toggle"]').trigger('click');
    await w.get('#composer-segment-0').setValue(text);
    await flushPromises();
}

/** Variant A: "now / at a time / draft" is one choice in the publication card, then one primary button. */
async function chooseMode(w: Awaited<ReturnType<typeof mountReady>>, label: string) {
    const button = w.get('[data-test="publish-mode"]').findAll('button').find((b) => b.text() === label);
    await button!.trigger('click');
}

/** Opens one of the post-settings chips under the text (texts per channel, signature, tags, comments). */
async function openPanel(w: Awaited<ReturnType<typeof mountReady>>, panel: string) {
    await w.get(`[data-test="panel-toggle-${panel}"]`).trigger('click');
    await flushPromises();
}

it('a 409 on save keeps the composed text intact, stays saveable, and retargets the next save as a create — Task 25 review, Finding 2', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'hello world');
    post.mockRejectedValueOnce(axiosError(409));

    await chooseMode(w, en.editor.publish.modeNow);
    let publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    expect(publishNow).toBeTruthy();
    await publishNow!.trigger('click');
    await flushPromises();

    expect(w.text()).toContain('saving now will create it as a new post');
    // The text the user typed is still there, unmutated.
    expect((w.get('#composer-segment-0').element as HTMLTextAreaElement).value).toBe('hello world');
    // Not a dead end: the button is still there, still enabled.
    publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    expect(publishNow).toBeTruthy();
    expect((publishNow!.element as HTMLButtonElement).disabled).toBe(false);

    // Clicking again does NOT immediately save — Task 25 review round 2,
    // Finding 3: a locked group requires an explicit confirmation before
    // the next click is allowed to actually create a second, live post.
    await publishNow!.trigger('click');
    await flushPromises();
    expect(post).toHaveBeenCalledTimes(1); // still just the failed attempt
    expect(w.text()).toContain('This will publish a second, separate post');

    const confirm = w.findAll('button').find((b) => b.text() === 'Yes, create a new post');
    expect(confirm).toBeTruthy();

    // Retrying reaches the server as a NEW post (POST), not a retry of
    // the now-locked PUT — this is what actually saves the user's work.
    post.mockResolvedValueOnce({ data: { id: 'group-new' } });
    await confirm!.trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledTimes(2);
    expect(put).not.toHaveBeenCalled();
    expect(w.emitted('saved')).toBeTruthy();
});

it('cancelling the confirmation leaves the draft untouched and does not save', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'careful text');
    post.mockRejectedValueOnce(axiosError(409));

    await chooseMode(w, en.editor.publish.modeNow);
    let publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    // Re-query: the button is re-rendered with a new loading/disabled
    // state between clicks, so a stale wrapper reference from before
    // the first click does not reliably dispatch a second trigger.
    publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click'); // requests confirmation, does not save
    await flushPromises();

    const cancel = w.findAll('button').find((b) => b.text() === 'Cancel');
    expect(cancel).toBeTruthy();
    await cancel!.trigger('click');
    await flushPromises();

    expect(w.text()).not.toContain('This will publish a second, separate post');
    expect(post).toHaveBeenCalledTimes(1);
    expect((w.get('#composer-segment-0').element as HTMLTextAreaElement).value).toBe('careful text');
});

it('an already-published group requires confirmation before the very first save, not just after a 409', async () => {
    groupFixtures['group-b'] = groupApi({ state: 'PUBLISHED' });
    const w = mount(PostEditor, {
        props: { groupId: 'group-b' },
        global: { stubs: { teleport: true } },
    });
    await flushPromises();

    expect(w.text()).toContain('saving now will create it as a new post');
    await chooseMode(w, en.editor.publish.modeNow);
    const publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    // No request went out yet — only the confirmation is showing.
    expect(post).not.toHaveBeenCalled();
    expect(put).not.toHaveBeenCalled();
    expect(w.text()).toContain('This will publish a second, separate post');
});

it('a 422 maps the error onto the right channel/segment and keeps the text editable', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'a'.repeat(400));

    post.mockRejectedValueOnce(
        axiosError(422, { errors: { 'posts.0.value.0.content': ['Content exceeds this network\'s limit.'] } }),
    );

    await chooseMode(w, en.editor.publish.modeNow);
    const publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    expect(w.text()).toContain("Content exceeds this network's limit.");
    expect((w.get('#composer-segment-0').element as HTMLTextAreaElement).value).toHaveLength(400);
});

it('a network failure (no response) shows a generic error and preserves the draft', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'network test content');

    post.mockRejectedValueOnce(new Error('Network Error'));

    await chooseMode(w, en.editor.publish.modeNow);
    const publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    expect(w.text()).toContain('Could not reach the server');
    expect((w.get('#composer-segment-0').element as HTMLTextAreaElement).value).toBe('network test content');
});

it('a successful save emits saved — the page decides where to go next', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'good content');

    post.mockResolvedValueOnce({ data: { id: 'group-1' } });

    await chooseMode(w, en.editor.publish.modeNow);
    const publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    expect(w.emitted('saved')).toBeTruthy();
    expect(w.emitted('close')).toBeFalsy();
    expect(post).toHaveBeenCalledWith(
        '/posts',
        expect.objectContaining({
            posts: [expect.objectContaining({ integration_id: 'int-1', value: [{ content: 'good content', media_ids: [] }] })],
        }),
    );
});

it("a previous new-post composition never leaks into the next group opened — Task 25 review, Finding 1", async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'Black Friday sale');
    // Simulate the parent closing the modal without necessarily saving
    // (e.g. the user cancels) and then reopening it for a DIFFERENT,
    // existing group — the exact repro from the review.
    await w.setProps({ groupId: 'group-b' });
    await flushPromises();

    // group-b already has one channel selected with its own text; the
    // leaked "Black Friday sale" must not appear anywhere in the form.
    expect(w.text()).not.toContain('Black Friday sale');
    // The shared field now opens on the group's own text — never the previous composition's.
    expect(w.get('#composer-segment-0').element).toHaveProperty('value', "group B's own text");
    const textareas = w.findAll('textarea');
    const hasLeak = textareas.some((t) => (t.element as HTMLTextAreaElement).value.includes('Black Friday sale'));
    expect(hasLeak).toBe(false);
});

it("editing an existing group relabels the signature default instead of implying none was applied — Task 25 review, Finding 4", async () => {
    const w = mount(PostEditor, {
        props: { groupId: 'group-b' },
        global: { stubs: { teleport: true } },
    });
    await flushPromises();
    await openPanel(w, 'signature');

    const select = w.get('#post-signature');
    const defaultOption = select.findAll('option')[0];
    expect(defaultOption.text()).not.toBe('No signature');
    expect(defaultOption.text()).toContain('None selected');
    expect(w.text()).toContain('may already include a signature');
});

it('the signature warning survives a 409 re-target — it tracks content provenance, not effectiveGroupId — Task 25 review, round 3', async () => {
    const w = mount(PostEditor, {
        props: { groupId: 'group-b' },
        global: { stubs: { teleport: true } },
    });
    await flushPromises();
    await openPanel(w, 'signature');

    // Sanity: loaded from an existing (not-yet-published) group, so the
    // warning is already showing before any save attempt.
    expect(w.text()).toContain('may already include a signature');

    // group-b is a DRAFT, so the very first save is a PUT.
    put.mockRejectedValueOnce(axiosError(409));
    await chooseMode(w, en.editor.publish.modeNow);
    await w.get('[data-test="publish-primary"]').trigger('click');
    await flushPromises();

    // The composed text is UNCHANGED, still server-loaded, so the
    // signature selector must keep warning about it rather than
    // reverting to "No signature" (the double-append bug round 1 closed).
    expect(w.text()).toContain('saving now will create it as a new post');
    expect(w.get('#post-signature').findAll('option')[0].text()).not.toBe('No signature');
    expect(w.text()).toContain('may already include a signature');
});

it('media attached in the shared field goes out on every channel that follows it', async () => {
    const channelB: Integration = { ...bluesky(), id: 'int-2', name: 'My Bluesky 2' };

    get.mockImplementation((url: string) => {
        if (url === '/integrations') return Promise.resolve({ data: [bluesky(), channelB] });
        if (url === '/providers') return Promise.resolve({ data: [blueskyProvider()] });
        if (url === '/sets') return Promise.resolve({ data: [] });
        if (url === '/signatures') return Promise.resolve({ data: [] });
        if (url === '/tags') return Promise.resolve({ data: [] });
        if (url === '/media') {
            return Promise.resolve({
                data: {
                    data: [
                        {
                            id: 'med-a',
                            url: 'https://cdn.example.com/a.jpg',
                            thumbnail_url: null,
                            mime: 'image/jpeg',
                            size_bytes: 10,
                            width: 100,
                            height: 100,
                            original_filename: 'a.jpg',
                            created_at: '',
                        },
                    ],
                    meta: { current_page: 1, last_page: 1 },
                },
            });
        }
        return Promise.reject(new Error(`unexpected GET ${url}`));
    });

    const w = await mountReady();
    await w.findAll('[data-test="channel-toggle"]')[0].trigger('click');
    await w.findAll('[data-test="channel-toggle"]')[1].trigger('click');
    await w.get('#composer-segment-0').setValue('Hello');
    await flushPromises();

    await w.get('[data-test="composer-media"]').trigger('click');
    await flushPromises();
    await w.findComponent(MediaPicker).get('button[aria-pressed]').trigger('click');
    await w.get('[data-testid="media-picker-confirm"]').trigger('click');
    await flushPromises();

    // Typing on afterwards must keep the picture: it belongs to the shared thread now.
    await w.get('#composer-segment-0').setValue('Hello world');
    await flushPromises();

    post.mockResolvedValueOnce({ data: { id: 'group-1' } });
    await chooseMode(w, en.editor.publish.modeNow);
    await w.get('[data-test="publish-primary"]').trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith(
        '/posts',
        expect.objectContaining({
            posts: [
                expect.objectContaining({ integration_id: 'int-1', value: [{ content: 'Hello world', media_ids: ['med-a'] }] }),
                expect.objectContaining({ integration_id: 'int-2', value: [{ content: 'Hello world', media_ids: ['med-a'] }] }),
            ],
        }),
    );
});

it('a channel given its own text publishes it, while the others keep following the shared field', async () => {
    const channelB: Integration = { ...bluesky(), id: 'int-2', name: 'My Bluesky 2' };
    const fallback = get.getMockImplementation()!;
    get.mockImplementation((url: string) => (url === '/integrations' ? Promise.resolve({ data: [bluesky(), channelB] }) : fallback(url)));

    const w = await mountReady();
    await w.findAll('[data-test="channel-toggle"]')[0].trigger('click');
    await w.findAll('[data-test="channel-toggle"]')[1].trigger('click');
    await w.get('#composer-segment-0').setValue('Hello');
    await flushPromises();

    await openPanel(w, 'variations');
    await w.get('[data-test="variation-toggle-int-2"]').trigger('click');
    await w.get('[data-test="variation-detach-int-2"]').trigger('click');
    await flushPromises();
    expect(w.get('[data-test="variation-int-2"]').text()).toContain(en.editor.variations.own);

    await w.get('#thread-segment-0').setValue('Hello, B only');
    await w.get('#composer-segment-0').setValue('Hello everyone');
    await flushPromises();

    post.mockResolvedValueOnce({ data: { id: 'group-1' } });
    await chooseMode(w, en.editor.publish.modeNow);
    await w.get('[data-test="publish-primary"]').trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith(
        '/posts',
        expect.objectContaining({
            posts: [
                expect.objectContaining({ integration_id: 'int-1', value: [{ content: 'Hello everyone', media_ids: [] }] }),
                expect.objectContaining({ integration_id: 'int-2', value: [{ content: 'Hello, B only', media_ids: [] }] }),
            ],
        }),
    );
});

it('one signature set for the whole post goes on every channel', async () => {
    const channelB: Integration = { ...bluesky(), id: 'int-2', name: 'My Bluesky 2' };
    const fallback = get.getMockImplementation()!;
    get.mockImplementation((url: string) => {
        if (url === '/integrations') return Promise.resolve({ data: [bluesky(), channelB] });
        if (url === '/signatures') return Promise.resolve({ data: [{ id: 'sig-1', content: '— Team', is_default: false }] });
        return fallback(url);
    });

    const w = await mountReady();
    await w.findAll('[data-test="channel-toggle"]')[0].trigger('click');
    await w.findAll('[data-test="channel-toggle"]')[1].trigger('click');
    await w.get('#composer-segment-0').setValue('Hello');
    await openPanel(w, 'signature');
    await w.get('#post-signature').setValue('sig-1');
    await flushPromises();

    post.mockResolvedValueOnce({ data: { id: 'group-1' } });
    await chooseMode(w, en.editor.publish.modeNow);
    await w.get('[data-test="publish-primary"]').trigger('click');
    await flushPromises();

    const body = post.mock.calls.at(-1)?.[1] as { posts: Array<{ value: Array<{ content: string }> }> };
    expect(body.posts.map((entry) => entry.value[0].content)).toEqual(['Hello\n\n— Team', 'Hello\n\n— Team']);
});

it("the publish-date picker converts through the profile timezone, not the test runner's own zone — Task 25 review, Finding 3", async () => {
    const auth = useAuthStore();
    auth.user = {
        id: 'user-1',
        name: 'Test',
        email: 'test@example.com',
        timezone: 'Europe/Moscow',
        locale: 'en',
        email_verified_at: null,
        created_at: '',
        updated_at: '',
    };

    const w = await mountReady();
    await w.get('[data-test="channel-toggle"]').trigger('click');

    const findSlotGet = get.getMockImplementation();
    get.mockImplementation((url: string, config?: { params?: Record<string, unknown> }) => {
        if (url === '/posts/find-slot') {
            return Promise.resolve({ data: { publish_date: '2026-08-20T09:00:00.000Z' } });
        }
        return findSlotGet ? findSlotGet(url, config) : Promise.reject(new Error(`unexpected GET ${url}`));
    });

    // One channel selected: the slot is that channel's, no picker in between.
    await w.get('[data-test="find-slot"]').trigger('click');
    await flushPromises();

    // 2026-08-20T09:00:00Z is 12:00 in Europe/Moscow (UTC+3) — never the
    // test runner's own timezone (which this suite otherwise runs in).
    expect((w.get('#publish-date').element as HTMLInputElement).value).toBe('2026-08-20T12:00');
});

// Final review, Important 9 (color.md §3.8: never put accent and warning
// in one component, and §3.3: one colour, one meaning). The editor shows
// PreviewPane's accent-tinted channel avatars, and on the very same
// screen --warning meant four unrelated things at once: "this group is
// locked", "confirm creating a new post", "schedule notice" and "plan
// limit reached". CalendarEvent.vue already downgrades DRAFT to neutral
// for exactly this rule; the editor did not. Only the plan-limit toast
// keeps --warning.
it('renders no --warning anywhere in the editor, leaving that colour to the plan-limit toast', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'hello world');

    post.mockRejectedValueOnce(axiosError(409));
    await chooseMode(w, en.editor.publish.modeNow);
    let publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    // The locked Toast and the schedule notice are both on screen now.
    expect(w.text()).toContain('saving now will create it as a new post');
    expect(w.html()).not.toMatch(/(?:bg|text|border)-warning/);

    publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    // ...and now the confirmation Toast as well.
    expect(w.text()).toContain('This will publish a second, separate post');
    expect(w.html()).not.toMatch(/(?:bg|text|border)-warning/);
});

/*
 * Task 1.3. The tag block was gated on `availableTags.length > 0`, so on
 * an organization with no tags there was nothing on screen at all — the
 * one moment a "New tag" trigger is most needed was the one moment it
 * was hidden.
 */
it('offers to create a tag even when the organization has none yet', async () => {
    const w = await mountReady();
    await w.get('[data-test="channel-toggle"]').trigger('click');
    await openPanel(w, 'tags');

    expect(w.findComponent(TagManager).exists()).toBe(true);
    expect(w.findAll('button').some((b) => b.text() === en.tags.add)).toBe(true);
});

it('selects a tag created from inside the editor, so it is actually attached to the post', async () => {
    const w = await mountReady();
    await w.get('[data-test="channel-toggle"]').trigger('click');
    await openPanel(w, 'tags');

    w.findComponent(TagManager).vm.$emit('created', { id: 'tag-new', name: 'Promo', color: '#A94E08' });
    await flushPromises();

    expect(w.findComponent(TagFilter).props('modelValue')).toContain('tag-new');
    expect(w.get('[data-test="panel-toggle-tags"]').text()).toContain('1');
});

/**
 * Task 1.4. ChannelPicker collects the name but deliberately makes no
 * request of its own (see its docblock), so the POST — and keeping the
 * chip list it renders in step afterwards — is this modal's job.
 */
it('saves the current channel selection as a set and offers it back as a chip', async () => {
    post.mockResolvedValueOnce({ data: { id: 'set-new', name: 'Launch crew', integration_ids: ['int-1'] } });
    const w = await mountReady();

    await w.get('[data-test="channel-toggle"]').trigger('click');
    await w.findAll('button').find((b) => b.text() === en.sets.saveAsSet)!.trigger('click');
    await w.get('[data-test="save-set-name"] input').setValue('Launch crew');
    await w.get('form[data-test="save-set-form"]').trigger('submit');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/sets', { name: 'Launch crew', integration_ids: ['int-1'] });
    // No refetch of /sets: the created set is appended to the list this
    // modal already holds.
    expect(get.mock.calls.filter(([url]) => url === '/sets')).toHaveLength(1);
    expect(w.findComponent(ChannelPicker).props('sets')).toEqual([
        { id: 'set-new', name: 'Launch crew', integration_ids: ['int-1'] },
    ]);
});

it('says so rather than failing silently when the set cannot be saved', async () => {
    post.mockRejectedValueOnce(axiosError(422, { errors: { name: ['The name field is required.'] } }));
    const w = await mountReady();

    await w.get('[data-test="channel-toggle"]').trigger('click');
    await w.findAll('button').find((b) => b.text() === en.sets.saveAsSet)!.trigger('click');
    await w.get('[data-test="save-set-name"] input').setValue('Launch crew');
    await w.get('form[data-test="save-set-form"]').trigger('submit');
    await flushPromises();

    expect(w.text()).toContain(en.sets.saveError);
    expect(w.findComponent(ChannelPicker).props('sets')).toEqual([]);
});

// Task 1.6: comments belong to a saved group. A brand-new post has none
// to attach to, and the endpoint is keyed on a group id that does not
// exist yet — so the thread is absent rather than empty.
it('offers no comment thread on a post that has not been saved yet', async () => {
    const w = await mountReady();
    await w.get('[data-test="channel-toggle"]').trigger('click');

    expect(w.find('[data-test="panel-toggle-comments"]').exists()).toBe(false);
    expect(w.find('[data-test="comment-form"]').exists()).toBe(false);
});

it('loads the comment thread of the group it opened', async () => {
    const w = mount(PostEditor, {
        props: { groupId: 'group-b' },
        global: { stubs: { teleport: true } },
    });
    await flushPromises();
    await openPanel(w, 'comments');

    expect(get).toHaveBeenCalledWith('/posts/group-b/comments');
    expect(w.find('[data-test="comment-form"]').exists()).toBe(true);
    expect(w.text()).toContain(en.comments.title);
});

// --- Block 3: the shared field ------------------------------------------

it('offers emoji on the shared text field but no format toolbar', async () => {
    // The shared body is mirrored into channels whose supported marks
    // differ, so a bold typed here would mean two different things on
    // two tabs. Emoji mean the same thing everywhere.
    const w = await mountReady();
    await selectChannelAndType(w, 'hello');

    expect(w.find('#composer-segment-0').exists()).toBe(true);
    expect(w.findAll('[data-testid="emoji-trigger"]').length).toBeGreaterThan(0);
    // The per-channel tab below does carry a toolbar when its network
    // supports marks; this fixture's provider declares none, so the only
    // thing proven here is that the shared field itself never gets one.
    expect(w.find('[data-testid="format-toolbar"]').exists()).toBe(false);
});

/*
 * Block 4: the recurrence rule rides on the same payload as the post and
 * comes back on the same response, so the editor is the only place a
 * series is started, changed or stopped. There is deliberately no
 * separate "stop repeating" endpoint — a PUT without the fields is the
 * stop.
 */
it('sends the recurrence rule with the post', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'every week');

    await w.get('[data-testid="repeat-unit"]').setValue('WEEK');
    await w.get('[data-testid="repeat-interval"]').setValue('2');
    await w.get('[data-testid="repeat-until"]').setValue('2026-12-01T09:00');
    await flushPromises();

    await chooseMode(w, en.editor.publish.modeNow);
    const publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith(
        '/posts',
        expect.objectContaining({ repeat_unit: 'WEEK', repeat_interval: 2, repeat_until: expect.any(String) }),
    );
});

it('sends no recurrence at all for a post that does not repeat', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'just once');

    await chooseMode(w, en.editor.publish.modeNow);
    const publishNow = w.findAll('button').find((b) => b.text() === 'Publish now');
    await publishNow!.trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith(
        '/posts',
        expect.objectContaining({ repeat_unit: null, repeat_interval: null, repeat_until: null }),
    );
});

it('loads an existing series back into the repeat control', async () => {
    groupFixtures['group-b'] = groupApi({
        repeat_unit: 'MONTH',
        repeat_interval: 3,
        repeat_until: '2026-12-01T09:00:00.000Z',
    });

    const w = mount(PostEditor, {
        props: { groupId: 'group-b' },
        global: { stubs: { teleport: true } },
    });
    await flushPromises();

    expect((w.get('[data-testid="repeat-unit"]').element as HTMLSelectElement).value).toBe('MONTH');
    expect((w.get('[data-testid="repeat-interval"]').element as HTMLInputElement).value).toBe('3');
});

it('refuses to schedule a repeating post with no end date', async () => {
    // The backend requires it (an endless series would eat the monthly
    // quota forever), so the button is blocked rather than the user
    // being handed a 422.
    const w = await mountReady();
    await selectChannelAndType(w, 'weekly, forever?');
    await w.get('#publish-date').setValue('2026-09-01T09:00');
    await w.get('[data-testid="repeat-unit"]').setValue('WEEK');
    await flushPromises();

    const schedule = w.get('[data-test="publish-primary"]');
    expect((schedule.element as HTMLButtonElement).disabled).toBe(true);
    expect(w.text()).toContain('when the repeat should stop');
});

/*
 * Block 5.0.6: a provider that needs per-post choices gets a form for
 * them on its own channel tab, rendered from the declaration alone.
 */
it('renders a channel\'s declared per-post settings on its tab, and sends them with the post', async () => {
    const provider = blueskyProvider();
    provider.post_settings = [{ key: 'title', type: 'text', required: true }];
    get.mockImplementation((url: string) => {
        if (url === '/providers') return Promise.resolve({ data: [provider] });
        if (url === '/integrations') return Promise.resolve({ data: [bluesky()] });
        if (url === '/tags') return Promise.resolve({ data: [] });
        if (url === '/sets') return Promise.resolve({ data: [] });
        if (url === '/signatures') return Promise.resolve({ data: [] });
        if (url === '/media') return Promise.resolve({ data: { data: [], meta: { current_page: 1, last_page: 1 } } });
        return Promise.resolve({ data: [] });
    });

    const w = await mountReady();
    await selectChannelAndType(w, 'body text');
    await openPanel(w, 'variations');
    await w.get('[data-test="variation-toggle-int-1"]').trigger('click');

    const title = w.find('[data-field="title"]');
    expect(title.exists()).toBe(true);
    await title.setValue('a headline');
    await flushPromises();

    post.mockResolvedValueOnce({ data: { id: 'g1', state: 'DRAFT', publish_date: null, error: null, share_token: null, tags: [], posts: [] } });
    await chooseMode(w, en.editor.publish.modeNow);
    await w.findAll('button').find((b) => b.text() === 'Publish now')!.trigger('click');
    await flushPromises();

    const body = post.mock.calls.at(-1)?.[1] as { posts: Array<{ settings: Record<string, unknown> }> };
    expect(body.posts[0].settings).toMatchObject({ title: 'a headline' });
});

it('renders no per-post settings block for a provider that declares none', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'body text');

    expect(w.find('[data-testid="post-settings"]').exists()).toBe(false);
});

// The composer is a workspace, not a confirmation box: channel picker,
// thread editor, live preview, schedule controls and comments all at
// once. At the shared default width they were stacked into a 448px
// column; `full` hands it the screen and lets the body scroll inside a
// dialog whose header stays put.
it('is a page of its own: the title is the page heading, and nothing is laid over the app', async () => {
    const w = await mountReady();

    expect(w.find('[role="dialog"]').exists()).toBe(false);
    expect(w.get('h1').text()).toBe(en.editor.titleNew);
});

it('says "edit" in the heading for an existing post', async () => {
    const w = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
    await flushPromises();

    expect(w.get('h1').text()).toBe(en.editor.titleEdit);
});

/*
 * A page can be left by any link in the sidebar, so the page asks before
 * discarding a composition — and needs to know whether there is one. Not
 * "the form is non-empty": an existing post opens full of text and is
 * not unsaved until something in it changes.
 */
it('reports unsaved changes only once something actually changed after opening', async () => {
    const fresh = await mountReady();
    expect(fresh.emitted('dirty')?.at(-1) ?? [false]).toEqual([false]);
    await selectChannelAndType(fresh, 'hello');
    expect(fresh.emitted('dirty')?.at(-1)).toEqual([true]);

    const existing = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
    await flushPromises();
    expect(existing.emitted('dirty')?.at(-1) ?? [false]).toEqual([false]);
    await existing.get('#composer-segment-0').setValue('changed');
    await flushPromises();
    expect(existing.emitted('dirty')?.at(-1)).toEqual([true]);
});

// Not "Cancel": the locked-post confirmation already has a "Cancel" that
// keeps the composition, and two buttons with one label and opposite
// consequences on one screen is the Task 25 round 3 trap.
it('leaves through "Close" in the heading', async () => {
    const w = await mountReady();

    expect(w.get('[data-test="editor-cancel"]').text()).toBe(en.ui.close);
    await w.get('[data-test="editor-cancel"]').trigger('click');

    expect(w.emitted('close')).toHaveLength(1);
});

// «Кобальт» composer layout: a page of its own with three columns —
// channels, text, preview — and the schedule and save actions in a
// footer bar that stays put while the text column scrolls.
it('lays the composer out as channels and text on the left, publication and preview on the right, with no footer', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'hello');

    expect(w.get('[data-test="editor-channels"]').findComponent(ChannelPicker).exists()).toBe(true);
    expect(w.get('[data-test="editor-text"]').find('#composer-segment-0').exists()).toBe(true);
    expect(w.get('[data-test="editor-publish"]').find('#publish-date').exists()).toBe(true);
    expect(w.find('[data-test="editor-preview"]').exists()).toBe(true);
    expect(w.find('[data-test="editor-footer"]').exists()).toBe(false);
});

it('says "Preview" once, and switches the preview between the selected channels', async () => {
    const channelB: Integration = { ...bluesky(), id: 'int-2', name: 'My Bluesky 2' };
    const fallback = get.getMockImplementation()!;
    get.mockImplementation((url: string) => (url === '/integrations' ? Promise.resolve({ data: [bluesky(), channelB] }) : fallback(url)));

    const w = await mountReady();
    await w.findAll('[data-test="channel-toggle"]')[0].trigger('click');
    await w.findAll('[data-test="channel-toggle"]')[1].trigger('click');
    await flushPromises();

    const preview = w.get('[data-test="editor-preview"]');
    expect(preview.text().split(en.preview.approximation)).toHaveLength(2);
    expect(preview.findAll('h2').map((h) => h.text())).toEqual([en.editor.preview]);

    const [first, second] = preview.get('[data-test="preview-switch"]').findAll('button');
    expect(first.attributes('aria-pressed')).toBe('true');

    await second.trigger('click');
    expect(w.get('[data-test="preview-switch"]').findAll('button')[1].attributes('aria-pressed')).toBe('true');
    expect(w.get('[data-test="editor-preview"]').text()).toContain('My Bluesky 2');
});

it('opens the channel a server error points at, under "texts per channel"', async () => {
    const w = await mountReady();
    await selectChannelAndType(w, 'a'.repeat(400));
    post.mockRejectedValueOnce(axiosError(422, { errors: { 'posts.0.value.0.content': ['Too long for this network.'] } }));

    await chooseMode(w, en.editor.publish.modeNow);
    await w.get('[data-test="publish-primary"]').trigger('click');
    await flushPromises();

    expect(w.get('[data-test="panel-toggle-variations"]').attributes('aria-expanded')).toBe('true');
    expect(w.get('[data-test="variation-toggle-int-1"]').attributes('aria-expanded')).toBe('true');
    expect(w.get('[data-test="variation-int-1"]').text()).toContain('Too long for this network.');
});

// «Кобальт»: "Find free slot" offers several upcoming free slots as
// buttons. The first is applied straight away (the old behaviour); any
// other is one click away. Times are shown in the profile's zone.
it('offers several free slots as buttons and applies the one clicked', async () => {
    const auth = useAuthStore();
    auth.user = { id: 'user-1', name: 'Test', email: 'test@example.com', timezone: 'UTC', locale: 'en', email_verified_at: null, created_at: '', updated_at: '' };

    const w = await mountReady();
    await w.get('[data-test="channel-toggle"]').trigger('click');

    const fallback = get.getMockImplementation();
    get.mockImplementation((url: string, config?: { params?: Record<string, unknown> }) => {
        if (url === '/posts/find-slot') {
            return Promise.resolve({
                data: {
                    publish_date: '2026-08-20T09:00:00.000Z',
                    publish_dates: ['2026-08-20T09:00:00.000Z', '2026-08-20T14:00:00.000Z', '2026-08-21T09:00:00.000Z'],
                },
            });
        }
        return fallback ? fallback(url, config) : Promise.reject(new Error(`unexpected GET ${url}`));
    });

    await w.get('[data-test="find-slot"]').trigger('click');
    await flushPromises();

    expect(get).toHaveBeenCalledWith('/posts/find-slot', { params: { integration_id: 'int-1', count: 4 } });
    const options = w.findAll('[data-test="slot-option"]');
    expect(options).toHaveLength(3);
    expect(options[0].attributes('aria-pressed')).toBe('true');
    expect((w.get('#publish-date').element as HTMLInputElement).value).toBe('2026-08-20T09:00');

    await options[1].trigger('click');
    expect((w.get('#publish-date').element as HTMLInputElement).value).toBe('2026-08-20T14:00');
    expect(w.findAll('[data-test="slot-option"]')[1].attributes('aria-pressed')).toBe('true');
});

/*
 * «В очередь»: the server picks the slot when it saves. The toast says what
 * really happened — and says so plainly when it is not the slot the user was
 * shown, because someone else took it first.
 */
describe('saving into the queue', () => {
    async function queue(savedBody: Record<string, unknown>) {
        const w = await mountReady();
        await selectChannelAndType(w, 'queued content');
        await chooseMode(w, en.editor.publish.modeQueue);
        await flushPromises();
        useAuthStore().user = { ...(useAuthStore().user as object), timezone: 'Europe/Moscow' } as never;
        post.mockResolvedValueOnce({ data: { id: 'group-1', ...savedBody } });

        await w.get('[data-test="publish-primary"]').trigger('click');
        await flushPromises();

        return w;
    }

    it('sends type=queue without a date and ends the session', async () => {
        const w = await queue({ publish_date: '2026-08-20T09:01:10+00:00', queued_slot: '2026-08-20T09:00:00+00:00' });

        expect(post).toHaveBeenCalledWith('/posts', expect.objectContaining({ type: 'queue', publish_date: null }));
        expect(w.emitted('saved')).toBeTruthy();
    });

    it('confirms the real time when the post took the slot it was shown', async () => {
        await queue({ publish_date: '2026-08-20T09:01:10+00:00', queued_slot: '2026-08-20T09:00:00+00:00' });

        const message = useNoticeStore().message;
        expect(message).toContain('12:00');
        expect(message).toMatch(/^Queued for/);
    });

    it('says the slot was taken when the post landed on a later one', async () => {
        await queue({ publish_date: '2026-08-20T13:00:40+00:00', queued_slot: '2026-08-20T13:00:00+00:00' });

        const message = useNoticeStore().message;
        expect(message).toContain('12:00'); // the slot it was shown (09:00 UTC)
        expect(message).toContain('4:00 PM'); // where it really went (13:00 UTC; en renders 12-hour time)
        expect(message).toContain('was taken');
    });

    it('leaves no notice behind after a save that is not a queue', async () => {
        const w = await mountReady();
        await selectChannelAndType(w, 'content');
        post.mockResolvedValueOnce({ data: { id: 'group-1' } });
        await chooseMode(w, en.editor.publish.modeNow);
        await w.findAll('button').find((b) => b.text() === 'Publish now')!.trigger('click');
        await flushPromises();

        expect(useNoticeStore().message).toBeNull();
    });
});

function twoChannelGroup(secondState: string, state: string): PostGroupApi {
    const segment = (id: string, segState: string) => ({
        id,
        content: 'text',
        media_ids: [],
        order: 0,
        parent_post_id: null,
        state: segState,
        release_url: segState === 'PUBLISHED' ? 'https://example.test/p' : null,
        error: null,
        published_at: segState === 'PUBLISHED' ? '2026-12-17T10:00:00.000000Z' : null,
    });

    return groupApi({
        state,
        posts: [
            { integration_id: 'int-1', settings: {}, value: [segment('p-1', 'PUBLISHED')] },
            { integration_id: 'int-2', settings: {}, value: [segment('p-2', secondState)] },
        ],
    });
}

it('tells a group that is fully published to leave for its result screen, once it has loaded', async () => {
    groupFixtures['group-b'] = twoChannelGroup('PUBLISHED', 'PUBLISHED');
    const w = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
    await flushPromises();

    expect(w.emitted('published')).toHaveLength(1);
});

it('does not send a group still on its way, or an unpublished one, to the result screen', async () => {
    groupFixtures['group-b'] = twoChannelGroup('QUEUE', 'QUEUE');
    const mixed = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
    await flushPromises();
    expect(mixed.emitted('published')).toBeUndefined();

    groupFixtures['group-b'] = groupApi();
    const draft = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
    await flushPromises();
    expect(draft.emitted('published')).toBeUndefined();
});

it('says how many channels a partly published group has reached', async () => {
    groupFixtures['group-b'] = twoChannelGroup('QUEUE', 'QUEUE');
    const w = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
    await flushPromises();

    expect(w.get('[data-test="partly-published"]').text()).toContain('Published to 1 of 2 channels');
});

it('shows no such banner when nothing has gone out', async () => {
    groupFixtures['group-b'] = groupApi();
    const w = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
    await flushPromises();

    expect(w.find('[data-test="partly-published"]').exists()).toBe(false);
});


describe('remembered channels', () => {
    const KEY = 'editor.remembered_channels';

    function remember(enabled: boolean, ids: string[]) {
        preferenceFixture[KEY] = { enabled, integration_ids: ids };
    }

    const toggle = (w: Awaited<ReturnType<typeof mountReady>>) => w.get('[data-test="channel-toggle"]');
    const dropped = (w: Awaited<ReturnType<typeof mountReady>>) => w.find('[data-test="remembered-dropped"]');
    const rememberedWrites = () => put.mock.calls.filter(([url]) => url === `/me/preferences/${KEY}`);

    it('starts a new post with the channels it was asked to remember, without calling that an unsaved change', async () => {
        remember(true, ['int-1']);
        const w = await mountReady();

        expect(toggle(w).attributes('aria-pressed')).toBe('true');
        expect(w.emitted('dirty')).toBeUndefined();
        expect(dropped(w).exists()).toBe(false);
    });

    it('starts with nothing picked when remembering is off, even if a list is stored', async () => {
        remember(false, ['int-1']);
        const w = await mountReady();

        expect(toggle(w).attributes('aria-pressed')).toBe('false');
    });

    it('drops a remembered channel that no longer exists and says how many', async () => {
        remember(true, ['int-1', 'int-gone', 'int-gone-too']);
        const w = await mountReady();

        expect(toggle(w).attributes('aria-pressed')).toBe('true');
        expect(dropped(w).text()).toContain(en.editor.remember.dropped.replace('{count}', '2'));
    });

    it('says so when every remembered channel is gone, and picks nothing', async () => {
        remember(true, ['int-gone']);
        const w = await mountReady();

        expect(toggle(w).attributes('aria-pressed')).toBe('false');
        expect(dropped(w).exists()).toBe(true);
    });

    it('keeps a channel that is only disabled — disabling pauses automatic scheduling, not composing', async () => {
        remember(true, ['int-1']);
        get.mockImplementation((url: string) =>
            url === '/integrations'
                ? Promise.resolve({ data: [{ ...bluesky(), disabled: true }] })
                : url === '/me/preferences'
                  ? Promise.resolve({ data: preferenceFixture })
                  : url === '/providers'
                    ? Promise.resolve({ data: [blueskyProvider()] })
                    : Promise.resolve({ data: [] }),
        );
        const w = await mountReady();

        expect(toggle(w).attributes('aria-pressed')).toBe('true');
        expect(dropped(w).exists()).toBe(false);
    });

    it('leaves an existing post alone: its channels come from the post, and there is no switch', async () => {
        remember(true, ['int-1']);
        groupFixtures['group-b'] = groupApi({ posts: [] });
        const w = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
        await flushPromises();

        expect(w.find('[data-test="remember-channels"]').exists()).toBe(false);
        expect(w.find('[data-test="channel-toggle"]').attributes('aria-pressed')).toBe('false');
    });

    it('offers the switch on a new post, off by default', async () => {
        const w = await mountReady();

        expect((w.get('[data-test="remember-channels"]').element as HTMLInputElement).checked).toBe(false);
    });

    it('turning it on stores the switch; turning it off empties the list', async () => {
        remember(true, ['int-1']);
        const w = await mountReady();

        await w.get('[data-test="remember-channels"]').setValue(false);
        await flushPromises();
        expect(rememberedWrites().at(-1)).toEqual([`/me/preferences/${KEY}`, { value: { enabled: false, integration_ids: [] } }]);

        await w.get('[data-test="remember-channels"]').setValue(true);
        await flushPromises();
        expect(rememberedWrites().at(-1)?.[1]).toEqual({ value: { enabled: true, integration_ids: [] } });
    });

    it('writes the selection down when a new post is saved', async () => {
        remember(true, []);
        const w = await mountReady();
        await selectChannelAndType(w, 'hello');
        post.mockResolvedValueOnce({ data: { id: 'group-1' } });

        await w.get('[data-test="save-draft"]').trigger('click');
        await flushPromises();

        expect(rememberedWrites().at(-1)?.[1]).toEqual({ value: { enabled: true, integration_ids: ['int-1'] } });
    });

    it('writes nothing when remembering is off', async () => {
        const w = await mountReady();
        await selectChannelAndType(w, 'hello');
        post.mockResolvedValueOnce({ data: { id: 'group-1' } });

        await w.get('[data-test="save-draft"]').trigger('click');
        await flushPromises();

        expect(rememberedWrites()).toHaveLength(0);
    });

    it('writes nothing when a save fails, so a post that was not saved cannot change what is remembered', async () => {
        remember(true, []);
        const w = await mountReady();
        await selectChannelAndType(w, 'hello');
        post.mockRejectedValueOnce(axiosError(422, { errors: {} }));

        await w.get('[data-test="save-draft"]').trigger('click');
        await flushPromises();

        expect(rememberedWrites()).toHaveLength(0);
    });

    it('writes nothing when an existing post is saved', async () => {
        remember(true, ['int-1']);
        const w = mount(PostEditor, { props: { groupId: 'group-b' }, global: { stubs: { teleport: true } } });
        await flushPromises();
        put.mockClear();
        put.mockResolvedValue({ data: {} });

        await w.get('[data-test="save-draft"]').trigger('click');
        await flushPromises();

        expect(rememberedWrites()).toHaveLength(0);
    });
});

describe('remembered scheduling mode', () => {
    const KEY = 'editor.schedule_mode';
    const modeWrites = () => put.mock.calls.filter(([url]) => url === `/me/preferences/${KEY}`);

    it('opens a new post on the queue when that was the last mode', async () => {
        preferenceFixture[KEY] = 'queue';
        const w = await mountReady();
        await selectChannelAndType(w, 'hello');

        const pressed = w.get('[data-test="publish-mode"]').findAll('button').find((b) => b.attributes('aria-pressed') === 'true');
        expect(pressed!.text()).toBe(en.editor.publish.modeQueue);
    });

    it('remembers the mode chosen by hand', async () => {
        const w = await mountReady();
        await selectChannelAndType(w, 'hello');

        await chooseMode(w, en.editor.publish.modeQueue);
        await flushPromises();

        expect(modeWrites().at(-1)?.[1]).toEqual({ value: 'queue' });
    });

    it('does not write a mode just because the editor opened', async () => {
        preferenceFixture[KEY] = 'queue';
        const w = await mountReady();
        await selectChannelAndType(w, 'hello');
        await flushPromises();

        expect(modeWrites()).toHaveLength(0);
    });
});
