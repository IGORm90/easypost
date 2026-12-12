import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import SharedComposer from '../SharedComposer.vue';
import EmojiPicker from '../EmojiPicker.vue';
import MediaPicker from '../../media/MediaPicker.vue';
import en from '../../../i18n/en.json';
import type { ProviderCapabilities } from '../../../stores/integrations';
import type { PostSegment } from '../types';

const get = vi.fn();

vi.mock('../../../api/client', () => ({
    api: { get: (...args: unknown[]) => get(...args) },
}));

beforeEach(() => {
    setActivePinia(createPinia());
    get.mockReset();
    get.mockResolvedValue({ data: { data: [], meta: { current_page: 1, last_page: 1 } } });
});

function capabilities(overrides: Partial<ProviderCapabilities> = {}): ProviderCapabilities {
    return {
        maxCharacters: 300,
        maxImages: 4,
        maxVideos: 1,
        supportsThreads: true,
        supportsScheduling: true,
        allowedMimeTypes: ['image/png'],
        maxFileSizeBytes: 5_000_000,
        allowsMixedMedia: false,
        maxThreadLength: 3,
        supportedMarks: [],
        requiresMedia: false,
        requiresAltText: false,
        ...overrides,
    };
}

function mountComposer(modelValue: PostSegment[], props: Record<string, unknown> = {}) {
    return mount(SharedComposer, {
        props: { modelValue, capabilities: capabilities(), counters: [], ...props },
        attachTo: document.body,
    });
}

function lastEmitted(wrapper: ReturnType<typeof mountComposer>): PostSegment[] {
    return wrapper.emitted('update:modelValue')!.at(-1)![0] as PostSegment[];
}

it('is one labelled field per message, and typing replaces only that message', async () => {
    const wrapper = mountComposer([
        { content: 'first', media_ids: ['m-1'] },
        { content: 'second', media_ids: [] },
    ]);

    const fields = wrapper.findAll('textarea');
    expect(fields).toHaveLength(2);
    expect(wrapper.find(`label[for="${fields[0].attributes('id')}"]`).text()).toBe(en.editor.composer.label);

    await fields[1].setValue('second, edited');

    expect(lastEmitted(wrapper)).toEqual([
        { content: 'first', media_ids: ['m-1'] },
        { content: 'second, edited', media_ids: [] },
    ]);
});

it('continues the thread with an empty message, and removes a reply but never the first message', async () => {
    const wrapper = mountComposer([{ content: 'first', media_ids: [] }]);

    expect(wrapper.find('[data-test="composer-remove-0"]').exists()).toBe(false);
    await wrapper.get('[data-test="composer-thread"]').trigger('click');
    expect(lastEmitted(wrapper)).toEqual([
        { content: 'first', media_ids: [] },
        { content: '', media_ids: [] },
    ]);

    await wrapper.setProps({ modelValue: lastEmitted(wrapper) });
    await wrapper.get('[data-test="composer-remove-1"]').trigger('click');
    expect(lastEmitted(wrapper)).toEqual([{ content: 'first', media_ids: [] }]);
});

it('does not offer a thread one of the channels cannot publish, and says why', () => {
    const wrapper = mountComposer([{ content: 'first', media_ids: [] }], { capabilities: capabilities({ supportsThreads: false }) });

    expect(wrapper.get('[data-test="composer-thread"]').attributes('disabled')).toBeDefined();
    expect(wrapper.text()).toContain(en.editor.composer.threadUnsupported);
});

it('stops at the shortest thread limit among the channels', () => {
    const wrapper = mountComposer(
        [
            { content: 'a', media_ids: [] },
            { content: 'b', media_ids: [] },
            { content: 'c', media_ids: [] },
        ],
        { capabilities: capabilities({ maxThreadLength: 3 }) },
    );

    expect(wrapper.get('[data-test="composer-thread"]').attributes('disabled')).toBeDefined();
});

it('inserts an emoji into the message that was last focused, not always the first', async () => {
    const wrapper = mountComposer([
        { content: 'first', media_ids: [] },
        { content: 'second', media_ids: [] },
    ]);

    const second = wrapper.findAll('textarea')[1];
    await second.trigger('focus');
    (second.element as HTMLTextAreaElement).setSelectionRange(6, 6);

    wrapper.findComponent(EmojiPicker).vm.$emit('select', '!');

    expect(lastEmitted(wrapper)[1].content).toBe('second!');
    expect(lastEmitted(wrapper)[0].content).toBe('first');
});

it('attaches media to the message that was last focused', async () => {
    const wrapper = mountComposer([
        { content: 'first', media_ids: [] },
        { content: 'second', media_ids: [] },
    ]);

    await wrapper.findAll('textarea')[1].trigger('focus');
    await wrapper.get('[data-test="composer-media"]').trigger('click');

    const picker = wrapper.findComponent(MediaPicker);
    expect(picker.props('open')).toBe(true);
    picker.vm.$emit('update:modelValue', ['m-9']);

    expect(lastEmitted(wrapper)).toEqual([
        { content: 'first', media_ids: [] },
        { content: 'second', media_ids: ['m-9'] },
    ]);
});

it("shows each channel's count against its own limit, and says in words when one is over", () => {
    const wrapper = mountComposer([{ content: 'x', media_ids: [] }], {
        counters: [
            { id: 'a', label: 'Fine channel', count: 213, limit: 500 },
            { id: 'b', label: 'Short channel', count: 318, limit: 300 },
        ],
    });

    const fine = wrapper.get('[data-test="counter-a"]');
    const over = wrapper.get('[data-test="counter-b"]');

    expect(fine.text()).toContain('213 / 500');
    expect(fine.classes()).not.toContain('text-danger');
    expect(over.text()).toContain('318 / 300');
    expect(over.classes()).toContain('text-danger');
    expect(over.attributes('aria-label')).toContain(en.editor.counter.over.replace('{n}', '18'));
});
