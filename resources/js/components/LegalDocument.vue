<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import ThemeToggle from './ui/ThemeToggle.vue';
import LanguageSwitcher from './LanguageSwitcher.vue';
import { LEGAL } from '../utils/legal';

/**
 * Shared shell of the public legal pages (`/terms`, `/privacy`): no session, no
 * AppLayout, just a readable column. The copy lives in the translation files
 * under `legal.<doc>` as `{ title, intro, sections: [{ title, body: [...] }] }`;
 * the operator facts it mentions come from utils/legal.ts and are interpolated
 * here so a paragraph can say `{operator}` without knowing the value.
 */
const props = defineProps<{ doc: 'terms' | 'privacy' }>();

const { t, tm, rt } = useI18n();

interface Section {
    title: string;
    body: string[];
}

const named = { operator: LEGAL.operator, country: LEGAL.country, email: LEGAL.email };

const sections = computed<Section[]>(() =>
    (tm(`legal.${props.doc}.sections`) as unknown as { title: string; body: string[] }[]).map((section) => ({
        title: rt(section.title, named),
        body: section.body.map((paragraph) => rt(paragraph, named)),
    })),
);

const other = computed(() => (props.doc === 'terms' ? 'privacy' : 'terms'));
</script>

<template>
    <div class="min-h-screen bg-surface text-text">
        <header class="border-b border-border">
            <div class="mx-auto flex w-full max-w-3xl items-center justify-between gap-4 px-6 py-4">
                <RouterLink to="/" class="flex items-center gap-2 text-base font-semibold">
                    <span class="flex h-7 w-7 items-center justify-center rounded bg-nav text-xs font-bold text-on-nav" aria-hidden="true">EP</span>
                    {{ t('app.name') }}
                </RouterLink>
                <div class="flex items-center gap-2">
                    <LanguageSwitcher />
                    <ThemeToggle />
                </div>
            </div>
        </header>

        <main class="mx-auto w-full max-w-3xl px-6 py-12">
            <h1 class="text-3xl font-semibold tracking-tight">{{ t(`legal.${doc}.title`) }}</h1>
            <p data-test="legal-updated" class="mt-2 text-sm text-muted">{{ t('legal.updated', { date: LEGAL.updated }) }}</p>
            <p class="mt-6 text-base leading-relaxed">{{ rt(tm(`legal.${doc}.intro`) as unknown as string, named) }}</p>

            <section v-for="(section, index) in sections" :key="index" class="mt-10">
                <h2 class="text-xl font-semibold tracking-tight">{{ index + 1 }}. {{ section.title }}</h2>
                <p v-for="(paragraph, p) in section.body" :key="p" class="mt-3 text-base leading-relaxed text-text">{{ paragraph }}</p>
            </section>

            <nav class="mt-14 flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-border pt-6 text-sm" :aria-label="t('legal.navLabel')">
                <RouterLink :to="`/${other}`" class="text-primary underline underline-offset-2">{{ t(`legal.${other}.title`) }}</RouterLink>
                <RouterLink to="/" class="text-primary underline underline-offset-2">{{ t('legal.back') }}</RouterLink>
            </nav>
        </main>
    </div>
</template>
