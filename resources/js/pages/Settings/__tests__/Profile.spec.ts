import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import Profile from '../Profile.vue';
import PlanUsagePanel from '../../../components/billing/PlanUsagePanel.vue';
import { useAuthStore } from '../../../stores/auth';
import { api } from '../../../api/client';
import { i18n, setLocale } from '../../../i18n';

vi.mock('../../../api/client', () => ({
    api: { get: vi.fn(() => Promise.resolve({ data: null })), put: vi.fn(), post: vi.fn() },
}));
vi.mock('../../../layouts/AppLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }));

/*
 * «Кобальт» lays the profile out as the mockup does: personal data on the
 * left, the plan's usage and the API key on the right — the plan moved
 * here from the Team page, next to the person who pays attention to it.
 */
async function mountPage() {
    setActivePinia(createPinia());
    useAuthStore().user = { id: 'u-1', name: 'Igor Muz', email: 'igor@example.test', timezone: 'UTC', locale: 'en', email_verified_at: null, created_at: '', updated_at: '' };
    const w = mount(Profile);
    await flushPromises();

    return w;
}

it('puts personal data in one column and the plan with the API key in the other', async () => {
    const w = await mountPage();

    expect(w.get('[data-test="profile-personal"]').find('#profile-name').exists()).toBe(true);
    expect(w.get('[data-test="profile-side"]').findComponent(PlanUsagePanel).exists()).toBe(true);
    expect(w.get('[data-test="profile-side"]').text()).toContain('API');
});

it('greets the user with their initials and email above the form', async () => {
    const w = await mountPage();

    expect(w.get('[data-test="profile-personal"]').text()).toContain('IM');
    expect(w.get('[data-test="profile-personal"]').text()).toContain('igor@example.test');
});

it('lists the interface languages under their own names', async () => {
    const w = await mountPage();

    expect(w.get('#profile-locale').findAll('option').map((option) => option.text())).toEqual(['Русский', 'English']);
});

it('offers one time zone per UTC offset, labelled with offset, local time and region', async () => {
    const w = await mountPage();
    const labels = w.get('#profile-timezone').findAll('option').map((option) => option.text());

    expect(labels.some((label) => label.endsWith(' UTC'))).toBe(true);
    expect(labels.every((label) => /^UTC[+-]\d{2}:\d{2} \d{2}:\d{2} \S+$/.test(label))).toBe(true);
    expect(new Set(labels.map((label) => label.split(' ')[0])).size).toBe(labels.length);
});

it('applies the saved language to the screen and remembers it on this device', async () => {
    localStorage.clear();
    setLocale('en');
    const w = await mountPage();
    vi.mocked(api.put).mockResolvedValue({ data: { user: { ...useAuthStore().user, locale: 'ru' } } });

    await w.get('#profile-locale').setValue('ru');
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(i18n.global.locale.value).toBe('ru');
    expect(localStorage.getItem('easypost.locale')).toBe('ru');
});

function dialog(): HTMLElement | null {
    return document.body.querySelector('[role="dialog"]');
}

function dialogButton(label: string): HTMLButtonElement {
    const button = [...dialog()!.querySelectorAll('button')].find((b) => b.textContent?.trim() === label);

    return button as HTMLButtonElement;
}

it('saves straight away when the time zone was not touched', async () => {
    setLocale('en');
    const w = await mountPage();
    vi.mocked(api.put).mockReset();
    vi.mocked(api.put).mockResolvedValue({ data: { user: useAuthStore().user } });

    await w.get('#profile-name').setValue('Igor');
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(dialog()).toBeNull();
    expect(api.put).toHaveBeenCalledTimes(1);
    w.unmount();
});

it('asks for confirmation before changing the time zone, and says posts will not move', async () => {
    setLocale('en');
    const w = await mountPage();
    vi.mocked(api.put).mockReset();

    await w.get('#profile-timezone').setValue('Asia/Dubai');
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(dialog()).not.toBeNull();
    expect(dialog()!.textContent).toContain('Scheduled posts will not move');
    expect(api.put).not.toHaveBeenCalled();
    w.unmount();
});

it('saves the new time zone only after the user confirms', async () => {
    setLocale('en');
    const w = await mountPage();
    vi.mocked(api.put).mockReset();
    vi.mocked(api.put).mockResolvedValue({ data: { user: { ...useAuthStore().user, timezone: 'Asia/Dubai' } } });

    await w.get('#profile-timezone').setValue('Asia/Dubai');
    await w.get('form').trigger('submit');
    await flushPromises();
    dialogButton('Change time zone').click();
    await flushPromises();

    expect(api.put).toHaveBeenCalledWith('/profile', expect.objectContaining({ timezone: 'Asia/Dubai' }));
    expect(useAuthStore().user?.timezone).toBe('Asia/Dubai');
    expect(dialog()).toBeNull();
    w.unmount();
});

it('saves nothing when the user cancels the confirmation', async () => {
    setLocale('en');
    const w = await mountPage();
    vi.mocked(api.put).mockReset();

    await w.get('#profile-timezone').setValue('Asia/Dubai');
    await w.get('form').trigger('submit');
    await flushPromises();
    dialogButton('Cancel').click();
    await flushPromises();

    expect(api.put).not.toHaveBeenCalled();
    expect(useAuthStore().user?.timezone).toBe('UTC');
    expect(dialog()).toBeNull();
    w.unmount();
});
