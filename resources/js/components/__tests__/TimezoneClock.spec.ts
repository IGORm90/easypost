import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { setLocale } from '../../i18n';
import TimezoneClock from '../TimezoneClock.vue';
import { useAuthStore } from '../../stores/auth';

vi.mock('../../router', () => ({ default: { push: vi.fn() } }));

function signIn(timezone: string): void {
    useAuthStore().user = {
        id: '1', name: 'Ann', email: 'ann@example.com', timezone, locale: 'en',
        email_verified_at: null, created_at: '', updated_at: '',
    };
}

beforeEach(() => {
    setActivePinia(createPinia());
    setLocale('en');
    vi.useFakeTimers();
    // 12:00 UTC is 16:00 in Tbilisi (+4, no DST).
    vi.setSystemTime(new Date('2026-12-06T12:00:00Z'));
});

afterEach(() => {
    vi.useRealTimers();
});

it('shows the current time and the zone name from the profile', () => {
    signIn('Asia/Tbilisi');
    const wrapper = mount(TimezoneClock, { props: { tone: 'nav' } });

    expect(wrapper.text()).toContain('16:00');
    expect(wrapper.text()).toContain('Asia/Tbilisi');
});

it('moves the time forward on its own', async () => {
    signIn('UTC');
    const wrapper = mount(TimezoneClock, { props: { tone: 'nav' } });
    expect(wrapper.text()).toContain('12:00');

    await vi.advanceTimersByTimeAsync(60_000);

    expect(wrapper.text()).toContain('12:01');
});

it('is display-only: nothing to click, so the zone can only be changed from the profile page', () => {
    signIn('UTC');
    const wrapper = mount(TimezoneClock, { props: { tone: 'nav' } });

    expect(wrapper.find('button').exists()).toBe(false);
    expect(wrapper.find('[role="listbox"]').exists()).toBe(false);
});
