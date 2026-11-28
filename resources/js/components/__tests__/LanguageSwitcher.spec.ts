import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { i18n, setLocale } from '../../i18n';
import LanguageSwitcher from '../LanguageSwitcher.vue';
import { useAuthStore } from '../../stores/auth';
import { api } from '../../api/client';

vi.mock('../../router', () => ({ default: { push: vi.fn() } }));
vi.mock('../../api/client', () => ({ api: { put: vi.fn() } }));

const put = vi.mocked(api.put);

function signIn(locale: string): void {
    useAuthStore().user = {
        id: '1', name: 'Ann', email: 'ann@example.com', timezone: 'UTC', locale,
        email_verified_at: null, created_at: '', updated_at: '',
    };
}

beforeEach(() => {
    setActivePinia(createPinia());
    localStorage.clear();
    setLocale('ru');
    put.mockReset();
});

it('offers each language under its own name and a real label', () => {
    const wrapper = mount(LanguageSwitcher);

    expect(wrapper.findAll('option').map((option) => option.text())).toEqual(['Русский', 'English']);
    expect(wrapper.get('select').attributes('aria-label')).toBe('Язык интерфейса');
    expect((wrapper.get('select').element as HTMLSelectElement).value).toBe('ru');
});

it('switches a guest at once, remembers it on the device and sends nothing to the server', async () => {
    const wrapper = mount(LanguageSwitcher);

    await wrapper.get('select').setValue('en');
    await flushPromises();

    expect(i18n.global.locale.value).toBe('en');
    expect(localStorage.getItem('easypost.locale')).toBe('en');
    expect(put).not.toHaveBeenCalled();
});

it('saves a signed-in user\'s choice to the profile and keeps the store in step', async () => {
    signIn('ru');
    put.mockResolvedValue({ data: { user: { ...useAuthStore().user, locale: 'en' } } });
    const wrapper = mount(LanguageSwitcher);

    await wrapper.get('select').setValue('en');
    // The screen changes before the server answers.
    expect(i18n.global.locale.value).toBe('en');
    await flushPromises();

    expect(put).toHaveBeenCalledWith('/profile/locale', { locale: 'en' });
    expect(useAuthStore().user?.locale).toBe('en');
    expect(i18n.global.locale.value).toBe('en');
    expect(localStorage.getItem('easypost.locale')).toBe('en');
});

it('rolls the language back and says so when saving the profile fails', async () => {
    signIn('ru');
    put.mockRejectedValue(new Error('network'));
    const wrapper = mount(LanguageSwitcher);

    await wrapper.get('select').setValue('en');
    await flushPromises();

    expect(i18n.global.locale.value).toBe('ru');
    expect(localStorage.getItem('easypost.locale')).toBe('ru');
    expect(useAuthStore().user?.locale).toBe('ru');
    expect((wrapper.get('select').element as HTMLSelectElement).value).toBe('ru');
    expect(wrapper.get('[role="alert"]').text()).toBe('Не удалось сохранить язык. Попробуйте ещё раз.');
});

it('only switches the screen when told not to persist, even for a signed-in user', async () => {
    signIn('ru');
    const wrapper = mount(LanguageSwitcher, { props: { persist: false } });

    await wrapper.get('select').setValue('en');
    await flushPromises();

    expect(i18n.global.locale.value).toBe('en');
    expect(localStorage.getItem('easypost.locale')).toBe('en');
    expect(put).not.toHaveBeenCalled();
});
