import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import Landing from '../Index.vue';
import { useAuthStore } from '../../../stores/auth';
import { i18n } from '../../../i18n';
import LanguageSwitcher from '../../../components/LanguageSwitcher.vue';
import { LANDING } from '../../../content/landing';
import { AVAILABLE_NETWORKS, UPCOMING_NETWORKS } from '../../../components/previews/landingNetworks';

/**
 * The public landing page at `/` (variant D of the «EasyPost — новый лендинг,
 * варианты» canvas). It is the one page in the SPA that a signed-out visitor and
 * a signed-in member both see, so the only thing that changes between
 * them is where the header sends them.
 */
function mountLanding({ signedIn = false } = {}) {
    setActivePinia(createPinia());

    if (signedIn) {
        useAuthStore().user = {
            id: 'u-1',
            name: 'Dana Levin',
            email: 'dana@example.test',
            timezone: 'UTC',
            locale: 'ru',
            email_verified_at: null,
            created_at: '',
            updated_at: '',
        };
    }

    // No router is installed and none is stubbed: the landing page must not
    // depend on one. In production it is served from its own host, where a
    // client-side route to /login would render the form on a host that has no
    // session. Its calls to action are plain links, which Caddy sends on to the
    // app host.
    return mount(Landing);
}

/** color.md §3.1 counts a resting tint, not the focus ring. */
function restingPrimary(classes: string[]): string[] {
    return classes.filter((name) => /^(?:bg|text|border)-primary/.test(name));
}

beforeEach(() => {
    i18n.global.locale.value = 'ru';
});

it('leads with the product promise as the page heading', () => {
    const w = mountLanding();

    const h1 = w.findAll('h1');

    expect(h1).toHaveLength(1);
    expect(h1[0].text()).toBe(LANDING.hero.title);
});

it('offers a signed-out visitor sign-in and sign-up, and sends the main call to action to sign-up', () => {
    const w = mountLanding();

    const header = w.get('header');
    expect(header.find('a[href="/login"]').exists()).toBe(true);
    expect(header.find('a[href="/register"]').exists()).toBe(true);
    expect(header.find('a[href="/calendar"]').exists()).toBe(false);

    expect(w.get('[data-test="hero-cta"]').attributes('href')).toBe('/register');
    expect(w.get('[data-test="final-cta"]').attributes('href')).toBe('/register');
});

it('sends a signed-in member to their calendar instead of the auth forms', () => {
    const w = mountLanding({ signedIn: true });

    const header = w.get('header');
    expect(header.find('a[href="/calendar"]').exists()).toBe(true);
    expect(header.find('a[href="/login"]').exists()).toBe(false);
    expect(header.find('a[href="/register"]').exists()).toBe(false);

    expect(w.get('[data-test="hero-cta"]').attributes('href')).toBe('/calendar');
    expect(w.get('[data-test="final-cta"]').attributes('href')).toBe('/calendar');
});

it('keeps the header out of the primary budget so the hero call to action is the one blue element on screen', () => {
    const w = mountLanding();

    const header = w.get('header');
    const tinted = header.findAll('*').flatMap((el) => restingPrimary(el.classes()));

    expect(tinted).toEqual([]);
    expect(restingPrimary(w.get('[data-test="hero-cta"]').classes())).toContain('bg-primary');
});

it('links every header section to a section that exists on the page', () => {
    const w = mountLanding();

    const anchors = w.get('header nav').findAll('a').map((a) => a.attributes('href'));

    expect(anchors).toEqual(['#features', '#channels', '#plans', '#faq']);
    for (const href of anchors) {
        expect(w.find(`section${href}`).exists()).toBe(true);
    }
});

it('lists every available network as a card, and every upcoming one marked as coming soon', () => {
    const channels = mountLanding().get('section#channels');
    const available = channels.findAll('[data-test="network-available"]');
    const upcoming = channels.findAll('[data-test="network-upcoming"]');

    expect(available.map((card) => card.get('h3').text())).toEqual(AVAILABLE_NETWORKS.map((network) => network.name));
    expect(upcoming).toHaveLength(UPCOMING_NETWORKS.length);
    upcoming.forEach((card, index) => {
        expect(card.text()).toContain(UPCOMING_NETWORKS[index].name);
        expect(card.text()).toContain(LANDING.channels.soon);
    });
});

it('names the available networks once for assistive technology above the heading', () => {
    const marks = mountLanding().get('[data-test="hero-networks"]');

    expect(marks.attributes('role')).toBe('img');
    expect(marks.attributes('aria-label')).toBe(AVAILABLE_NETWORKS.map((network) => network.name).join(', '));
});

it('draws no more calendar rows than there are available networks', () => {
    const lanes = mountLanding().findAll('[data-test="mock-lane"]');

    expect(lanes.length).toBeGreaterThan(0);
    expect(lanes.length).toBeLessThanOrEqual(AVAILABLE_NETWORKS.length);
});

it('names post states with the calendar\'s own wording', () => {
    const features = mountLanding().get('section#features').text();

    for (const state of ['SCHEDULED', 'QUEUE', 'PUBLISHED', 'ERROR'] as const) {
        expect(features).toContain(LANDING.calendar.state[state]);
    }
});

it('lets the visitor pick a slot in the scheduling example', async () => {
    const w = mountLanding();
    const slots = w.findAll('[data-test="slot"]');

    await slots[3].trigger('click');

    expect(slots.map((slot) => slot.attributes('aria-pressed'))).toEqual(slots.map((_, index) => String(index === 3)));
    expect(w.get('[data-test="slot-chosen"]').text()).toContain(LANDING.features.slots.times[3]);
});

it('quotes the free plan under the main call to action from the same figures as the plans', () => {
    const [free] = LANDING.plans.items;

    expect(mountLanding().get('[data-test="hero-note"]').text()).toBe(LANDING.hero.note(free.channels, free.postsPerMonth));
});

it('shows every plan with its limits and no price', () => {
    const plans = mountLanding().get('section#plans');

    expect(plans.findAll('h3').map((h) => h.text())).toEqual(LANDING.plans.items.map((plan) => plan.name));
    // Prices are not decided and billing does not exist: a figure here would be invented.
    expect(plans.text()).not.toMatch(/[$€₽]|\[/);
});

it('answers questions in native disclosures, the first one open', () => {
    const items = mountLanding().get('section#faq').findAll('details');

    expect(items).toHaveLength(LANDING.faq.items.length);
    expect(items.map((item) => item.attributes('open') !== undefined)).toEqual(items.map((_, index) => index === 0));
});

it('describes the calendar mock-up for assistive technology rather than reading out its grid', () => {
    const w = mountLanding();

    const mock = w.get('[data-test="hero-mockup"]');

    expect(mock.attributes('role')).toBe('img');
    expect(mock.attributes('aria-label')).toBe(LANDING.mockup.label);
});

// The language is chosen inside the app, after sign-in. The landing page is
// English whatever this device remembers or the browser asks for.
it('stays English while the interface language is Russian', () => {
    i18n.global.locale.value = 'ru';
    const w = mountLanding();

    expect(w.get('h1').text()).toBe('One post for all your channels');
    expect(w.get('header').text()).toContain('Create account');
    expect(w.text()).not.toMatch(/[А-Яа-яЁё]/);
});

it('keeps the light palette of the design even when the app is in the dark theme', () => {
    document.documentElement.classList.add('dark');
    const w = mountLanding();

    expect(w.classes()).toContain('theme-light');
    document.documentElement.classList.remove('dark');
});

it('labels the mock-up\'s cards with the short wording the narrow day cells fit', () => {
    const w = mountLanding();

    const mock = w.get('[data-test="hero-mockup"]').text();

    expect(mock).toContain(LANDING.mockup.states.ERROR);
    expect(mock).not.toContain(LANDING.calendar.state.ERROR);
});


it('offers no language switcher', () => {
    expect(mountLanding().findComponent(LanguageSwitcher).exists()).toBe(false);
});

it('sends every link that leaves the page to the app without a language in the query', () => {
    const w = mountLanding();
    const hrefs = w.findAll('a').map((a) => a.attributes('href') ?? '');

    expect(hrefs.filter((href) => href.includes('lang='))).toEqual([]);
});

it('links the footer to the terms and the privacy policy', () => {
    const w = mountLanding();
    const hrefs = w.findAll('footer a').map((a) => a.attributes('href'));

    expect(hrefs).toContain('/terms');
    expect(hrefs).toContain('/privacy');
});
