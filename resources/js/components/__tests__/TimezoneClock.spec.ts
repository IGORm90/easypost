import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { setLocale } from '../../i18n';
import TimezoneClock from '../TimezoneClock.vue';
import { useAuthStore } from '../../stores/auth';
import { api } from '../../api/client';

vi.mock('../../router', () => ({ default: { push: vi.fn() } }));
vi.mock('../../api/client', () => ({ api: { put: vi.fn() } }));

const put = vi.mocked(api.put);

function signIn(timezone: string): void {
    useAuthStore().user = {
        id: '1', name: 'Ann', email: 'ann@example.com', timezone, locale: 'en',
        email_verified_at: null, created_at: '', updated_at: '',
    };
}

beforeEach(() => {
    setActivePinia(createPinia());
    setLocale('en');
    put.mockReset();
    vi.useFakeTimers();
    // 12:00 UTC is 16:00 in Tbilisi (+4, no DST).
    vi.setSystemTime(new Date('2026-12-06T12:00:00Z'));
});

afterEach(() => {
    vi.useRealTimers();
});

it('shows the current time in the profile time zone', () => {
    signIn('Asia/Tbilisi');
    const wrapper = mount(TimezoneClock, { props: { tone: 'nav' } });

    expect(wrapper.get('button').text()).toContain('16:00');
});

it('moves the time forward on its own', async () => {
    signIn('UTC');
    const wrapper = mount(TimezoneClock, { props: { tone: 'nav' } });
    expect(wrapper.get('button').text()).toContain('12:00');

    await vi.advanceTimersByTimeAsync(60_000);

    expect(wrapper.get('button').text()).toContain('12:01');
});

it('opens a searchable list of zones on click and narrows it as the user types', async () => {
    signIn('UTC');
    const wrapper = mount(TimezoneClock, { props: { tone: 'nav' } });
    expect(wrapper.find('[role="listbox"]').exists()).toBe(false);

    await wrapper.get('button').trigger('click');
    await wrapper.get('input[type="search"]').setValue('tbilisi');

    expect(wrapper.findAll('[role="option"]').map((o) => o.text())).toEqual(['Asia/Tbilisi']);
});

it('saves the chosen zone to the profile and shows the new time', async () => {
    signIn('UTC');
    put.mockResolvedValue({ data: { user: { ...useAuthStore().user, timezone: 'Asia/Tbilisi' } } });
    const wrapper = mount(TimezoneClock, { props: { tone: 'nav' } });

    await wrapper.get('button').trigger('click');
    await wrapper.get('input[type="search"]').setValue('tbilisi');
    await wrapper.get('[role="option"]').trigger('click');
    await flushPromises();

    expect(put).toHaveBeenCalledWith('/profile/timezone', { timezone: 'Asia/Tbilisi' });
    expect(useAuthStore().user?.timezone).toBe('Asia/Tbilisi');
    expect(wrapper.get('button').text()).toContain('16:00');
    expect(wrapper.find('[role="listbox"]').exists()).toBe(false);
});

it('keeps the old zone and says so when the save fails', async () => {
    signIn('UTC');
    put.mockRejectedValue(new Error('network'));
    const wrapper = mount(TimezoneClock, { props: { tone: 'nav' } });

    await wrapper.get('button').trigger('click');
    await wrapper.get('input[type="search"]').setValue('tbilisi');
    await wrapper.get('[role="option"]').trigger('click');
    await flushPromises();

    expect(useAuthStore().user?.timezone).toBe('UTC');
    expect(wrapper.get('button').text()).toContain('12:00');
    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
});
