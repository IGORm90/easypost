<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import EmojiPicker from './EmojiPicker.vue';
import MediaChip from './MediaChip.vue';
import MediaPicker from '../media/MediaPicker.vue';
import { useCaretInsertion } from '../../composables/useCaretInsertion';
import type { PostSegment, ProviderCapabilities } from './types';

/** One channel's count of the text it will actually publish — computed by the parent, which knows signatures and detached channels. */
export interface ComposerCounter {
    id: string;
    label: string;
    count: number;
    limit: number;
}

/**
 * The composer's main field (variant A): the shared thread every channel
 * in sync publishes, in one card with one toolbar — emoji, media and
 * "continue as a thread" — and a counter per channel along the bottom.
 *
 * The toolbar acts on the message that last had focus. A thread is a
 * stack of fields under one toolbar, and a toolbar that always edited
 * the first message would put the emoji the user picked into the wrong
 * post.
 *
 * `capabilities` is the strictest of the selected channels
 * (`mergeCapabilities()`), so the thread button and the media picker's
 * limits only offer what every one of them accepts. Like the old shared
 * field there is deliberately no format toolbar — see that function.
 */
const props = defineProps<{
    modelValue: PostSegment[];
    capabilities: ProviderCapabilities;
    counters: ComposerCounter[];
}>();

const emit = defineEmits<{ 'update:modelValue': [PostSegment[]] }>();

const { t } = useI18n();

const focusedIndex = ref(0);
const focusedField = ref<HTMLTextAreaElement | null>(null);
const pickerOpen = ref(false);

/** Clamped: the focused reply may have been removed since. */
const targetIndex = computed(() => Math.min(focusedIndex.value, props.modelValue.length - 1));

function emitSegment(index: number, patch: Partial<PostSegment>): void {
    emit(
        'update:modelValue',
        props.modelValue.map((segment, i) => (i === index ? { ...segment, ...patch } : segment)),
    );
}

const { insertAtCaret } = useCaretInsertion(
    focusedField,
    () => props.modelValue[targetIndex.value]?.content ?? '',
    (value) => emitSegment(targetIndex.value, { content: value }),
);

function onFocus(index: number, event: FocusEvent): void {
    focusedIndex.value = index;
    focusedField.value = event.target as HTMLTextAreaElement;
}

const canAddSegment = computed(
    () =>
        props.capabilities.supportsThreads &&
        (props.capabilities.maxThreadLength === null || props.modelValue.length < props.capabilities.maxThreadLength),
);

function addSegment(): void {
    if (canAddSegment.value) {
        emit('update:modelValue', [...props.modelValue, { content: '', media_ids: [] }]);
    }
}

function removeSegment(index: number): void {
    focusedIndex.value = 0;
    emit(
        'update:modelValue',
        props.modelValue.filter((_, i) => i !== index),
    );
}

function onPickerConfirm(mediaIds: string[]): void {
    emitSegment(targetIndex.value, { media_ids: mediaIds });
    pickerOpen.value = false;
}

function removeMedia(index: number, mediaId: string): void {
    emitSegment(index, { media_ids: props.modelValue[index].media_ids.filter((id) => id !== mediaId) });
}

function counterLabel(counter: ComposerCounter): string {
    const base = `${counter.label}: ${counter.count} / ${counter.limit}`;

    return counter.count > counter.limit ? `${base} ${t('editor.counter.over', { n: counter.count - counter.limit })}` : base;
}
</script>

<template>
    <section class="rounded-lg border border-border-strong bg-surface focus-within:ring-2 focus-within:ring-primary">
        <div v-for="(segment, index) in modelValue" :key="index" :class="index > 0 ? 'border-t border-border' : ''">
            <div class="flex items-center gap-2 px-4 pt-3">
                <label :for="`composer-segment-${index}`" class="text-[13px] font-semibold text-text">
                    {{ index === 0 ? t('editor.composer.label') : t('editor.thread.replyLabel', { n: index }) }}
                </label>
                <span v-if="index === 0" class="text-xs text-muted">{{ t('editor.composer.hint') }}</span>
                <button
                    v-if="index > 0"
                    type="button"
                    :data-test="`composer-remove-${index}`"
                    class="ml-auto rounded-xl px-2 py-1 text-xs text-muted hover:text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    @click="removeSegment(index)"
                >
                    {{ t('editor.thread.remove') }}
                </button>
            </div>
            <textarea
                :id="`composer-segment-${index}`"
                :value="segment.content"
                :placeholder="index === 0 ? t('editor.commonContentPlaceholder') : undefined"
                :rows="index === 0 ? 6 : 3"
                class="block w-full resize-y border-0 bg-surface px-4 py-2.5 text-[15px] leading-relaxed text-text placeholder:text-muted focus:outline-none focus:ring-0"
                @focus="onFocus(index, $event)"
                @input="emitSegment(index, { content: ($event.target as HTMLTextAreaElement).value })"
            />
            <div v-if="segment.media_ids.length > 0" class="flex flex-wrap gap-1.5 px-4 pb-3">
                <MediaChip v-for="mediaId in segment.media_ids" :key="mediaId" :media-id="mediaId" @remove="removeMedia(index, mediaId)" />
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-1 border-t border-border px-2 py-1.5">
            <EmojiPicker @select="insertAtCaret" />
            <button
                type="button"
                data-test="composer-media"
                class="inline-flex h-10 items-center gap-1.5 rounded-xl px-2.5 text-[13px] text-text hover:bg-surface-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                @click="pickerOpen = true"
            >
                <svg class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="4" width="18" height="16" rx="2" />
                    <circle cx="9" cy="10" r="2" />
                    <path d="M21 16l-5-5-9 9" />
                </svg>
                {{ t('editor.composer.media') }}
            </button>
            <button
                type="button"
                data-test="composer-thread"
                :disabled="!canAddSegment"
                class="inline-flex h-10 items-center gap-1.5 rounded-xl px-2.5 text-[13px] text-text hover:bg-surface-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:cursor-not-allowed disabled:opacity-60"
                @click="addSegment"
            >
                <svg class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true">
                    <path d="M12 5v14M5 12h14" />
                </svg>
                {{ t('editor.composer.thread') }}
            </button>
            <span v-if="!capabilities.supportsThreads" class="text-xs text-muted">{{ t('editor.composer.threadUnsupported') }}</span>

            <ul class="ml-auto flex flex-wrap gap-1.5 pr-1.5" :aria-label="t('editor.composer.counters')">
                <li
                    v-for="counter in counters"
                    :key="counter.id"
                    :data-test="`counter-${counter.id}`"
                    :aria-label="counterLabel(counter)"
                    class="flex items-center gap-1 rounded border px-2 py-0.5 text-[11px]"
                    :class="counter.count > counter.limit ? 'border-danger-border bg-danger-soft font-semibold text-danger' : 'border-border bg-surface-2 text-muted'"
                >
                    <svg v-if="counter.count > counter.limit" class="h-3 w-3" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path
                            fill-rule="evenodd"
                            d="M8.257 3.099c.765-1.36 2.72-1.36 3.486 0l6.516 11.59c.75 1.334-.213 2.98-1.743 2.98H3.483c-1.53 0-2.492-1.646-1.743-2.98l6.517-11.59zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                            clip-rule="evenodd"
                        />
                    </svg>
                    <span class="max-w-28 truncate">{{ counter.label }}</span>
                    <span class="font-mono">{{ counter.count }} / {{ counter.limit }}</span>
                </li>
            </ul>
        </div>

        <MediaPicker
            :open="pickerOpen"
            :model-value="modelValue[targetIndex]?.media_ids ?? []"
            :capabilities="capabilities"
            @update:model-value="onPickerConfirm"
            @close="pickerOpen = false"
        />
    </section>
</template>
