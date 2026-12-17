import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import ResultPage from '../Result.vue';

vi.mock('../../../layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

/** The result itself is covered by PublishResult.spec.ts; this spec is about the page around it. */
const { PublishResultStub } = vi.hoisted(() => ({
    PublishResultStub: {
        name: 'PublishResult',
        props: { groupId: { type: String, required: true } },
        template: '<div data-test="result" />',
    },
}));

vi.mock('../../../components/posts/PublishResult.vue', () => ({ default: PublishResultStub }));

it('shows the result of the post named in the address', async () => {
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/posts/:id/result', name: 'post-result', component: ResultPage }],
    });
    await router.push('/posts/group-7/result');
    await router.isReady();

    const w = mount({ template: '<router-view />' }, { global: { plugins: [router] } });
    await flushPromises();

    expect(w.findComponent(PublishResultStub).props('groupId')).toBe('group-7');
});
