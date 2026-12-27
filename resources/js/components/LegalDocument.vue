<script setup lang="ts">
import { computed } from 'vue';
import ThemeToggle from './ui/ThemeToggle.vue';
import { LEGAL_COPY } from '../content/legal';
import { LEGAL } from '../utils/legal';

/**
 * Shared shell of the public legal pages (`/terms`, `/privacy`): no session, no
 * AppLayout, just a readable column. English only: the copy is plain data in
 * content/legal.ts as `{ title, intro, sections: [{ title, body: [...] }] }`,
 * not in the translation files, so the interface language never reaches it.
 * The operator facts it mentions come from utils/legal.ts and are filled in here
 * so a paragraph can say `{operator}` without knowing the value.
 */
const props = defineProps<{ doc: 'terms' | 'privacy' }>();

const named: Record<string, string> = { operator: LEGAL.operator, country: LEGAL.country, email: LEGAL.email, date: LEGAL.updated };

// A token this table does not know is left in place, which the Legal spec
// reports as a raw `{token}` instead of quietly printing nothing.
const fill = (text: string): string => text.replace(/\{(\w+)\}/g, (token, name: string) => named[name] ?? token);

const copy = computed(() => LEGAL_COPY[props.doc]);

const other = computed(() => (props.doc === 'terms' ? 'privacy' : 'terms'));
</script>

<template>
    <div class="min-h-screen bg-surface text-text">
        <header class="border-b border-border">
            <div class="mx-auto flex w-full max-w-3xl items-center justify-between gap-4 px-6 py-4">
                <RouterLink to="/" class="flex items-center gap-2 text-base font-semibold">
                    <span class="flex h-7 w-7 items-center justify-center rounded bg-nav text-xs font-bold text-on-nav" aria-hidden="true">EP</span>
                    EasyPost
                </RouterLink>
                <ThemeToggle />
            </div>
        </header>

        <main class="mx-auto w-full max-w-3xl px-6 py-12">
            <h1 class="text-3xl font-semibold tracking-tight">{{ copy.title }}</h1>
            <p data-test="legal-updated" class="mt-2 text-sm text-muted">{{ fill(LEGAL_COPY.updated) }}</p>
            <p class="mt-6 text-base leading-relaxed">{{ fill(copy.intro) }}</p>

            <section v-for="(section, index) in copy.sections" :key="index" class="mt-10">
                <h2 class="text-xl font-semibold tracking-tight">{{ index + 1 }}. {{ fill(section.title) }}</h2>
                <p v-for="(paragraph, p) in section.body" :key="p" class="mt-3 text-base leading-relaxed text-text">{{ fill(paragraph) }}</p>
            </section>

            <nav class="mt-14 flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-border pt-6 text-sm" :aria-label="LEGAL_COPY.navLabel">
                <RouterLink :to="`/${other}`" class="text-primary underline underline-offset-2">{{ LEGAL_COPY[other].title }}</RouterLink>
                <RouterLink to="/" class="text-primary underline underline-offset-2">{{ LEGAL_COPY.back }}</RouterLink>
            </nav>
        </main>
    </div>
</template>
