<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import PreviewAvatar from './PreviewAvatar.vue';
import PreviewText from './PreviewText.vue';
import type { PreviewSegment } from './types';

/**
 * One TikTok video and its caption — mirrors TikTokProvider::post()
 * (app/Social/Providers/TikTokProvider.php): exactly one segment, the
 * caption, with a single video behind it.
 *
 * PreviewSegment (./types.ts) carries only `content`, so this preview can
 * show the caption and the account it goes to, which TikTok's posting
 * guidelines ask to be visible before anything is sent, and nothing of the
 * video itself. It says so rather than drawing a blank phone screen that
 * looks like a preview of the video. The privacy level, interactions and
 * disclosure are per-post settings collected by PostSettingsFields.vue and
 * are not threaded into the preview segment type either.
 *
 * No `marks`: TikTok's caption is plain text (TikTokProvider declares no
 * supported marks), so markers a customer types reach TikTok as characters.
 */
const props = defineProps<{ channelName: string; channelPicture: string | null; segments: PreviewSegment[] }>();

const { t } = useI18n();

const hasContent = computed(() => props.segments.some((segment) => segment.content.trim() !== ''));
</script>

<template>
    <div class="flex flex-col gap-3 rounded-lg border border-border bg-surface p-4">
        <div class="flex items-center gap-2">
            <PreviewAvatar :name="channelName" :picture="channelPicture" shape="circle" />
            <div class="min-w-0">
                <p class="truncate text-sm font-semibold text-text">{{ channelName }}</p>
                <p class="text-xs text-muted">{{ t('preview.tiktok.kind') }}</p>
            </div>
        </div>

        <p data-testid="tiktok-preview-video-note" class="text-xs text-muted">{{ t('preview.tiktok.videoNote') }}</p>

        <p v-if="!hasContent" class="text-sm text-muted">{{ t('preview.empty') }}</p>

        <!-- One video, one caption: a TikTok channel takes no thread, so only the first segment is drawn. -->
        <PreviewText v-else class="text-sm text-text" :text="segments[0]?.content ?? ''" />
    </div>
</template>
