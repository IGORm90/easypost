import { mount } from '@vue/test-utils';
import ListFilters from '../ListFilters.vue';
import { i18n } from '../../../i18n';
import { emptyListFilters, type ListFilterState } from '../../../utils/postListFilters';

const channels = [
    { id: 'a', name: 'Alpha', provider_identifier: 'x', picture: null },
    { id: 'b', name: 'Beta', provider_identifier: 'y', picture: 'https://cdn.test/b.png' },
];
const providers = [
    { id: 'x', name: 'Network X' },
    { id: 'y', name: 'Network Y' },
];

beforeEach(() => {
    i18n.global.locale.value = 'en';
});

function mountFilters(modelValue: ListFilterState = emptyListFilters(), props: Record<string, unknown> = {}) {
    return mount(ListFilters, {
        props: { modelValue, channels, providers, defaultSort: 'publish_at_desc', canReset: false, ...props },
        global: { plugins: [i18n] },
    });
}

function lastModel(w: ReturnType<typeof mountFilters>): ListFilterState {
    return w.emitted('update:modelValue')!.at(-1)![0] as ListFilterState;
}

it('gives every control a real label', () => {
    const w = mountFilters();

    for (const control of w.findAll('select, input')) {
        const id = control.attributes('id');
        const labelled = control.element.closest('label') !== null || (id && w.find(`label[for="${id}"]`).exists());

        expect(labelled || control.attributes('aria-label')).toBeTruthy();
    }
});

it('picks a period preset, and reveals the two date fields only for a custom range', async () => {
    const w = mountFilters();
    expect(w.find('input[type="date"]').exists()).toBe(false);

    const thirty = w.findAll('[data-test="period"] button').find((b) => b.text() === '30 days')!;
    await thirty.trigger('click');
    expect(lastModel(w).period).toBe('30');

    const custom = mountFilters({ ...emptyListFilters(), period: 'custom' });
    expect(custom.findAll('input[type="date"]')).toHaveLength(2);
});

it('marks the active period without spending the primary colour', () => {
    const w = mountFilters({ ...emptyListFilters(), period: '7' });
    const active = w.findAll('[data-test="period"] button').find((b) => b.attributes('aria-pressed') === 'true')!;

    expect(active.text()).toBe('7 days');
    expect(active.classes().filter((name) => /^(?:bg|text|border)-primary/.test(name))).toEqual([]);
});

it('ticks channels and reports their ids', async () => {
    const w = mountFilters();

    await w.get('[data-test="channels-toggle"]').trigger('click');
    expect(w.get('[data-test="channels-toggle"]').attributes('aria-expanded')).toBe('true');

    await w.findAll('[data-test="channel-option"] input')[1].setValue(true);
    expect(lastModel(w).integrations).toEqual(['b']);
});

it('shows how many channels are selected on the toggle', () => {
    const w = mountFilters({ ...emptyListFilters(), integrations: ['a', 'b'] });

    expect(w.get('[data-test="channels-toggle"]').text()).toContain('2');
});

it('selects a network and a sort order', async () => {
    const w = mountFilters();

    await w.get('[data-test="provider"]').setValue('y');
    expect(lastModel(w).providers).toEqual(['y']);

    await w.get('[data-test="provider"]').setValue('');
    expect(lastModel(w).providers).toEqual([]);

    await w.get('[data-test="sort"]').setValue('publish_at_asc');
    expect(lastModel(w).sort).toBe('publish_at_asc');
});

it('shows the order the server will use while none is chosen', () => {
    const w = mountFilters(emptyListFilters(), { defaultSort: 'updated_at_desc' });

    expect((w.get('[data-test="sort"]').element as HTMLSelectElement).value).toBe('updated_at_desc');
});

it('reports what is typed in the search box', async () => {
    const w = mountFilters();

    await w.get('[data-test="search"]').setValue('launch');
    expect(lastModel(w).q).toBe('launch');
});

it('enables the reset button only when there is something to reset', async () => {
    expect(mountFilters().get('[data-test="reset"]').attributes('disabled')).toBeDefined();

    const w = mountFilters(emptyListFilters(), { canReset: true });
    expect(w.get('[data-test="reset"]').attributes('disabled')).toBeUndefined();

    await w.get('[data-test="reset"]').trigger('click');
    expect(w.emitted('reset')).toHaveLength(1);
});
