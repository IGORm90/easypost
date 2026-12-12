<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useMediaStore } from '../../stores/media';

/**
 * One attached file as a 40px thumbnail with a remove button — shared by
 * the composer's main field and a channel's own thread (ThreadEditor), so
 * the two never drift into two looks for the same thing.
 *
 * An image can always fall back to its own url; a video has no thumbnail
 * until one is generated and its url is not an image, so it gets a glyph
 * and a label (final review, Minor: it used to render as an empty box).
 */
const props = defineProps<{ mediaId: string }>();
defineEmits<{ remove: [] }>();

const { t } = useI18n();
const mediaStore = useMediaStore();

const item = computed(() => mediaStore.items.find((candidate) => candidate.id === props.mediaId));
const previewSrc = computed(() => {
    if (!item.value) {
        return null;
    }

    return item.value.thumbnail_url ?? (item.value.mime.startsWith('video/') ? null : item.value.url);
});
</script>

<template>
    <div
        :data-testid="`media-chip-${mediaId}`"
        :title="item?.original_filename"
        class="relative h-10 w-10 shrink-0 overflow-hidden rounded-xl border border-border bg-surface-2"
    >
        <img v-if="previewSrc" :src="previewSrc" :alt="item?.original_filename" class="h-full w-full object-cover" />
        <span v-else class="flex h-full w-full flex-col items-center justify-center text-[9px] leading-none text-muted">
            <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path
                    d="M4 3a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V5a2 2 0 00-2-2H4zm9.555 5.168A1 1 0 0012 9v2a1 1 0 001.555.832l1.444-.964a1 1 0 000-1.664l-1.444-.963z"
                />
            </svg>
            {{ t('media.video') }}
        </span>
        <button
            type="button"
            class="absolute right-0 top-0 flex h-4 w-4 items-center justify-center rounded-bl bg-surface text-[10px] text-muted hover:text-danger focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            :aria-label="t('editor.thread.removeMedia')"
            @click="$emit('remove')"
        >
            &times;
        </button>
    </div>
</template>
