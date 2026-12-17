import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import EditorPage from '../Editor.vue';
import en from '../../../i18n/en.json';

vi.mock('../../../layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

/** The editor itself is covered by PostEditor.spec.ts; this spec is about the page around it. */
// vi.hoisted: vi.mock below is hoisted above every import and declaration.
const { PostEditorStub } = vi.hoisted(() => ({
    PostEditorStub: {
        name: 'PostEditor',
        props: { groupId: { type: String, default: null } },
        emits: ['saved', 'close', 'dirty', 'published'],
        template: '<div data-test="editor" />',
    },
}));

vi.mock('../../../components/editor/PostEditor.vue', () => ({ default: PostEditorStub }));

function makeRouter() {
    return createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/calendar', name: 'home', component: { template: '<div />' } },
            { path: '/channels', name: 'channels', component: { template: '<div />' } },
            { path: '/posts/new', name: 'post-create', component: EditorPage },
            { path: '/posts/:id/edit', name: 'post-edit', component: EditorPage },
            { path: '/posts/:id/result', name: 'post-result', component: { template: '<div />' } },
        ],
    });
}

async function mountAt(path: string) {
    const router = makeRouter();
    await router.push(path);
    await router.isReady();

    const w = mount({ template: '<router-view />' }, { global: { plugins: [router] } });
    await flushPromises();

    return { w, router, editor: () => w.findComponent(PostEditorStub) };
}

const confirm = vi.fn();

beforeEach(() => {
    confirm.mockReset();
    // happy-dom ships no window.confirm at all (same as Sets.spec.ts).
    Object.defineProperty(window, 'confirm', { value: confirm, configurable: true, writable: true });
});

it('composes a new post at /posts/new', async () => {
    const { editor } = await mountAt('/posts/new');

    expect(editor().props('groupId')).toBeNull();
});

it('edits the post named in the address', async () => {
    const { editor } = await mountAt('/posts/group-7/edit');

    expect(editor().props('groupId')).toBe('group-7');
});

it('goes to the calendar once the post is saved — where the post now is', async () => {
    const { editor, router } = await mountAt('/posts/new');

    editor().vm.$emit('dirty', true);
    editor().vm.$emit('saved');
    await flushPromises();

    expect(router.currentRoute.value.name).toBe('home');
});

it('goes back to the calendar on cancel', async () => {
    const { editor, router } = await mountAt('/posts/new');

    editor().vm.$emit('close');
    await flushPromises();

    expect(router.currentRoute.value.name).toBe('home');
});

/*
 * The modal composer could only be closed deliberately (no backdrop
 * click). A page can be left by any sidebar link, so it asks first —
 * but only when there is something to lose.
 */
it('asks before leaving with unsaved changes, and stays when told to', async () => {
    confirm.mockReturnValue(false);
    const { editor, router } = await mountAt('/posts/new');

    editor().vm.$emit('dirty', true);
    await router.push('/channels');
    await flushPromises();

    expect(confirm).toHaveBeenCalledWith(en.editor.leaveConfirm);
    expect(router.currentRoute.value.name).toBe('post-create');

    confirm.mockReturnValue(true);
    await router.push('/channels');
    expect(router.currentRoute.value.name).toBe('channels');
});

it('leaves without asking when nothing changed', async () => {
    const { router } = await mountAt('/posts/new');

    await router.push('/channels');

    expect(confirm).not.toHaveBeenCalled();
    expect(router.currentRoute.value.name).toBe('channels');
});

it('moves on to the result screen when the post it opened turns out to be fully published', async () => {
    const { editor, router } = await mountAt('/posts/group-7/edit');

    editor().vm.$emit('published');
    await flushPromises();

    expect(router.currentRoute.value.name).toBe('post-result');
    expect(router.currentRoute.value.params.id).toBe('group-7');
    // It replaced the edit address: Back must not bounce into a redirect loop.
    await router.back();
    expect(router.currentRoute.value.name).not.toBe('post-edit');
});
