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
it('offers the three ways to save as one choice, scheduling first', () => {
    const wrapper = mountCard();

    expect(mode(wrapper, en.editor.publish.modeSchedule).attributes('aria-pressed')).toBe('true');
    expect(mode(wrapper, en.editor.publish.modeNow).attributes('aria-pressed')).toBe('false');
    expect(mode(wrapper, en.editor.publish.modeDraft).attributes('aria-pressed')).toBe('false');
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

it('saves a draft, with or without a date', async () => {
    const wrapper = mountCard();
    await mode(wrapper, en.editor.publish.modeDraft).trigger('click');

    expect(wrapper.find('#publish-date').exists()).toBe(true);
    expect(primary(wrapper).text()).toBe(en.editor.actions.saveDraft);
    expect(primary(wrapper).attributes('disabled')).toBeUndefined();

    await primary(wrapper).trigger('click');
    expect(wrapper.emitted('save-draft')).toHaveLength(1);
});

it('opens an existing draft on the draft choice, so saving it does not schedule it by surprise', () => {
    const wrapper = mountCard({ initialMode: 'draft', modelValue: '2026-08-20T09:00:00.000Z' });

    expect(mode(wrapper, en.editor.publish.modeDraft).attributes('aria-pressed')).toBe('true');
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
