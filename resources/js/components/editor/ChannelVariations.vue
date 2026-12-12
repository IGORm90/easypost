<script setup lang="ts">
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import ChannelAvatar from './ChannelAvatar.vue';

export interface VariationRow {
    id: string;
    name: string;
    providerName: string;
    providerIdentifier: string;
    picture: string | null;
    /** True once the channel has its own text instead of following the shared thread (the draft's `dirty`). */
    own: boolean;
    hasError: boolean;
}

/**
 * "Texts per channel" (variant A): one row per selected channel saying
 * whether it follows the shared text or has its own — the fact the old
 * tab strip never showed, and the reason a channel "mysteriously" stopped
 * picking up edits.
 *
 * One row is open at a time. The open row offers the switch between the
 * shared text and the channel's own (`detach` / `reattach` — the session
 * does the copying), and hands its body to the parent's `#channel` slot:
 * the signature, the provider's own settings and, for a detached channel,
 * its ThreadEditor all live in the modal, which owns that state. This
 * component stays store-less, like ChannelPicker.
 *
 * `open` lets the parent point at a row — a counter over its limit leads
 * straight to the channel that has to change.
 */
const props = defineProps<{ rows: VariationRow[]; open?: string | null }>();
const emit = defineEmits<{ detach: [string]; reattach: [string] }>();

const { t } = useI18n();

const expanded = ref<string | null>(props.open ?? null);

watch(
    () => props.open,
    (id) => {
        if (id) {
            expanded.value = id;
        }
    },
);

function toggle(id: string): void {
    expanded.value = expanded.value === id ? null : id;
}
</script>

<template>
    <div class="flex flex-col rounded-lg border border-border bg-surface px-4 py-2">
        <p class="py-2 text-[13px] leading-relaxed text-muted">{{ t('editor.variations.intro') }}</p>
        <div v-for="row in rows" :key="row.id" :data-test="`variation-${row.id}`" class="border-t border-border py-2.5">
            <div class="flex flex-wrap items-center gap-3">
                <ChannelAvatar :name="row.name" :picture="row.picture" :provider-identifier="row.providerIdentifier" size="sm" />
                <span class="min-w-0 flex-1 truncate text-[13px]">
                    <span class="font-semibold text-text">{{ row.name }}</span>
                    <span class="text-muted"> · {{ row.providerName }}</span>
                </span>
                <span
                    v-if="row.hasError"
                    class="flex items-center gap-1 rounded border border-danger-border bg-danger-soft px-2 py-0.5 text-xs font-semibold text-danger"
                >
                    <svg class="h-3 w-3" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path
                            fill-rule="evenodd"
                            d="M8.257 3.099c.765-1.36 2.72-1.36 3.486 0l6.516 11.59c.75 1.334-.213 2.98-1.743 2.98H3.483c-1.53 0-2.492-1.646-1.743-2.98l6.517-11.59zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                            clip-rule="evenodd"
                        />
                    </svg>
                    {{ t('editor.variations.hasError') }}
                </span>
                <!-- "Own text" is state, not action: --primary-soft would read
                     as "scheduled" (color.md §1), so it is the neutral badge
                     with weight, and "shared" the same badge without. -->
                <span class="rounded bg-accent-soft px-2 py-0.5 text-xs text-accent" :class="row.own ? 'font-semibold' : ''">
                    {{ row.own ? t('editor.variations.own') : t('editor.variations.shared') }}
                </span>
                <button
                    type="button"
                    :data-test="`variation-toggle-${row.id}`"
                    :aria-expanded="expanded === row.id"
                    :aria-controls="`variation-body-${row.id}`"
                    class="rounded-xl border border-border-strong bg-surface px-3 py-1.5 text-[13px] text-text hover:bg-surface-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    @click="toggle(row.id)"
                >
                    {{ expanded === row.id ? t('editor.variations.collapse') : t('editor.variations.configure') }}
                </button>
            </div>

            <div v-if="expanded === row.id" :id="`variation-body-${row.id}`" class="mt-3 flex flex-col gap-3 rounded-lg bg-surface-2 p-3">
                <div class="flex flex-wrap items-center gap-2">
                    <p class="flex-1 text-xs text-muted">
                        {{ row.own ? t('editor.variations.ownHint') : t('editor.variations.sharedHint') }}
                    </p>
                    <button
                        v-if="row.own"
                        type="button"
                        :data-test="`variation-reattach-${row.id}`"
                        class="rounded-xl px-2.5 py-1.5 text-[13px] text-muted hover:bg-surface hover:text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                        @click="emit('reattach', row.id)"
                    >
                        {{ t('editor.variations.reattach') }}
                    </button>
                    <button
                        v-else
                        type="button"
                        :data-test="`variation-detach-${row.id}`"
                        class="rounded-xl border border-border-strong bg-surface px-2.5 py-1.5 text-[13px] text-text hover:bg-surface-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                        @click="emit('detach', row.id)"
                    >
                        {{ t('editor.variations.detach') }}
                    </button>
                </div>
                <slot name="channel" :id="row.id" :own="row.own" />
            </div>
        </div>
    </div>
</template>
