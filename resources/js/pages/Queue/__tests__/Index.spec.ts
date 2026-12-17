import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import Queue from '../Index.vue';
import en from '../../../i18n/en.json';
import { useAuthStore } from '../../../stores/auth';

/*
 * The «Очередь» page: each channel's upcoming slots, free or holding a post.
 * The slot choice itself is the server's (see QueueOverviewService); this is
 * what the page makes of the answer.
 */
const get = vi.fn();
const put = vi.fn();

vi.mock('../../../api/client', () => ({
    api: { get: (...args: unknown[]) => get(...args), put: (...args: unknown[]) => put(...args) },
}));

vi.mock('../../../layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const RouterLink = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' };

function channel(overrides: Record<string, unknown> = {}) {
    return {
        id: 'int-1',
        name: 'My channel',
        provider_identifier: 'fake',
        picture: null,
        disabled: false,
        can_manage: true,
        time_slots: [],
        slots: [
            { at: '2026-08-20T09:00:00+00:00', post_group_id: 'group-1', state: 'SCHEDULED', excerpt: 'Hello world' },
            { at: '2026-08-20T13:00:00+00:00', post_group_id: null, state: null, excerpt: null },
        ],
        ...overrides,
    };
}

async function mountPage() {
    const wrapper = mount(Queue, { global: { stubs: { RouterLink } } });
    await flushPromises();

    return wrapper;
}

beforeEach(() => {
    setActivePinia(createPinia());
    useAuthStore().user = { timezone: 'Europe/Moscow' } as never;
    get.mockReset();
    put.mockReset();
});

it('asks for two weeks of slots by default', async () => {
    get.mockResolvedValueOnce({ data: [channel()] });
    await mountPage();

    expect(get).toHaveBeenCalledWith('/queue', { params: { weeks: 2 } });
});

it('shows each channel with its slots in the profile timezone, a free one saying so', async () => {
    get.mockResolvedValueOnce({ data: [channel()] });
    const wrapper = await mountPage();

    expect(wrapper.get('[data-test="queue-channel"]').text()).toContain('My channel');
    const slots = wrapper.findAll('[data-test="queue-slot"]');
    expect(slots).toHaveLength(2);
    // 09:00 UTC is 12:00 in Moscow, whatever zone the test runner is in.
    expect(slots[0].text()).toContain('12:00');
    expect(slots[1].text()).toContain(en.queue.free);
});

it('links a taken slot to its post, with the start of the text and its state', async () => {
    get.mockResolvedValueOnce({ data: [channel()] });
    const wrapper = await mountPage();

    const taken = wrapper.get('[data-test="queue-slot-post"]');
    expect(taken.text()).toContain('Hello world');
    expect(taken.text()).toContain(en.queue.state.SCHEDULED);
    expect(JSON.parse(taken.attributes('data-to') as string)).toEqual({ name: 'post-edit', params: { id: 'group-1' } });
});

it('says a channel without slots has none and points to where they are set', async () => {
    get.mockResolvedValueOnce({ data: [channel({ slots: [] })] });
    const wrapper = await mountPage();

    expect(wrapper.find('[data-test="queue-slot"]').exists()).toBe(false);
    expect(wrapper.get('[data-test="queue-no-slots"]').text()).toContain(en.queue.noSlots);
    expect(JSON.parse(wrapper.get('[data-test="queue-no-slots"] a').attributes('data-to') as string)).toEqual({ name: 'channels' });
});

it('explains the page when there are no channels at all', async () => {
    get.mockResolvedValueOnce({ data: [] });
    const wrapper = await mountPage();

    expect(wrapper.text()).toContain(en.queue.noChannels);
});

it('reloads for the chosen number of weeks', async () => {
    get.mockResolvedValue({ data: [channel()] });
    const wrapper = await mountPage();

    const four = wrapper.get('[data-test="queue-weeks"]').findAll('button').find((button) => button.text() === en.queue.weeks.replace('{count}', '4'))!;
    await four.trigger('click');
    await flushPromises();

    expect(get).toHaveBeenLastCalledWith('/queue', { params: { weeks: 4 } });
    expect(four.attributes('aria-pressed')).toBe('true');
});

it('tells the user when the queue could not be loaded', async () => {
    get.mockRejectedValueOnce(new Error('boom'));
    const wrapper = await mountPage();

    expect(wrapper.text()).toContain(en.queue.loadError);
});

/*
 * Editing the queue = editing the channel's weekly schedule (the slots every
 * queued post is placed on). The same editor and the same endpoint as the
 * channel settings; the page only brings them next to the slots they change.
 */
describe('editing a channel\'s schedule', () => {
    const editButton = (wrapper: Awaited<ReturnType<typeof mountPage>>) => wrapper.find('[data-test="queue-edit-schedule"]');

    it('offers the editor only to someone allowed to change the schedule', async () => {
        get.mockResolvedValueOnce({ data: [channel({ can_manage: false })] });
        const wrapper = await mountPage();

        expect(editButton(wrapper).exists()).toBe(false);
    });

    it('opens the weekly schedule of that channel, closed until asked', async () => {
        get.mockResolvedValueOnce({ data: [channel({ time_slots: [6 * 60] })] });
        const wrapper = await mountPage();

        expect(wrapper.find('[data-test="slot-day"]').exists()).toBe(false);

        await editButton(wrapper).trigger('click');

        expect(wrapper.findAll('[data-test="slot-chip"]')).toHaveLength(1);
    });

    it('closes without saving anything on cancel, dropping the unsaved edit', async () => {
        get.mockResolvedValueOnce({ data: [channel({ time_slots: [] })] });
        const wrapper = await mountPage();

        await editButton(wrapper).trigger('click');
        await wrapper.get('[data-test="slot-add"]').trigger('click');
        expect(wrapper.findAll('[data-test="slot-chip"]')).toHaveLength(1);

        await wrapper.get('[data-test="queue-schedule-cancel"]').trigger('click');
        await editButton(wrapper).trigger('click');

        expect(put).not.toHaveBeenCalled();
        expect(wrapper.findAll('[data-test="slot-chip"]')).toHaveLength(0);
    });

    it('saves the edited schedule to the channel and reloads the queue', async () => {
        get.mockResolvedValue({ data: [channel({ time_slots: [] })] });
        put.mockResolvedValueOnce({ data: { id: 'int-1', provider_identifier: 'fake', name: 'My channel', time_slots: [360] } });
        const wrapper = await mountPage();

        await editButton(wrapper).trigger('click');
        await wrapper.get('[data-test="slot-add"]').trigger('click'); // Monday 09:00 Moscow = 06:00 UTC
        await wrapper.get('[data-test="queue-schedule-save"]').trigger('click');
        await flushPromises();

        expect(put).toHaveBeenCalledWith('/integrations/int-1', { time_slots: [360] });
        expect(get).toHaveBeenCalledTimes(2);
        expect(wrapper.find('[data-test="slot-day"]').exists()).toBe(false);
    });

    it('keeps the editor open and says so when the schedule could not be saved', async () => {
        get.mockResolvedValueOnce({ data: [channel()] });
        put.mockRejectedValueOnce({ isAxiosError: true, response: { status: 403, data: {} } });
        const wrapper = await mountPage();

        await editButton(wrapper).trigger('click');
        await wrapper.get('[data-test="queue-schedule-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain(en.queue.scheduleSaveFailed);
        expect(wrapper.find('[data-test="slot-day"]').exists()).toBe(true);
    });
});
