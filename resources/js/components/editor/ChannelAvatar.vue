<script setup lang="ts">
import { computed } from 'vue';
import { resolveProviderIcon } from '../previews/registry';

/**
 * A channel's face in the composer: its own picture, or its initials when
 * the network gave none, with the network's mark in the corner. The mark
 * comes from `resolveProviderIcon()` — the registry stays the only place
 * that knows which network is which (providerIsolation.spec.ts).
 *
 * Purely visual: the name and network are spoken by whatever wraps it
 * (the toggle's `aria-label`), so everything here is `aria-hidden`.
 */
const props = withDefaults(
    defineProps<{
        name: string;
        picture: string | null;
        providerIdentifier: string;
        size?: 'sm' | 'md';
    }>(),
    { size: 'md' },
);

const icon = computed(() => resolveProviderIcon(props.providerIdentifier));

/**
 * Two letters a person would recognise: the first letters of the first two
 * words, or the first two letters of a single word. Handles and URLs
 * ("@muzukovigor", "name.bsky.social") lose their punctuation first.
 */
const initials = computed(() => {
    const words = props.name
        .split(/[\s._@-]+/u)
        .map((word) => word.replace(/[^\p{L}\p{N}]/gu, ''))
        .filter((word) => word !== '');

    const letters = words.length >= 2 ? `${[...words[0]][0]}${[...words[1]][0]}` : [...(words[0] ?? '?')].slice(0, 2).join('');

    return letters.toUpperCase();
});
</script>

<template>
    <span class="relative inline-flex shrink-0" aria-hidden="true">
        <img
            v-if="picture"
            :src="picture"
            alt=""
            class="rounded-full object-cover"
            :class="size === 'sm' ? 'h-8 w-8' : 'h-12 w-12'"
        />
        <span
            v-else
            data-test="channel-initials"
            class="flex items-center justify-center rounded-full bg-accent-soft font-semibold text-accent"
            :class="size === 'sm' ? 'h-8 w-8 text-xs' : 'h-12 w-12 text-[15px]'"
        >{{ initials }}</span>
        <!-- --surface-2 ground, not --accent-soft: the mark may carry a brand
             colour (color.md §7), and one neutral ground keeps its contrast
             identical in both themes. -->
        <span
            class="absolute -bottom-1 -right-1 flex items-center justify-center rounded-full border border-border bg-surface-2"
            :class="size === 'sm' ? 'h-4 w-4' : 'h-5 w-5'"
        >
            <component :is="icon" :class="size === 'sm' ? 'h-2.5 w-2.5' : 'h-3 w-3'" />
        </span>
    </span>
</template>
