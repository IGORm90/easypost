import { mount } from '@vue/test-utils';
import ChannelVariations, { type VariationRow } from '../ChannelVariations.vue';
import en from '../../../i18n/en.json';

function row(overrides: Partial<VariationRow> = {}): VariationRow {
    return {
        id: 'a',
        name: 'First',
        providerName: 'Fake Network',
        providerIdentifier: 'fake',
        picture: null,
        own: false,
        hasError: false,
        ...overrides,
    };
}

function mountRows(rows: VariationRow[]) {
    return mount(ChannelVariations, {
        props: { rows },
        slots: { channel: `<template #channel="{ id, own }"><p data-test="slot">{{ id }}:{{ own }}</p></template>` },
    });
}

/**
 * Variant A replaces the per-channel tab strip with one row per channel.
 * The row must say, in words, whether the channel follows the shared text
 * or has its own — that one fact was invisible before, and is the reason
 * a channel "mysteriously" stopped picking up edits.
 */
it('says in words whether each channel follows the shared text or has its own', () => {
    const wrapper = mountRows([row(), row({ id: 'b', name: 'Second', own: true })]);

    expect(wrapper.get('[data-test="variation-a"]').text()).toContain(en.editor.variations.shared);
    expect(wrapper.get('[data-test="variation-b"]').text()).toContain(en.editor.variations.own);
});

it('opens one channel at a time, reporting it through aria-expanded, and hands the body to the parent', async () => {
    const wrapper = mountRows([row(), row({ id: 'b', name: 'Second', own: true })]);
    const toggleA = wrapper.get('[data-test="variation-toggle-a"]');
    const toggleB = wrapper.get('[data-test="variation-toggle-b"]');

    expect(toggleA.attributes('aria-expanded')).toBe('false');
    expect(wrapper.find('[data-test="slot"]').exists()).toBe(false);

    await toggleA.trigger('click');
    expect(toggleA.attributes('aria-expanded')).toBe('true');
    expect(wrapper.get('[data-test="slot"]').text()).toBe('a:false');

    await toggleB.trigger('click');
    expect(toggleA.attributes('aria-expanded')).toBe('false');
    expect(wrapper.get('[data-test="slot"]').text()).toBe('b:true');
});

it('detaches a channel that follows the shared text, and reattaches one that has its own', async () => {
    const wrapper = mountRows([row(), row({ id: 'b', name: 'Second', own: true })]);

    await wrapper.get('[data-test="variation-toggle-a"]').trigger('click');
    await wrapper.get('[data-test="variation-detach-a"]').trigger('click');
    expect(wrapper.emitted('detach')).toEqual([['a']]);

    await wrapper.get('[data-test="variation-toggle-b"]').trigger('click');
    await wrapper.get('[data-test="variation-reattach-b"]').trigger('click');
    expect(wrapper.emitted('reattach')).toEqual([['b']]);
});

it('flags a channel with a problem in words, not colour alone', () => {
    const wrapper = mountRows([row({ hasError: true })]);

    expect(wrapper.get('[data-test="variation-a"]').text()).toContain(en.editor.variations.hasError);
});

it('can be told which channel to open — the counter of a channel over its limit leads straight to it', async () => {
    const wrapper = mountRows([row(), row({ id: 'b', name: 'Second' })]);

    await wrapper.setProps({ open: 'b' });

    expect(wrapper.get('[data-test="variation-toggle-b"]').attributes('aria-expanded')).toBe('true');
});
