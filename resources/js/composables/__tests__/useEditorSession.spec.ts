import { ref } from 'vue';
import { createPinia, setActivePinia } from 'pinia';
import { useEditorSession } from '../useEditorSession';
import type { PostGroupApi, SignatureDto } from '../../components/editor/types';

const get = vi.fn();
const post = vi.fn();
const put = vi.fn();

vi.mock('../../api/client', () => ({
    api: {
        get: (...args: unknown[]) => get(...args),
        post: (...args: unknown[]) => post(...args),
        put: (...args: unknown[]) => put(...args),
    },
}));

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

/** A session over a not-yet-saved post (`groupId` null) unless told otherwise. */
function session(groupId: string | null = null, signatures: SignatureDto[] = []) {
    const id = ref<string | null>(groupId);
    const sigs = ref<SignatureDto[]>(signatures);

    return { id, sigs, s: useEditorSession({ groupId: () => id.value, signatures: sigs }) };
}

const noPrefetch = () => Promise.resolve();

beforeEach(() => {
    setActivePinia(createPinia());
    get.mockReset();
    post.mockReset();
    put.mockReset();
    groupFixtures = { 'group-b': groupApi() };

    get.mockImplementation((url: string) => {
        const id = url.replace('/posts/', '');
        const fixture = groupFixtures[id];

        return fixture ? Promise.resolve({ data: fixture }) : Promise.reject(new Error(`no fixture for ${url}`));
    });
});

describe('saving a new post', () => {
    it('POSTs one entry per selected channel, with the shared text', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        s.setCommonContent('good content');
        post.mockResolvedValueOnce({ data: { id: 'group-1' } });

        expect(await s.save('now')).toBe('saved');

        expect(post).toHaveBeenCalledWith(
            '/posts',
            expect.objectContaining({
                type: 'now',
                publish_date: null,
                posts: [expect.objectContaining({ integration_id: 'int-1', value: [{ content: 'good content', media_ids: [] }] })],
            }),
        );
        expect(put).not.toHaveBeenCalled();
    });

    it('refuses to save with no channel selected and sends nothing', async () => {
        const { s } = session();
        await s.open(noPrefetch);

        expect(await s.save('draft')).toBe('nothing-to-save');
        expect(post).not.toHaveBeenCalled();
    });

    it('sends the recurrence rule nulls included, so clearing the unit stops a series', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        post.mockResolvedValue({ data: {} });

        await s.save('draft');
        expect(post).toHaveBeenLastCalledWith('/posts', expect.objectContaining({ repeat_unit: null, repeat_interval: null, repeat_until: null }));

        s.repeat.value = { unit: 'WEEK', interval: 2, until: '2027-01-01T00:00:00Z' };
        await s.save('draft');
        expect(post).toHaveBeenLastCalledWith(
            '/posts',
            expect.objectContaining({ repeat_unit: 'WEEK', repeat_interval: 2, repeat_until: '2027-01-01T00:00:00Z' }),
        );
    });
});

describe('saving into the queue', () => {
    it('sends type=queue with no date, and keeps the slot the server answered with', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        s.publishDate.value = '2026-08-20T09:00:00.000Z'; // left over from the "at a time" tab
        post.mockResolvedValueOnce({ data: { id: 'group-1', publish_date: '2026-08-20T10:01:12+00:00', queued_slot: '2026-08-20T10:00:00+00:00' } });

        expect(await s.save('queue')).toBe('saved');

        expect(post).toHaveBeenCalledWith('/posts', expect.objectContaining({ type: 'queue', publish_date: null }));
        expect(s.lastSaved.value).toEqual({ publishDate: '2026-08-20T10:01:12+00:00', queuedSlot: '2026-08-20T10:00:00+00:00' });
    });

    it('re-queues an existing post with PUT', async () => {
        const { s } = session('group-b');
        await s.open(noPrefetch);
        put.mockResolvedValueOnce({ data: { id: 'group-b', publish_date: '2026-08-20T10:01:12+00:00', queued_slot: '2026-08-20T10:00:00+00:00' } });

        expect(await s.save('queue')).toBe('saved');

        expect(put).toHaveBeenCalledWith('/posts/group-b', expect.objectContaining({ type: 'queue', publish_date: null }));
    });

    it('has no queued slot to report after any other kind of save', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        post.mockResolvedValueOnce({ data: { id: 'group-1', publish_date: '2026-08-20T09:00:00+00:00' } });

        await s.save('schedule');

        expect(s.lastSaved.value).toEqual({ publishDate: '2026-08-20T09:00:00+00:00', queuedSlot: null });
    });

    it('shows the server\'s "no free slots" refusal as a general error', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        post.mockRejectedValueOnce(axiosError(422, { errors: { type: ['No free slots in the next 60 days'] } }));

        expect(await s.save('queue')).toBe('invalid');
        expect(s.generalErrors.value).toContain('No free slots in the next 60 days');
    });
});

describe('live sync of the shared text', () => {
    it('mirrors the shared text into every channel the user has not edited', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1', 'int-2']);
        s.setCommonContent('Hello');

        expect(s.channelDrafts['int-1'].segments[0].content).toBe('Hello');
        expect(s.channelDrafts['int-2'].segments[0].content).toBe('Hello');
    });

    it('stops mirroring into a channel once its own text was edited', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1', 'int-2']);
        s.setCommonContent('Hello');

        s.updateSegments('int-1', [{ content: 'Hello, A only', media_ids: [] }]);
        s.setCommonContent('Hello world');

        expect(s.channelDrafts['int-1'].segments[0].content).toBe('Hello, A only');
        expect(s.channelDrafts['int-2'].segments[0].content).toBe('Hello world');
    });

    it('mirrors the whole shared thread — media and replies included — into every channel still in sync', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1', 'int-2']);

        s.setCommonSegments([
            { content: 'Hello', media_ids: ['media-1'] },
            { content: 'and a reply', media_ids: [] },
        ]);

        for (const id of ['int-1', 'int-2']) {
            expect(s.channelDrafts[id].segments).toEqual([
                { content: 'Hello', media_ids: ['media-1'] },
                { content: 'and a reply', media_ids: [] },
            ]);
        }

        // A copy, not the same arrays: editing one channel later must not reach into the shared thread.
        expect(s.channelDrafts['int-1'].segments).not.toBe(s.commonSegments.value);
        expect(s.channelDrafts['int-1'].segments[0].media_ids).not.toBe(s.commonSegments.value[0].media_ids);
    });

    it("treats any change on a channel's own copy — media included — as its own version, so the next shared edit cannot silently drop it", async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1', 'int-2']);
        s.setCommonContent('Hello');

        s.updateSegments('int-1', [{ content: 'Hello', media_ids: ['media-1'] }]);
        s.setCommonContent('Hello world');

        expect(s.channelDrafts['int-1'].dirty).toBe(true);
        expect(s.channelDrafts['int-1'].segments).toEqual([{ content: 'Hello', media_ids: ['media-1'] }]);
        expect(s.channelDrafts['int-2'].segments[0].content).toBe('Hello world');
    });

    it('a channel added later starts from the shared thread', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        s.setCommonSegments([{ content: 'Hello', media_ids: ['media-1'] }]);

        s.setChannels(['int-1', 'int-2']);

        expect(s.channelDrafts['int-2']).toMatchObject({ dirty: false, segments: [{ content: 'Hello', media_ids: ['media-1'] }] });
    });

    it('detach() keeps the current text as the channel\'s own; reattach() throws it away and follows the shared thread again', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1', 'int-2']);
        s.setCommonContent('Hello');

        s.detach('int-1');
        expect(s.channelDrafts['int-1']).toMatchObject({ dirty: true, segments: [{ content: 'Hello', media_ids: [] }] });

        s.setCommonContent('Hello world');
        expect(s.channelDrafts['int-1'].segments[0].content).toBe('Hello');

        s.reattach('int-1');
        expect(s.channelDrafts['int-1']).toMatchObject({ dirty: false, segments: [{ content: 'Hello world', media_ids: [] }] });
    });

    it('setSignatureForAll() applies one signature to every selected channel', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1', 'int-2']);

        s.setSignatureForAll('sig-1');

        expect(s.channelDrafts['int-1'].signatureId).toBe('sig-1');
        expect(s.channelDrafts['int-2'].signatureId).toBe('sig-1');
    });

    it('drops the draft of a channel that is deselected and picks a new active one', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1', 'int-2']);
        expect(s.activeChannelId.value).toBe('int-1');

        s.setChannels(['int-2']);

        expect(Object.keys(s.channelDrafts)).toEqual(['int-2']);
        expect(s.activeChannelId.value).toBe('int-2');
    });
});

describe('editing an existing group', () => {
    it('loads it into the shared field, keeps the channel in sync with it, and saves with PUT', async () => {
        const { s } = session('group-b');
        await s.open(noPrefetch);

        expect(s.selectedChannelIds.value).toEqual(['int-1']);
        expect(s.commonContent.value).toBe("group B's own text");
        expect(s.channelDrafts['int-1'].dirty).toBe(false);
        expect(s.loadedFromServer.value).toBe(true);
        expect(s.isEditing.value).toBe(true);

        s.setCommonContent('edited in the shared field');
        expect(s.channelDrafts['int-1'].segments[0].content).toBe('edited in the shared field');

        put.mockResolvedValueOnce({ data: {} });
        expect(await s.save('schedule')).toBe('saved');
        expect(put).toHaveBeenCalledWith('/posts/group-b', expect.objectContaining({ type: 'schedule' }));
        expect(post).not.toHaveBeenCalled();
    });

    it('brings a channel whose saved text differs from the first back detached, so the shared field never overwrites it', async () => {
        const segment = groupApi().posts[0].value[0];
        groupFixtures['group-b'] = groupApi({
            posts: [
                { integration_id: 'int-1', settings: {}, value: [{ ...segment, content: 'shared text' }] },
                { integration_id: 'int-2', settings: {}, value: [{ ...segment, id: 'post-2', content: 'shared text' }] },
                { integration_id: 'int-3', settings: {}, value: [{ ...segment, id: 'post-3', content: 'its own text' }] },
            ],
        });
        const { s } = session('group-b');
        await s.open(noPrefetch);

        expect(s.commonContent.value).toBe('shared text');
        expect(s.channelDrafts['int-2'].dirty).toBe(false);
        expect(s.channelDrafts['int-3'].dirty).toBe(true);

        s.setCommonContent('changed');
        expect(s.channelDrafts['int-2'].segments[0].content).toBe('changed');
        expect(s.channelDrafts['int-3'].segments[0].content).toBe('its own text');
    });

    it('never leaks a previous composition into the next group opened — Task 25 review, Finding 1', async () => {
        const { s, id } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        s.setCommonContent('Black Friday sale');

        id.value = 'group-b';
        await s.open(noPrefetch);

        // The shared field now carries the opened group's own text — never the previous composition's.
        expect(s.commonContent.value).toBe("group B's own text");
        expect(JSON.stringify(s.channelDrafts)).not.toContain('Black Friday sale');
    });

    it('reports a failed load and prefetch as one networkError and stops loading', async () => {
        const { s } = session('missing');
        await s.open(noPrefetch);
        expect(s.networkError.value).toBe(true);
        expect(s.loading.value).toBe(false);

        const second = session();
        await second.s.open(() => Promise.reject(new Error('catalog down')));
        expect(second.s.networkError.value).toBe(true);
        expect(second.s.loading.value).toBe(false);
    });
});

describe('a group that is, or becomes, un-editable', () => {
    it('on a 409 keeps the text, retargets the next save as a create, and requires confirmation first — Task 25 review, Finding 2', async () => {
        const { s } = session('group-b');
        await s.open(noPrefetch);
        put.mockRejectedValueOnce(axiosError(409));

        expect(await s.save('now')).toBe('locked');

        expect(s.locked.value).toBe(true);
        expect(s.isEditing.value).toBe(false); // the header must stop saying "edit"
        expect(s.loadedFromServer.value).toBe(true); // …but content provenance is unchanged
        expect(s.channelDrafts['int-1'].segments[0].content).toBe("group B's own text");

        // The next save does not reach the server — it asks first.
        expect(await s.save('now')).toBe('needs-confirm');
        expect(s.pendingSaveType.value).toBe('now');
        expect(post).not.toHaveBeenCalled();

        post.mockResolvedValueOnce({ data: { id: 'group-new' } });
        expect(await s.confirm()).toBe('saved');
        expect(post).toHaveBeenCalledTimes(1);
        expect(put).toHaveBeenCalledTimes(1); // only the original, failed attempt
        expect(s.pendingSaveType.value).toBeNull();
    });

    it('cancelling the confirmation sends nothing and keeps the draft', async () => {
        const { s } = session('group-b');
        await s.open(noPrefetch);
        put.mockRejectedValueOnce(axiosError(409));
        await s.save('now');
        await s.save('now');

        s.cancel();

        expect(s.pendingSaveType.value).toBeNull();
        expect(post).not.toHaveBeenCalled();
        expect(s.channelDrafts['int-1'].segments[0].content).toBe("group B's own text");
    });

    it('confirm() with nothing pending does nothing', async () => {
        const { s } = session('group-b');
        await s.open(noPrefetch);

        expect(await s.confirm()).toBe('nothing-to-save');
        expect(put).not.toHaveBeenCalled();
        expect(post).not.toHaveBeenCalled();
    });

    it('an already-published group requires confirmation before the very first save', async () => {
        groupFixtures['group-b'] = groupApi({ state: 'PUBLISHED' });
        const { s } = session('group-b');
        await s.open(noPrefetch);

        expect(s.locked.value).toBe(true);
        expect(await s.save('now')).toBe('needs-confirm');
        expect(post).not.toHaveBeenCalled();
        expect(put).not.toHaveBeenCalled();
    });

    it('treats a group with any published segment as locked even if its state says otherwise', async () => {
        const fixture = groupApi();
        fixture.posts[0].value[0].published_at = '2026-01-01T00:00:00Z';
        groupFixtures['group-b'] = fixture;
        const { s } = session('group-b');
        await s.open(noPrefetch);

        expect(s.locked.value).toBe(true);
    });

    it('a fresh open() clears the lock and any pending confirmation', async () => {
        const { s } = session('group-b');
        await s.open(noPrefetch);
        put.mockRejectedValueOnce(axiosError(409));
        await s.save('now');
        await s.save('now');

        await s.open(noPrefetch);

        expect(s.locked.value).toBe(false);
        expect(s.pendingSaveType.value).toBeNull();
        expect(s.isEditing.value).toBe(true);
    });
});

describe('save failures', () => {
    it('maps a 422 onto the channel and segment it came from and keeps the text', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        s.setCommonContent('a'.repeat(400));
        post.mockRejectedValueOnce(
            axiosError(422, {
                errors: {
                    'posts.0.value.0.content': ["Content exceeds this network's limit."],
                    publish_date: ['Pick a date.'],
                    'posts.5.value.0.content': ['Index with no channel.'],
                },
            }),
        );

        expect(await s.save('schedule')).toBe('invalid');

        expect(s.channelErrors['int-1'][0]).toEqual(["Content exceeds this network's limit."]);
        expect(s.generalErrors.value).toEqual(['Pick a date.', 'Index with no channel.']);
        expect(s.commonContent.value).toHaveLength(400);
    });

    it('clears the previous attempt\'s errors before the next one', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        post.mockRejectedValueOnce(axiosError(422, { errors: { 'posts.0.value.0.content': ['Too long.'] } }));
        await s.save('now');

        post.mockResolvedValueOnce({ data: {} });
        await s.save('now');

        expect(s.channelErrors['int-1']).toBeUndefined();
        expect(s.generalErrors.value).toEqual([]);
    });

    it('treats a missing response as a network failure and keeps the draft', async () => {
        const { s } = session();
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        s.setCommonContent('network test content');
        post.mockRejectedValueOnce(new Error('Network Error'));

        expect(await s.save('now')).toBe('failed');

        expect(s.networkError.value).toBe(true);
        expect(s.saving.value).toBe(false);
        expect(s.commonContent.value).toBe('network test content');
    });
});

describe('signatures', () => {
    const signature: SignatureDto = { id: 'sig-1', content: '— the team', is_default: false };

    it('appends the chosen signature to the last segment only, in the payload and the preview', async () => {
        const { s } = session(null, [signature]);
        await s.open(noPrefetch);
        s.setChannels(['int-1']);
        s.updateSegments('int-1', [
            { content: 'first', media_ids: [] },
            { content: 'second', media_ids: [] },
        ]);
        s.channelDrafts['int-1'].signatureId = 'sig-1';
        post.mockResolvedValueOnce({ data: {} });

        expect(s.previewSegments('int-1').map((segment) => segment.content)).toEqual(['first', 'second\n\n— the team']);

        await s.save('now');
        expect(post).toHaveBeenCalledWith(
            '/posts',
            expect.objectContaining({
                posts: [expect.objectContaining({ value: [expect.objectContaining({ content: 'first' }), expect.objectContaining({ content: 'second\n\n— the team' })] })],
            }),
        );
    });

    it('never infers a signature back out of loaded content', async () => {
        const { s } = session('group-b', [signature]);
        await s.open(noPrefetch);

        expect(s.channelDrafts['int-1'].signatureId).toBeNull();
        expect(s.signatureFor('int-1')).toBeUndefined();
    });
});
