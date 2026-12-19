import { mount } from '@vue/test-utils';
import ChannelPicker from '../ChannelPicker.vue';
import en from '../../../i18n/en.json';
import type { Integration, Provider } from '../../../stores/integrations';
import type { SetDto } from '../types';

/**
 * The picker could apply sets long before it could make one — a set was
 * only creatable through the API by hand (Task 1.4). These specs cover
 * the "save the current selection as a set" half: it must not offer to
 * save an empty selection (POST /api/sets rejects an empty
 * `integration_ids` outright), and the actual request belongs to the
 * parent, because this component is deliberately store-less and
 * HTTP-less — see its docblock.
 */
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
        created_at: '2026-08-01T00:00:00Z',
        updated_at: '2026-08-01T00:00:00Z',
    };
}

const PROVIDERS: Provider[] = [];

function mountPicker(modelValue: string[] = [], sets: SetDto[] = []) {
    return mount(ChannelPicker, {
        props: {
            integrations: [integration('i-1', 'First'), integration('i-2', 'Second')],
            providers: PROVIDERS,
            sets,
            modelValue,
        },
    });
}

function buttonWith(wrapper: ReturnType<typeof mountPicker>, label: string) {
    return wrapper.findAll('button').find((button) => button.text() === label);
}

it('does not offer to save a set while no channel is selected', () => {
    const w = mountPicker([]);

    expect(buttonWith(w, en.sets.saveAsSet)).toBeUndefined();
});

it('asks for a name before emitting, rather than saving an unnamed set', async () => {
    const w = mountPicker(['i-1']);

    await buttonWith(w, en.sets.saveAsSet)!.trigger('click');

    expect(w.find('[data-test="save-set-name"] input').exists()).toBe(true);
    expect(w.emitted('save-set')).toBeUndefined();

    // Blank name: the submit button stays disabled rather than letting
    // the parent discover the problem as a 422.
    expect((buttonWith(w, en.sets.save)!.element as HTMLButtonElement).disabled).toBe(true);
});

it('emits the name for the parent to POST, and closes the form again', async () => {
    const w = mountPicker(['i-1', 'i-2']);

    await buttonWith(w, en.sets.saveAsSet)!.trigger('click');
    await w.get('[data-test="save-set-name"] input').setValue('  Launch crew  ');
    await w.get('form[data-test="save-set-form"]').trigger('submit');

    // Trimmed: a name of spaces would pass `required` server-side.
    expect(w.emitted('save-set')).toEqual([['Launch crew']]);
    expect(w.find('[data-test="save-set-name"]').exists()).toBe(false);
});

it('drops the half-typed name when the form is cancelled', async () => {
    const w = mountPicker(['i-1']);

    await buttonWith(w, en.sets.saveAsSet)!.trigger('click');
    await w.get('[data-test="save-set-name"] input').setValue('Draft name');
    await buttonWith(w, en.sets.cancel)!.trigger('click');
    await buttonWith(w, en.sets.saveAsSet)!.trigger('click');

    expect((w.get('[data-test="save-set-name"] input').element as HTMLInputElement).value).toBe('');
    expect(w.emitted('save-set')).toBeUndefined();
});

it('abandons the form when the last selected channel is deselected', async () => {
    const w = mountPicker(['i-1']);

    await buttonWith(w, en.sets.saveAsSet)!.trigger('click');
    await w.setProps({ modelValue: [] });

    expect(w.find('[data-test="save-set-name"]').exists()).toBe(false);
});

/**
 * Variant A of the composer redesign: channels are a row of avatar
 * toggles above the text, not a checklist in a side column. These pin the
 * parts that are behaviour rather than looks — each toggle says whether
 * it is on (`aria-pressed`, never colour alone), a channel with no
 * picture still gets a recognisable mark, and a broken channel says so in
 * words.
 */
describe('avatar toggles', () => {
    function toggleFor(wrapper: ReturnType<typeof mountPicker>, name: string) {
        return wrapper.findAll('[data-test="channel-toggle"]').find((button) => button.text().includes(name));
    }

    it('renders each channel as a toggle button that reports its state and emits the new selection', async () => {
        const wrapper = mountPicker(['i-1']);

        expect(toggleFor(wrapper, 'First')?.attributes('aria-pressed')).toBe('true');
        expect(toggleFor(wrapper, 'Second')?.attributes('aria-pressed')).toBe('false');

        await toggleFor(wrapper, 'Second')!.trigger('click');
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([['i-1', 'i-2']]);

        await toggleFor(wrapper, 'First')!.trigger('click');
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([[]]);
    });

    it("shows the channel's picture, or its initials when it has none", () => {
        const withPicture = { ...integration('i-1', 'First'), picture: 'https://cdn.test/a.png' };
        const wrapper = mount(ChannelPicker, {
            props: { integrations: [withPicture, integration('i-2', 'Second Channel')], providers: PROVIDERS, sets: [], modelValue: [] },
        });

        expect(toggleFor(wrapper, 'First')!.find('img').attributes('src')).toBe('https://cdn.test/a.png');
        expect(toggleFor(wrapper, 'Second Channel')!.find('[data-test="channel-initials"]').text()).toBe('SC');
    });

    it('names the network in the accessible label, not only in the corner mark', () => {
        const provider = { identifier: 'fake', name: 'Fake Network' } as Provider;
        const wrapper = mount(ChannelPicker, {
            props: { integrations: [integration('i-1', 'First')], providers: [provider], sets: [], modelValue: [] },
        });

        expect(toggleFor(wrapper, 'First')!.attributes('aria-label')).toBe('First · Fake Network');
    });

    it('says in words that a channel needs reconnecting', () => {
        const broken = { ...integration('i-1', 'First'), refresh_needed: true };
        const wrapper = mount(ChannelPicker, { props: { integrations: [broken], providers: PROVIDERS, sets: [], modelValue: [] } });

        expect(toggleFor(wrapper, 'First')!.text()).toContain(en.channels.status.refreshNeeded);
    });

    it('links to the channels page in a new tab, so the unsaved post survives connecting one', () => {
        const wrapper = mountPicker();
        const link = wrapper.find('a[data-test="connect-channel"]');

        expect(link.attributes('href')).toBe('/channels');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.text()).toBe(en.editor.picker.connect);
    });
});

describe('remember switch', () => {
    function mountWith(remember?: boolean) {
        return mount(ChannelPicker, {
            props: {
                integrations: [integration('i-1', 'First')],
                providers: PROVIDERS,
                sets: [],
                modelValue: [],
                ...(remember === undefined ? {} : { remember }),
            },
        });
    }

    it('is not shown unless the editor says the selection can be remembered (a new post)', () => {
        expect(mountWith().find('[data-test="remember-channels"]').exists()).toBe(false);
    });

    it('shows the current state with a real label', () => {
        const off = mountWith(false).get('[data-test="remember-channels"]');
        const on = mountWith(true).get('[data-test="remember-channels"]');

        expect((off.element as HTMLInputElement).checked).toBe(false);
        expect((on.element as HTMLInputElement).checked).toBe(true);
        expect(mountWith(false).get('label[for="remember-channels"]').text()).toBe(en.editor.remember.label);
    });

    it('reports a flip, and does not change the selection itself', async () => {
        const w = mountWith(false);

        await w.get('[data-test="remember-channels"]').setValue(true);

        expect(w.emitted('update:remember')).toEqual([[true]]);
        expect(w.emitted('update:modelValue')).toBeUndefined();
    });
});
