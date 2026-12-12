<script setup lang="ts">
import { computed } from 'vue';
import { resolvePreview } from './registry';
import type { PreviewSegment } from './types';

/**
 * The seam PostEditor.vue (Task 25) left for Task 26: wraps a
 * channel's live draft in an approximation of how that network renders
 * a post. This component — and everything above it — is where the
 * "no `v-if="provider === 'telegram'"` outside the registry" rule
 * lives: `component` below is the ONLY provider-identity-aware
 * expression here, and it delegates entirely to `resolvePreview()`
 * rather than branching itself.
 */
const props = defineProps<{
    providerIdentifier: string;
    channelName: string;
    channelPicture: string | null;
    segments: PreviewSegment[];
}>();

const component = computed(() => resolvePreview(props.providerIdentifier));
</script>

<template>
    <!-- The heading and the "approximation" note belong to the card around
         this (PostEditor.vue): rendering them here as well put
         "Preview" on screen twice. -->
    <component :is="component" :channel-name="channelName" :channel-picture="channelPicture" :segments="segments" />
</template>
