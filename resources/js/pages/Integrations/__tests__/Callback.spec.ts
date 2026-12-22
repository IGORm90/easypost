import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createRouter, createWebHistory } from 'vue-router';
import Callback from '../Callback.vue';
import { i18n } from '../../../i18n';

const post = vi.fn();

vi.mock('../../../api/client', () => ({
    api: { post: (...args: unknown[]) => post(...args) },
}));

vi.mock('../../../layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

async function mountAt(query: Record<string, string>) {
    const router = createRouter({
        history: createWebHistory(),
        routes: [
            { path: '/integrations/callback', name: 'callback', component: Callback },
            { path: '/channels', name: 'channels', component: { template: '<div />' } },
        ],
    });

    router.push({ path: '/integrations/callback', query });
    await router.isReady();

    const w = mount(Callback, { global: { plugins: [router] } });
    await flushPromises();

    return w;
}

beforeEach(() => {
    setActivePinia(createPinia());
    i18n.global.locale.value = 'en';
    post.mockReset();
    localStorage.clear();
    localStorage.setItem('channel_connect_pending', JSON.stringify({ provider: 'fake', state: 'the-state', extra: {}, created_at: Date.now() }));
});

// Task 36 fix round 1, Minor 5: a 402 from the callback request already
// shows the global warning toast (api/client.ts's interceptor) — this
// page's own `text-danger` alert line must not also render for that
// event (color.md §3.8). Callback.vue still moves `status` to 'error'
// (see its `limitExceeded` ref) so the "Back to channels" button appears
// exactly like every other terminal failure — only the red text itself
// is suppressed.
it('shows no local error text for a 402, but still offers a way back to channels', async () => {
    post.mockRejectedValueOnce({ isAxiosError: true, response: { status: 402, data: { message: 'limit reached' } } });

    const w = await mountAt({ state: 'the-state' });

    expect(w.find('[role="alert"]').exists()).toBe(false);
    expect(w.text()).toContain('Back to channels');
});

it('still shows local error text for a generic failure', async () => {
    post.mockRejectedValueOnce({ isAxiosError: true, response: { status: 500, data: {} } });

    const w = await mountAt({ state: 'the-state' });

    expect(w.find('[role="alert"]').exists()).toBe(true);
});

// Task 37: the pending record now moves from sessionStorage to
// localStorage — it is written on /channels and must be read in the new
// tab a fast-connect provider's login opened. localStorage outlives the
// browser session sessionStorage did, so a record left behind by an
// abandoned connect must not be honoured by some unrelated later visit —
// treated exactly like no pending record at all: invalid state.
it('treats a pending record older than 15 minutes as absent', async () => {
    localStorage.setItem(
        'channel_connect_pending',
        JSON.stringify({ provider: 'fake', state: 'the-state', extra: {}, created_at: Date.now() - 16 * 60 * 1000 }),
    );

    const w = await mountAt({ state: 'the-state' });

    expect(post).not.toHaveBeenCalled();
    expect(w.find('[role="alert"]').exists()).toBe(true);
});

it('completes the callback normally when the pending record is fresh', async () => {
    post.mockResolvedValueOnce({ data: { id: 'i-1', name: 'Release notes' } });

    const w = await mountAt({ state: 'the-state' });

    expect(post).toHaveBeenCalledWith('/integrations/fake/callback', { state: 'the-state' });
    expect(w.text()).toContain('Release notes');
});

// --- choosing channels after the sign-in ------------------------------------
//
// One sign-in can offer several channels (a Facebook login owns many pages).
// The callback then answers 200 `selection_required` instead of a channel,
// and nothing is connected until the user ticks some and confirms.

const selectionResponse = {
    selection_required: true,
    selection_id: 'sel-1',
    options: [
        { value: 'p1', label: 'Page One', picture: null, connected: false },
        { value: 'p2', label: 'Page Two', picture: 'https://cdn.test/p2.jpg', connected: true },
    ],
};

it('lists the offered channels as labelled checkboxes instead of connecting', async () => {
    post.mockResolvedValueOnce({ data: selectionResponse });

    const w = await mountAt({ state: 'the-state' });

    const boxes = w.findAll('input[type="checkbox"]');
    expect(boxes).toHaveLength(2);
    expect(w.find('label').text()).toContain('Page One');
    expect(w.text()).toContain('Page Two');
    // The already-connected page says so in words, not by colour alone.
    expect(w.text()).toContain('Already connected');
    expect(post).toHaveBeenCalledTimes(1);
});

it('keeps the confirm button off until something is ticked', async () => {
    post.mockResolvedValueOnce({ data: selectionResponse });

    const w = await mountAt({ state: 'the-state' });

    const confirm = () => w.find('button[data-test="confirm-selection"]');
    expect(confirm().attributes('disabled')).toBeDefined();

    await w.findAll('input[type="checkbox"]')[0].setValue(true);

    expect(confirm().attributes('disabled')).toBeUndefined();
});

it('posts the ticked values with the selection id and reports how many channels were connected', async () => {
    post.mockResolvedValueOnce({ data: selectionResponse });
    post.mockResolvedValueOnce({
        data: { data: [{ id: 'i-1', name: 'Page One' }, { id: 'i-2', name: 'Page Two' }] },
    });

    const w = await mountAt({ state: 'the-state' });
    await w.findAll('input[type="checkbox"]')[0].setValue(true);
    await w.findAll('input[type="checkbox"]')[1].setValue(true);
    await w.find('button[data-test="confirm-selection"]').trigger('click');
    await flushPromises();

    expect(post).toHaveBeenLastCalledWith('/integrations/fake/select', { selection_id: 'sel-1', values: ['p1', 'p2'] });
    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
    expect(w.find('[role="status"]').text()).toContain('2');
    expect(w.text()).toContain('Back to channels');
});

it('explains an empty list instead of showing an empty picker', async () => {
    post.mockResolvedValueOnce({ data: { selection_required: true, selection_id: null, options: [] } });

    const w = await mountAt({ state: 'the-state' });

    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
    const alert = w.find('[role="alert"]').text();

    // Names both causes (no page at all / no right to publish to it) and the
    // way out, instead of the vague "no channels available".
    expect(alert).toContain('No pages were found');
    expect(alert).toContain('no page yet');
    expect(alert).toContain('full access');
    expect(w.text()).toContain('Back to channels');
});

it('tells the user to start again when the selection expired (410)', async () => {
    post.mockResolvedValueOnce({ data: selectionResponse });
    post.mockRejectedValueOnce({ isAxiosError: true, response: { status: 410, data: { message: 'raw server text' } } });

    const w = await mountAt({ state: 'the-state' });
    await w.findAll('input[type="checkbox"]')[0].setValue(true);
    await w.find('button[data-test="confirm-selection"]').trigger('click');
    await flushPromises();

    expect(w.find('[role="alert"]').text()).toContain('expired');
    expect(w.text()).not.toContain('raw server text');
    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
});

it('keeps the picker open after a 402 so the user can untick, without a local error line', async () => {
    post.mockResolvedValueOnce({ data: selectionResponse });
    post.mockRejectedValueOnce({ isAxiosError: true, response: { status: 402, data: { message: 'limit reached' } } });

    const w = await mountAt({ state: 'the-state' });
    await w.findAll('input[type="checkbox"]')[0].setValue(true);
    await w.find('button[data-test="confirm-selection"]').trigger('click');
    await flushPromises();

    expect(w.find('[role="alert"]').exists()).toBe(false);
    expect(w.findAll('input[type="checkbox"]')).toHaveLength(2);
});

it('keeps the picker open after a 422 and says some channels are unavailable', async () => {
    post.mockResolvedValueOnce({ data: selectionResponse });
    post.mockRejectedValueOnce({ isAxiosError: true, response: { status: 422, data: { values: ['p1'] } } });

    const w = await mountAt({ state: 'the-state' });
    await w.findAll('input[type="checkbox"]')[0].setValue(true);
    await w.find('button[data-test="confirm-selection"]').trigger('click');
    await flushPromises();

    expect(w.find('[role="alert"]').text()).toContain('no longer available');
    expect(w.findAll('input[type="checkbox"]')).toHaveLength(2);
});
