import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import Terms from '../Terms.vue';
import Privacy from '../Privacy.vue';
import { i18n } from '../../../i18n';
import { LEGAL } from '../../../utils/legal';
import LanguageSwitcher from '../../../components/LanguageSwitcher.vue';

/**
 * The two public legal pages (`/terms`, `/privacy`). Platform app reviews and
 * the sign-up form both need a stable URL for each, and neither may require a
 * session. The operator's name, country and contact address are placeholders
 * kept in ONE module (utils/legal.ts); these specs pin that every page reads
 * from it and that no raw `{placeholder}` ever reaches a reader.
 */
async function mountPage(page: typeof Terms | typeof Privacy, locale: 'en' | 'ru' = 'en') {
    const pinia = createPinia();
    setActivePinia(pinia);
    i18n.global.locale.value = locale;

    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/', component: { template: '<div />' } },
            { path: '/terms', name: 'terms', component: Terms },
            { path: '/privacy', name: 'privacy', component: Privacy },
        ],
    });
    await router.push('/terms');
    await router.isReady();

    return mount(page, { global: { plugins: [router, i18n, pinia] } });
}

describe.each([
    ['Terms', Terms, 'privacy'],
    ['Privacy', Privacy, 'terms'],
] as const)('%s page', (_name, page, otherRoute) => {
    // English only: the interface language of the app does not reach these pages.
    it.each(['en', 'ru'] as const)('renders a titled, dated, sectioned English document while the interface is %s', async (locale) => {
        const w = await mountPage(page, locale);

        expect(w.findAll('h1')).toHaveLength(1);
        expect(w.get('h1').text()).toMatch(/^[A-Za-z ]+$/);
        expect(w.get('[data-test="legal-updated"]').text()).toContain(LEGAL.updated);
        expect(w.findAll('section h2').length).toBeGreaterThanOrEqual(8);
    });

    it.each(['en', 'ru'] as const)('shows the operator placeholders and leaves no raw {token} while the interface is %s', async (locale) => {
        const w = await mountPage(page, locale);
        const text = w.text();

        expect(text).toContain(LEGAL.email);
        expect(text).not.toMatch(/\{[a-zA-Z]+\}/);
        expect(text).not.toMatch(/[А-Яа-яЁё]/);
    });

    it('links to the other legal document and back to the site', async () => {
        const w = await mountPage(page, 'en');
        const hrefs = w.findAll('a').map((a) => a.attributes('href'));

        expect(hrefs).toContain(`/${otherRoute}`);
        expect(hrefs).toContain('/');
    });
});

it('offers no language switcher', async () => {
    const w = await mountPage(Terms);

    expect(w.findComponent(LanguageSwitcher).exists()).toBe(false);
});

it('names the data the product really holds, so the policy cannot drift from the code', async () => {
    const w = await mountPage(Privacy, 'en');
    const text = w.text().toLowerCase();

    // Encrypted channel tokens, login identities, media — the things the
    // models actually store. Deleting one of these words from the copy
    // should be a conscious act, not an accident.
    for (const word of ['token', 'encrypt', 'retention', 'delete', 'cookie', 'media']) {
        expect(text).toContain(word);
    }
});
