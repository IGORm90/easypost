<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { isAxiosError } from 'axios';
import Button from '../ui/Button.vue';
import { api } from '../../api/client';

/**
 * The failed-publication banner (docs/ACCEPTANCE.md §8).
 *
 * `GET /api/posts/errors` and `POST /api/posts/{group}/retry` were both
 * built in Task 32 and had zero callers anywhere in the SPA — so the
 * acceptance checklist instructed a human to "find the failed post in the
 * UI, click retry" against a UI that did not exist. Final review, batch 4
 * (coverage and gates).
 *
 * Scoped to the calendar's currently visible range, deliberately: the
 * endpoint takes from/to, and a banner about failures the user cannot see
 * on screen would be a notification system, which is what the digest mail
 * already is. This answers "something on THIS screen did not go out".
 */
const props = defineProps<{
    /** The calendar's visible range; null before FullCalendar reports one. */
    range: { from: string; to: string } | null;
}>();

const emit = defineEmits<{ retried: [] }>();

interface FailedChannel {
    integration: { id: string; name: string };
    error: string | null;
}

interface FailedGroup {
    id: string;
    publish_date: string | null;
    error: string | null;
    /** Set once someone closed the banner while this failure was on it. */
    error_dismissed_at: string | null;
    channels: FailedChannel[];
}

const { t } = useI18n();

const failures = ref<FailedGroup[]>([]);
const retrying = ref<string | null>(null);
const retryError = ref<string | null>(null);

/**
 * What the banner lists: only failures nobody has marked as read.
 *
 * Closing the banner is remembered by the server, for the whole organisation
 * (`error_dismissed_at`, written by `POST /posts/errors/dismiss`), so it stays
 * closed across reloads and devices. The list endpoint deliberately still
 * returns every failure — the "Show" link on the calendar reads it too — and
 * hiding the read ones is this component's job alone. A failure that arrives
 * later carries no stamp, so it brings the banner back by itself.
 */
const unread = computed(() => failures.value.filter((failure) => !failure.error_dismissed_at));

async function load(): Promise<void> {
    if (!props.range) {
        return;
    }

    try {
        const { data } = await api.get<FailedGroup[]>('/posts/errors', { params: props.range });
        failures.value = data;
    } catch {
        // Non-fatal by design: this banner is additional information
        // about the calendar, and a calendar that loaded fine must not
        // be replaced by an error because its *annotation* failed.
        failures.value = [];
    }
}

async function retry(groupId: string): Promise<void> {
    retrying.value = groupId;
    retryError.value = null;

    try {
        await api.post(`/posts/${groupId}/retry`);
        // Drop it locally rather than waiting for the refetch, so the row
        // cannot be clicked twice while the request is in flight.
        failures.value = failures.value.filter((failure) => failure.id !== groupId);
        emit('retried');
    } catch (e) {
        // 409 is the one an operator will actually hit: the group stopped
        // being retryable between render and click (someone else retried
        // it, or it has since published). Saying which is the difference
        // between a usable message and "something went wrong".
        retryError.value = isAxiosError(e) && e.response?.status === 409
            ? t('calendar.errors.retryConflict')
            : t('calendar.errors.retryError');
        await load();
    } finally {
        retrying.value = null;
    }
}

/**
 * The "×". Sends the ids of the failures that are on screen right now rather
 * than "everything": one that lands between the draw and the click was never
 * seen and must stay unread.
 *
 * Optimistic on purpose: if remembering it on the server fails the banner just
 * shows again on the next load, which is a far better outcome than a "×" that
 * visibly does nothing.
 */
async function dismiss(): Promise<void> {
    const ids = unread.value.map((failure) => failure.id);
    const stamp = new Date().toISOString();

    failures.value = failures.value.map((failure) =>
        ids.includes(failure.id) ? { ...failure, error_dismissed_at: stamp } : failure,
    );

    try {
        await api.post('/posts/errors/dismiss', { ids });
    } catch {
        // Deliberately silent, see above.
    }
}

watch(() => props.range, load, { immediate: true, deep: true });
</script>

<template>
    <section
        v-if="unread.length > 0"
        role="alert"
        data-test="publish-error-banner"
        class="flex flex-col gap-3 rounded-xl border border-danger-border bg-danger-soft p-3 text-sm text-danger"
    >
        <div class="flex items-start justify-between gap-2">
            <h2 class="font-semibold">{{ t('calendar.errors.title', { count: unread.length }) }}</h2>

            <button
                type="button"
                class="-m-1 rounded-xl p-1 text-danger hover:text-danger focus:outline-none focus:ring-2 focus:ring-primary"
                :aria-label="t('ui.close')"
                data-test="dismiss-publish-errors"
                @click="dismiss"
            >
                <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path
                        d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z"
                    />
                </svg>
            </button>
        </div>

        <div v-for="failure in unread" :key="failure.id" class="flex flex-wrap items-start justify-between gap-2">
            <div class="flex flex-col gap-1">
                <!--
                    The group-level summary MissedPostsService wrote, with
                    the per-channel detail under it: "which post" and
                    "which channel of it" are different questions, and a
                    partially-failed group needs both answered.
                -->
                <p>{{ failure.error ?? t('calendar.errors.unknownReason') }}</p>
                <ul class="flex flex-col gap-0.5 text-xs">
                    <li v-for="channel in failure.channels" :key="channel.integration.id">
                        <span class="font-medium">{{ channel.integration.name }}</span>
                        — {{ channel.error ?? t('calendar.errors.unknownReason') }}
                    </li>
                </ul>
            </div>

            <Button
                variant="secondary"
                :loading="retrying === failure.id"
                :data-test="`retry-${failure.id}`"
                @click="retry(failure.id)"
            >
                {{ t('calendar.errors.retry') }}
            </Button>
        </div>

        <p v-if="retryError" data-test="retry-error">{{ retryError }}</p>
    </section>
</template>
