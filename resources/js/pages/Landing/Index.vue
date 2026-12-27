<script setup lang="ts">
import { computed, ref } from 'vue';
import { useAuthStore } from '../../stores/auth';
import { appUrl } from '../../utils/appOrigin';
import { LANDING as L } from '../../content/landing';
import { AVAILABLE_NETWORKS, UPCOMING_NETWORKS } from '../../components/previews/landingNetworks';
import { resolveProviderIcon } from '../../components/previews/registry';

/**
 * The public landing page at `/` — variant D of the «EasyPost — новый лендинг,
 * варианты» canvas: the network marks over a centred heading, a large calendar
 * mock-up, three alternating feature rows, then the networks, the plans and the
 * questions. Sizes and spacing are the design's own values, written as arbitrary
 * Tailwind values where the default scale has no match; every colour is a token.
 *
 * It is the only page both a signed-out visitor and a signed-in member
 * see (the route is neither `requiresAuth` nor `guestOnly`), so the one
 * thing that depends on the session is where the calls to action lead:
 * sign-up for a visitor, the calendar for a member.
 *
 * English only, and independent of the app's interface language: the copy is
 * plain data in content/landing.ts, not in the vue-i18n catalogs. The language
 * is chosen inside the app, so nothing here switches it or hands it over.
 *
 * Which networks are listed is decided in previews/landingNetworks.ts; this page
 * only loops over the two lists.
 *
 * The design exists in the light palette only. `theme-light` on the root
 * keeps it light when the app's theme has put `.dark` on <html> — see
 * the `.theme-light` selector in app.css.
 *
 * color.md §3.1: the header's sign-up link is the secondary style, so the
 * hero button is the single primary element in the first viewport, and
 * the closing call to action is the only other one, several scrolls away.
 */
const auth = useAuthStore();

const signedIn = computed(() => auth.user !== null);
// Plain paths, not router targets: in production this page is served from its
// own host, and a client-side route to /login would render the form there, on a
// host with no session. A real navigation reaches Caddy, which sends it to the
// app host (docker/caddy/Caddyfile). Same-host in development, where it just works.
//
// `appOrigin` is the app host when this page is served from another one (it is
// the same host that answers /api/auth/me for `signedIn`), and '' otherwise, so
// the links point straight at the app instead of taking Caddy's redirect hop.
const appOrigin = appUrl();
const toApp = (path: string) => `${appOrigin}${path}`;
const ctaHref = computed(() => toApp(signedIn.value ? '/calendar' : '/register'));
const year = new Date().getFullYear();

const SECTIONS = ['features', 'channels', 'plans', 'faq'] as const;
const [FREE] = L.plans.items;
const NETWORK_NAMES = AVAILABLE_NETWORKS.map((network) => network.name).join(', ');

type MockState = 'DRAFT' | 'SCHEDULED' | 'QUEUE' | 'PUBLISHED' | 'ERROR';

/** A state's tint, shared by the calendar's cards and the status list (color.md §3.2: always with its name). */
const TONE: Record<MockState, string> = {
    DRAFT: 'bg-accent-soft text-accent',
    SCHEDULED: 'bg-primary-soft text-primary-hover',
    QUEUE: 'bg-warning-soft text-warning',
    PUBLISHED: 'bg-success-soft text-success',
    ERROR: 'bg-danger-soft text-danger',
};

/** One character per weekday, Monday first; a dot is an empty day. */
const PLAN_KEY: Record<string, MockState> = { p: 'PUBLISHED', q: 'QUEUE', s: 'SCHEDULED', e: 'ERROR', d: 'DRAFT' };

const LANE_PLANS = [
    { channel: 'Studio news', time: '10:00', week: 'p.qs.s.' },
    { channel: 'studio.social', time: '18:00', week: 'pp.s..s' },
    { channel: 'clay.studio', time: '12:30', week: '.p.s.s.' },
    { channel: 'Anna Clay', time: '09:00', week: 'e..s..d' },
    { channel: 'studio.clay', time: '19:00', week: '.p..s..' },
];

// Rows follow the available networks, so a network moved to "coming soon"
// cannot stay behind in the picture of the product.
const LANES = AVAILABLE_NETWORKS.slice(0, LANE_PLANS.length).map((network, index) => ({
    ...LANE_PLANS[index],
    icon: resolveProviderIcon(network.id),
    cells: [...LANE_PLANS[index].week].map((key) => PLAN_KEY[key] ?? null),
}));

const LOG_STATES: Array<{ post: keyof typeof L.features.statuses.posts; state: MockState }> = [
    { post: 'week', state: 'PUBLISHED' },
    { post: 'question', state: 'QUEUE' },
    { post: 'openDay', state: 'SCHEDULED' },
    { post: 'story', state: 'ERROR' },
];

const LOG = LOG_STATES.map((entry, index) => ({
    ...entry,
    icon: resolveProviderIcon(AVAILABLE_NETWORKS[index % AVAILABLE_NETWORKS.length].id),
}));

const chosenSlot = ref(1);

const CONTAINER = 'mx-auto w-full max-w-[1200px] px-6';
const H2 = 'text-[length:clamp(32px,3.8vw,50px)] font-bold leading-[1.08] tracking-[-0.03em] [text-wrap:balance]';
const LEAD = 'text-lg leading-normal text-muted';
const FOCUS = 'focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2';
const PRIMARY_LINK = `inline-flex items-center rounded-xl bg-primary px-[30px] py-4 text-lg font-semibold text-on-primary hover:bg-primary-hover ${FOCUS}`;
const SECONDARY_LINK = `rounded-xl border border-border-strong bg-surface px-4 py-[11px] text-[15px] font-semibold text-text hover:bg-surface-2 ${FOCUS}`;
</script>

<template>
    <div class="theme-light min-h-screen bg-surface font-sans text-text">
        <header id="top" :class="CONTAINER" class="flex flex-wrap items-center gap-x-7 gap-y-2 py-[18px]">
            <a href="#top" class="rounded text-[19px] font-bold tracking-[-0.01em] text-text" :class="FOCUS">{{ L.app.name }}</a>
            <nav :aria-label="L.nav.label" class="order-last flex w-full flex-wrap gap-x-7 md:order-none md:w-auto md:flex-auto md:justify-center">
                <a v-for="section in SECTIONS" :key="section" :href="`#${section}`" class="rounded py-[11px] text-[15px] text-muted hover:text-text" :class="FOCUS">
                    {{ L.nav[section] }}
                </a>
            </nav>
            <div class="ml-auto flex items-center gap-2 md:ml-0">
                <a v-if="signedIn" :href="toApp('/calendar')" :class="SECONDARY_LINK">{{ L.nav.openApp }}</a>
                <template v-else>
                    <a :href="toApp('/login')" class="rounded px-3 py-[11px] text-[15px] text-muted hover:text-text" :class="FOCUS">{{ L.nav.login }}</a>
                    <a :href="toApp('/register')" :class="SECONDARY_LINK">{{ L.nav.signup }}</a>
                </template>
            </div>
        </header>

        <main>
            <!-- Hero: the mock-up straddles the white ground and the grey one below it. -->
            <section class="relative">
                <div class="absolute inset-x-0 bottom-0 h-[240px] bg-bg" aria-hidden="true" />
                <div :class="CONTAINER" class="relative pt-14 text-center md:pt-[72px]">
                    <div data-test="hero-networks" role="img" :aria-label="NETWORK_NAMES" class="flex justify-center gap-[18px]">
                        <component :is="resolveProviderIcon(network.id)" v-for="network in AVAILABLE_NETWORKS" :key="network.id" class="h-9 w-9 text-accent" />
                    </div>
                    <h1 class="mx-auto mt-[30px] max-w-[940px] text-[length:clamp(38px,5.6vw,76px)] font-bold leading-[1.03] tracking-[-0.035em] [text-wrap:balance]">
                        {{ L.hero.title }}
                    </h1>
                    <p class="mx-auto mt-6 max-w-[620px] text-xl leading-normal text-muted [text-wrap:balance]">{{ L.hero.lead }}</p>
                    <a data-test="hero-cta" :href="ctaHref" :class="PRIMARY_LINK" class="mt-8">{{ signedIn ? L.hero.ctaApp : L.hero.cta }}</a>
                    <p data-test="hero-note" class="mt-3.5 text-[15px] text-muted">{{ L.hero.note(FREE.channels, FREE.postsPerMonth) }}</p>

                    <!-- Product mock-up: the calendar's "by channel" view -->
                    <div
                        data-test="hero-mockup"
                        role="img"
                        :aria-label="L.mockup.label"
                        class="mt-[60px] flex overflow-hidden rounded-2xl border border-border-strong bg-surface text-left shadow-2xl"
                    >
                        <div class="hidden w-[190px] flex-none flex-col gap-1 bg-nav px-3.5 py-[22px] text-sm text-nav-text md:flex">
                            <span class="px-2.5 pb-3.5 text-base font-bold text-on-nav">{{ L.app.name }}</span>
                            <span class="rounded-xl bg-nav-active px-2.5 py-[9px] text-on-nav">{{ L.mockup.sidebar.calendar }}</span>
                            <span class="px-2.5 py-[9px]">{{ L.mockup.sidebar.channels }}</span>
                            <span class="px-2.5 py-[9px]">{{ L.mockup.sidebar.media }}</span>
                            <span class="px-2.5 py-[9px]">{{ L.mockup.sidebar.team }}</span>
                        </div>
                        <div class="min-w-0 flex-1 overflow-x-auto px-5 py-[22px] md:px-6">
                            <div class="min-w-[760px]">
                                <div class="mb-4 flex items-center justify-between">
                                    <span class="text-[21px] font-semibold">{{ L.mockup.sidebar.calendar }}</span>
                                    <span class="font-mono text-sm font-medium text-muted">{{ L.mockup.week }}</span>
                                </div>
                                <div class="grid grid-cols-[150px_repeat(7,minmax(0,1fr))] border-b border-border text-[13px] text-muted">
                                    <span />
                                    <span v-for="day in L.mockup.days" :key="day" class="px-2 py-1.5">{{ day }}</span>
                                </div>
                                <div
                                    v-for="lane in LANES"
                                    :key="lane.channel"
                                    data-test="mock-lane"
                                    class="grid grid-cols-[150px_repeat(7,minmax(0,1fr))] border-b border-border last:border-b-0"
                                >
                                    <span class="flex items-center gap-2.5 text-sm font-medium">
                                        <component :is="lane.icon" class="h-5 w-5 flex-none text-accent" />
                                        {{ lane.channel }}
                                    </span>
                                    <span v-for="(state, day) in lane.cells" :key="day" class="h-[58px] border-l border-border p-[5px]">
                                        <span v-if="state" class="block h-full rounded px-1.5 py-[5px] text-[11px] leading-[1.45]" :class="TONE[state]">
                                            <span class="block font-mono text-xs font-medium">{{ lane.time }}</span>{{ L.mockup.states[state] }}
                                        </span>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Features: text and picture swap sides on wide screens; on a phone the text always comes first. -->
            <section id="features" class="bg-bg">
                <div :class="CONTAINER" class="flex flex-col gap-20 py-20 lg:gap-28 lg:py-[120px]">
                    <div class="grid items-center gap-10 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] lg:gap-20">
                        <div>
                            <h2 :class="H2">{{ L.features.variants.title }}</h2>
                            <p class="mt-5" :class="LEAD">{{ L.features.variants.body }}</p>
                            <a href="#channels" class="mt-4 inline-block rounded py-2.5 text-[17px] font-semibold text-text underline underline-offset-[5px]" :class="FOCUS">
                                {{ L.features.variants.link }}
                            </a>
                        </div>
                        <div class="flex min-w-0 flex-col gap-2.5">
                            <p class="rounded-lg bg-nav px-5 py-[18px] text-[17px] text-on-nav">{{ L.features.variants.example }}</p>
                            <ul class="flex flex-col gap-2.5 pl-5 sm:pl-9">
                                <li
                                    v-for="network in AVAILABLE_NETWORKS"
                                    :key="network.id"
                                    class="flex items-center gap-3.5 rounded-lg border border-border bg-surface px-[18px] py-3.5 text-base"
                                >
                                    <component :is="resolveProviderIcon(network.id)" class="h-6 w-6 flex-none text-accent" />
                                    <span class="min-w-0 flex-1"><span class="sr-only">{{ network.name }}: </span>{{ network.variant }}</span>
                                    <span class="flex-none font-mono text-[13px] font-medium text-muted">{{ L.features.variants.limit(network.maxCharacters) }}</span>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <div class="grid items-center gap-10 lg:grid-cols-[minmax(0,6fr)_minmax(0,5fr)] lg:gap-20">
                        <div class="lg:order-last">
                            <h2 :class="H2">{{ L.features.slots.title }}</h2>
                            <p class="mt-5" :class="LEAD">{{ L.features.slots.body }}</p>
                        </div>
                        <div class="min-w-0 rounded-2xl border border-border bg-surface p-5 sm:p-[26px]">
                            <p class="text-[17px] font-semibold">{{ L.features.slots.heading }}</p>
                            <!-- A chosen slot is a state, not an action: a firm edge and weight, no blue (color.md §3.1). -->
                            <div class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-3">
                                <button
                                    v-for="(time, index) in L.features.slots.times"
                                    :key="time"
                                    data-test="slot"
                                    type="button"
                                    :aria-pressed="chosenSlot === index"
                                    class="min-h-[48px] rounded-xl border font-mono text-base"
                                    :class="[FOCUS, chosenSlot === index ? 'border-text bg-bg font-medium text-text' : 'border-border-strong bg-surface text-muted hover:text-text']"
                                    @click="chosenSlot = index"
                                >
                                    {{ time }}
                                </button>
                            </div>
                            <p class="mt-[18px] flex justify-between gap-5 border-t border-border pt-[18px] text-base">
                                <span class="text-muted">{{ L.features.slots.goesOut }}</span>
                                <span data-test="slot-chosen" class="font-semibold" aria-live="polite">{{ L.features.slots.times[chosenSlot] }}</span>
                            </p>
                        </div>
                    </div>

                    <div class="grid items-center gap-10 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] lg:gap-20">
                        <div>
                            <h2 :class="H2">{{ L.features.statuses.title }}</h2>
                            <p class="mt-5" :class="LEAD">{{ L.features.statuses.body }}</p>
                        </div>
                        <ul class="min-w-0 divide-y divide-border overflow-hidden rounded-2xl border border-border bg-surface text-base">
                            <li v-for="entry in LOG" :key="entry.post" class="flex flex-wrap items-center gap-x-3.5 gap-y-2 px-5 py-[17px]">
                                <component :is="entry.icon" class="h-[22px] w-[22px] flex-none text-accent" />
                                <span class="min-w-[180px] flex-1">{{ L.features.statuses.posts[entry.post] }}</span>
                                <span class="rounded px-2.5 py-1 text-sm font-medium" :class="TONE[entry.state]">{{ L.calendar.state[entry.state] }}</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

            <!-- Networks -->
            <section id="channels" :class="CONTAINER" class="py-20 lg:py-28">
                <div class="text-center">
                    <h2 :class="H2">{{ L.channels.title }}</h2>
                    <p class="mt-4" :class="LEAD">{{ L.channels.lead }}</p>
                </div>
                <ul class="mt-12 grid grid-cols-[repeat(auto-fit,minmax(min(100%,200px),1fr))] gap-3.5">
                    <li
                        v-for="network in AVAILABLE_NETWORKS"
                        :key="network.id"
                        data-test="network-available"
                        class="flex flex-col items-center rounded-lg border border-border-strong bg-surface px-4 pb-[26px] pt-[30px] text-center"
                    >
                        <component :is="resolveProviderIcon(network.id)" class="h-[52px] w-[52px] text-accent" />
                        <h3 class="mt-4 text-xl font-semibold">{{ network.name }}</h3>
                        <p class="mt-1 text-[15px] leading-normal text-muted [text-wrap:balance]">{{ network.about }}</p>
                    </li>
                </ul>
                <ul class="mt-3.5 grid grid-cols-[repeat(auto-fit,minmax(min(100%,280px),1fr))] gap-3.5">
                    <li
                        v-for="network in UPCOMING_NETWORKS"
                        :key="network.id"
                        data-test="network-upcoming"
                        class="flex items-center gap-3.5 rounded-lg border border-dashed border-border-strong bg-surface-2 px-[22px] py-[18px] text-[17px]"
                    >
                        <component :is="resolveProviderIcon(network.id)" class="h-[26px] w-[26px] flex-none text-accent" />
                        <span class="flex-1 font-medium">{{ network.name }}</span>
                        <span class="text-[15px] text-muted">{{ L.channels.soon }}</span>
                    </li>
                </ul>
            </section>

            <!-- Plans -->
            <section id="plans" class="bg-bg">
                <div :class="CONTAINER" class="py-20 lg:py-28">
                    <h2 :class="H2" class="text-center">{{ L.plans.title }}</h2>
                    <div class="mt-12 grid grid-cols-[repeat(auto-fit,minmax(min(100%,300px),1fr))] gap-4">
                        <div v-for="plan in L.plans.items" :key="plan.name" class="rounded-2xl border border-border-strong bg-surface p-[30px] text-[17px]">
                            <h3 class="text-[28px] font-bold tracking-[-0.02em]">{{ plan.name }}</h3>
                            <p class="mt-1 text-muted">{{ plan.audience }}</p>
                            <ul class="mt-[22px] flex flex-col gap-2.5 border-t border-border pt-[18px]">
                                <li>{{ L.plans.channels(plan.channels) }}</li>
                                <li>{{ L.plans.posts(plan.postsPerMonth) }}</li>
                                <li>{{ L.plans.media(plan.mediaMb) }}</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Questions -->
            <section id="faq" :class="CONTAINER" class="grid gap-8 py-20 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)] lg:gap-20 lg:py-28">
                <h2 :class="H2">{{ L.faq.title }}</h2>
                <div class="border-t-2 border-text">
                    <!-- Native disclosures: keyboard, find-in-page and screen readers work without any script. -->
                    <details v-for="(item, index) in L.faq.items" :key="item.q" :open="index === 0" class="group border-b border-border-strong">
                        <summary
                            class="flex cursor-pointer list-none items-center justify-between gap-5 rounded py-5 text-[19px] font-semibold [&::-webkit-details-marker]:hidden"
                            :class="FOCUS"
                        >
                            {{ item.q }}
                            <svg class="h-[22px] w-[22px] flex-none text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                <path d="M5 12h14" /><path class="group-open:hidden" d="M12 5v14" />
                            </svg>
                        </summary>
                        <p class="pb-6 pr-12 text-[17px] leading-normal text-muted">{{ item.a }}</p>
                    </details>
                </div>
            </section>

            <!-- Closing call to action -->
            <section class="bg-nav">
                <div :class="CONTAINER" class="py-20 text-center lg:py-[104px]">
                    <h2 class="mx-auto max-w-[760px] text-[length:clamp(36px,5vw,64px)] font-bold leading-[1.04] tracking-[-0.035em] text-on-nav [text-wrap:balance]">{{ L.cta.title }}</h2>
                    <a data-test="final-cta" :href="ctaHref" :class="PRIMARY_LINK" class="mt-[34px] focus-visible:ring-offset-nav">
                        {{ signedIn ? L.cta.buttonApp : L.cta.button }}
                    </a>
                </div>
            </section>
        </main>

        <footer class="border-t border-nav-border bg-nav text-sm text-nav-muted">
            <div :class="CONTAINER" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 py-[18px]">
                <span>{{ L.footer.copyright(year) }}</span>
                <nav class="flex flex-wrap gap-x-6" :aria-label="L.footer.legal">
                    <a data-test="footer-terms" :href="toApp('/terms')" class="py-3 text-nav-text hover:text-on-nav focus-visible:underline">{{ L.footer.terms }}</a>
                    <a data-test="footer-privacy" :href="toApp('/privacy')" class="py-3 text-nav-text hover:text-on-nav focus-visible:underline">{{ L.footer.privacy }}</a>
                </nav>
            </div>
        </footer>
    </div>
</template>
