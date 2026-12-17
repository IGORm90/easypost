import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import NoticeToast from '../NoticeToast.vue';
import { useNoticeStore } from '../../../stores/notice';

beforeEach(() => setActivePinia(createPinia()));

const mountToast = () => mount(NoticeToast, { global: { stubs: { teleport: true } } });

it('renders nothing while there is no notice', () => {
    expect(mountToast().find('[data-test="notice-toast"]').exists()).toBe(false);
});

it('shows the notice and goes away when dismissed', async () => {
    const wrapper = mountToast();
    useNoticeStore().show('Queued for Thu, Aug 20, 12:00 PM');
    await wrapper.vm.$nextTick();

    expect(wrapper.get('[data-test="notice-toast"]').text()).toContain('Queued for Thu, Aug 20, 12:00 PM');

    await wrapper.get('button').trigger('click');

    expect(useNoticeStore().message).toBeNull();
    expect(wrapper.find('[data-test="notice-toast"]').exists()).toBe(false);
});
