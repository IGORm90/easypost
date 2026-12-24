import { mount, flushPromises } from '@vue/test-utils';
import ScheduleControls from '../ScheduleControls.vue';
import en from '../../../i18n/en.json';
import type { Integration } from '../../../stores/integrations';

const get = vi.fn();

vi.mock('../../../api/client', () => ({
    api: { get: (...args: unknown[]) => get(...args) },
}));

beforeEach(() => get.mockReset());

function integration(id: string, name: string): Integration {
    return {
        id,
        provider_identifier: 'fake',
        name,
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

function mountCard(props: Record<string, unknown> = {}) {
    return mount(ScheduleControls, {
        props: {
            modelValue: null,
            integrations: [integration('int-1', 'First')],
            saving: false,
            timezone: 'Europe/Moscow',
            repeat: { unit: null, interval: 1, until: null },
            ...props,
        },
    });
}

function mode(wrapper: ReturnType<typeof mountCard>, label: string) {
    return wrapper.get('[data-test="publish-mode"]').findAll('button').find((button) => button.text() === label)!;
}

const primary = (wrapper: ReturnType<typeof mountCard>) => wrapper.get('[data-test="publish-primary"]');

/**
 * Variant A: the three save actions became one choice ("now / at a time /
 * draft") and ONE primary button that says what it is about to do —
 * including when. The old footer offered three buttons side by side, and
 * the blue one was disabled with no word as to why.
 */
it('offers "now" or "at a time" as one choice, scheduling first — a draft is not a third way to publish', () => {
    const wrapper = mountCard();
    const options = wrapper.get('[data-test="publish-mode"]').findAll('button');

    expect(options.map((option) => option.text())).toEqual([en.editor.publish.modeNow, en.editor.publish.modeSchedule, en.editor.publish.modeQueue]);
    expect(mode(wrapper, en.editor.publish.modeSchedule).attributes('aria-pressed')).toBe('true');
});

it('names the moment on the schedule button, in the profile timezone', async () => {
    const wrapper = mountCard({ modelValue: '2026-08-20T09:00:00.000Z' });

    // 09:00 UTC is 12:00 in Moscow — never the test runner's own zone.
    expect(primary(wrapper).text()).toContain(en.editor.publish.scheduleFor.replace(' {when}', ''));
    expect(primary(wrapper).text()).toContain('12:00');

    await primary(wrapper).trigger('click');
    expect(wrapper.emitted('save-schedule')).toHaveLength(1);
});

it('says why it cannot schedule yet instead of just greying the button out', () => {
    const wrapper = mountCard();

    expect(primary(wrapper).attributes('disabled')).toBeDefined();
    expect(wrapper.text()).toContain(en.editor.publish.needsDate);
});

it('publishes now without asking for a date', async () => {
    const wrapper = mountCard();
    await mode(wrapper, en.editor.publish.modeNow).trigger('click');

    expect(wrapper.find('#publish-date').exists()).toBe(false);
    expect(primary(wrapper).text()).toBe(en.editor.actions.publishNow);

    await primary(wrapper).trigger('click');
    expect(wrapper.emitted('save-now')).toHaveLength(1);
});

/*
 * Saving a draft is not a way to publish, so it is not a tab beside "now"
 * and "at a time": it is a quieter button under the primary one, there in
 * either mode, and never blocked by a missing date.
 */
it.each([
    ['at a time', en.editor.publish.modeSchedule],
    ['now', en.editor.publish.modeNow],
])('saves a draft from under the primary button when publishing %s, date or no date', async (_label, modeLabel) => {
    const wrapper = mountCard();
    await mode(wrapper, modeLabel).trigger('click');

    const draft = wrapper.get('[data-test="save-draft"]');
    expect(draft.text()).toBe(en.editor.actions.saveAsDraft);
    expect(draft.attributes('disabled')).toBeUndefined();
    // The card keeps one primary button (color.md §3.1).
    expect(draft.classes()).not.toContain('bg-primary');

    await draft.trigger('click');
    expect(wrapper.emitted('save-draft')).toHaveLength(1);
    expect(wrapper.emitted('save-schedule')).toBeUndefined();
    expect(wrapper.emitted('save-now')).toBeUndefined();
});

it('finds a free slot for the only selected channel without asking which one', async () => {
    get.mockResolvedValueOnce({ data: { publish_date: '2026-08-20T09:00:00.000Z' } });
    const wrapper = mountCard();

    expect(wrapper.find('#slot-integration').exists()).toBe(false);
    await wrapper.get('[data-test="find-slot"]').trigger('click');
    await flushPromises();

    expect(get).toHaveBeenCalledWith('/posts/find-slot', { params: { integration_id: 'int-1', count: 4 } });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['2026-08-20T09:00:00.000Z']);
});

it('asks which channel to find a slot for only when there is more than one', async () => {
    const wrapper = mountCard({ integrations: [integration('int-1', 'First'), integration('int-2', 'Second')] });

    const select = wrapper.get('#slot-integration');
    expect((select.element as HTMLSelectElement).value).toBe('int-1');
    expect(wrapper.find(`label[for="slot-integration"]`).exists()).toBe(true);
});

it('says how many channels the post goes to', () => {
    const wrapper = mountCard({ integrations: [integration('int-1', 'First'), integration('int-2', 'Second')] });

    expect(wrapper.get('[data-test="publish-summary"]').text()).toBe(en.editor.publish.channelCount.replace('{count}', '2'));
});

/*
 * «В очередь»: the client does not pick the time. The card only shows the
 * nearest slot as a hint (the server picks the real one on save) and sends
 * `save-queue`.
 */
describe('queue mode', () => {
    const bothIds = { integrations: [integration('int-1', 'First'), integration('int-2', 'Second')] };

    it('asks for the nearest slot across every selected channel and shows it, with no date field', async () => {
        get.mockResolvedValueOnce({ data: { publish_date: '2026-08-20T09:00:00.000Z', publish_dates: ['2026-08-20T09:00:00.000Z'] } });
        const wrapper = mountCard(bothIds);

        await mode(wrapper, en.editor.publish.modeQueue).trigger('click');
        await flushPromises();

        expect(get).toHaveBeenCalledWith('/posts/find-slot', { params: { integration_id: ['int-1', 'int-2'], count: 1 } });
        expect(wrapper.find('#publish-date').exists()).toBe(false);
        // 09:00 UTC is 12:00 in Moscow.
        expect(wrapper.get('[data-test="queue-hint"]').text()).toContain('12:00');
        expect(wrapper.emitted('update:queueHint')?.at(-1)).toEqual(['2026-08-20T09:00:00.000Z']);
    });

    it('saves into the queue from the primary button', async () => {
        get.mockResolvedValueOnce({ data: { publish_date: '2026-08-20T09:00:00.000Z' } });
        const wrapper = mountCard();

        await mode(wrapper, en.editor.publish.modeQueue).trigger('click');
        await flushPromises();

        expect(primary(wrapper).text()).toBe(en.editor.publish.queueNow);
        await primary(wrapper).trigger('click');

        expect(wrapper.emitted('save-queue')).toHaveLength(1);
        expect(wrapper.emitted('save-schedule')).toBeUndefined();
    });

    it('says there are no slots, and will not queue, when the server finds none', async () => {
        get.mockRejectedValueOnce({ isAxiosError: true, response: { status: 422 } });
        const wrapper = mountCard();

        await mode(wrapper, en.editor.publish.modeQueue).trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain(en.editor.publish.noSlots);
        expect(primary(wrapper).attributes('disabled')).toBeDefined();
        expect(wrapper.emitted('update:queueHint')?.at(-1)).toEqual([null]);
    });

    it('still saves a draft from queue mode', async () => {
        get.mockResolvedValueOnce({ data: { publish_date: '2026-08-20T09:00:00.000Z' } });
        const wrapper = mountCard();

        await mode(wrapper, en.editor.publish.modeQueue).trigger('click');
        await wrapper.get('[data-test="save-draft"]').trigger('click');

        expect(wrapper.emitted('save-draft')).toHaveLength(1);
    });
});

/*
 * Quick times: the three most common times of day across the selected
 * channels' slots, in the profile timezone; 11:00 / 15:00 / 19:00 when no
 * channel has slots to learn from.
 */
describe('quick times', () => {
    const presets = (wrapper: ReturnType<typeof mountCard>) => wrapper.findAll('[data-test="time-preset"]').map((button) => button.text());

    it('falls back to 11:00 / 15:00 / 19:00 when the channels have no slots', () => {
        expect(presets(mountCard())).toEqual(['11:00', '15:00', '19:00']);
    });

    it('offers the most frequent slot times of the selected channels instead', () => {
        // Minutes from Monday 00:00 UTC; Moscow is UTC+3, so 06:00 UTC is 09:00 and 15:30 UTC is 18:30.
        const day = 24 * 60;
        const slots = [6 * 60, day + 6 * 60, 2 * day + 6 * 60, 15 * 60 + 30, day + 15 * 60 + 30, 9 * 60];
        const wrapper = mountCard({ integrations: [{ ...integration('int-1', 'First'), time_slots: slots }] });

        expect(presets(wrapper)).toEqual(['09:00', '12:00', '18:30']);
    });

    it('puts the time on the day already chosen, keeping the date', async () => {
        const wrapper = mountCard({ modelValue: '2026-08-20T09:00:00.000Z' }); // Aug 20, 12:00 Moscow

        await wrapper.findAll('[data-test="time-preset"]')[2].trigger('click'); // 19:00

        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['2026-08-20T16:00:00.000Z']);
    });

    it('is not shown in queue mode, where the server chooses the time', async () => {
        get.mockResolvedValueOnce({ data: { publish_date: '2026-08-20T09:00:00.000Z' } });
        const wrapper = mountCard();

        await mode(wrapper, en.editor.publish.modeQueue).trigger('click');

        expect(wrapper.find('[data-test="time-preset"]').exists()).toBe(false);
    });
});

describe('remembered mode', () => {
    it('opens on the queue when that is the mode the person used last, and asks for the slot at once', async () => {
        get.mockResolvedValueOnce({ data: { publish_date: '2026-08-20T09:00:00.000Z' } });
        const wrapper = mountCard({ preferredMode: 'queue' });
        await flushPromises();

        expect(mode(wrapper, en.editor.publish.modeQueue).attributes('aria-pressed')).toBe('true');
        expect(get).toHaveBeenCalledWith('/posts/find-slot', { params: { integration_id: ['int-1'], count: 1 } });
    });

    it('opens on «pick a time» when the post already has a date, whatever was used last', () => {
        const wrapper = mountCard({ preferredMode: 'queue', modelValue: '2026-08-20T09:00:00.000Z' });

        expect(mode(wrapper, en.editor.publish.modeSchedule).attributes('aria-pressed')).toBe('true');
        expect(get).not.toHaveBeenCalled();
    });

    it('opens on «pick a time» when nothing is remembered', () => {
        const wrapper = mountCard();

        expect(mode(wrapper, en.editor.publish.modeSchedule).attributes('aria-pressed')).toBe('true');
    });

    it('reports the mode the person chooses, so it can be remembered', async () => {
        get.mockResolvedValue({ data: { publish_date: '2026-08-20T09:00:00.000Z' } });
        const wrapper = mountCard();

        await mode(wrapper, en.editor.publish.modeQueue).trigger('click');
        await mode(wrapper, en.editor.publish.modeSchedule).trigger('click');

        expect(wrapper.emitted('mode-chosen')).toEqual([['queue'], ['at']]);
    });

    it('never remembers «now»: it is the one mode that cannot be taken back', async () => {
        const wrapper = mountCard();

        await mode(wrapper, en.editor.publish.modeNow).trigger('click');

        expect(wrapper.emitted('mode-chosen')).toBeUndefined();
    });

    it('does not report the mode it opened on', async () => {
        get.mockResolvedValueOnce({ data: { publish_date: '2026-08-20T09:00:00.000Z' } });
        const wrapper = mountCard({ preferredMode: 'queue' });
        await flushPromises();

        expect(wrapper.emitted('mode-chosen')).toBeUndefined();
    });
});

// «Срок входа»: picking a time after a channel's sign-in runs out does not
// block saving — the user may well reconnect before then — but it says
// so, naming the channel, because otherwise the post simply fails later.
describe('a channel whose sign-in expires before the publish time', () => {
    const expiring = (expires: string | null): Integration => ({ ...integration('int-2', 'Ada on LinkedIn'), login_expires_at: expires });

    it('is named in a warning that does not block scheduling', () => {
        const wrapper = mountCard({
            modelValue: '2026-12-31T09:00:00.000Z',
            integrations: [integration('int-1', 'First'), expiring('2026-12-30T00:00:00Z')],
        });

        const warning = wrapper.get('[data-test="login-expires-warning"]');
        expect(warning.text()).toContain('Ada on LinkedIn');
        expect(warning.text()).not.toContain('First');
        expect(primary(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('says nothing when the sign-in outlasts the publish time', () => {
        const wrapper = mountCard({ modelValue: '2026-12-29T09:00:00.000Z', integrations: [expiring('2026-12-30T00:00:00Z')] });

        expect(wrapper.find('[data-test="login-expires-warning"]').exists()).toBe(false);
    });

    it('says nothing in queue mode, where the publish time is not known yet', async () => {
        get.mockResolvedValue({ data: { publish_date: '2027-01-05T09:00:00Z' } });
        const wrapper = mountCard({ modelValue: null, integrations: [expiring('2026-12-30T00:00:00Z')] });

        await mode(wrapper, en.editor.publish.modeQueue).trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-test="login-expires-warning"]').exists()).toBe(false);
    });
});
