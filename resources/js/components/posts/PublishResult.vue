<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import Badge from '../ui/Badge.vue';
import Button from '../ui/Button.vue';
import ChannelAvatar from '../editor/ChannelAvatar.vue';
import { api } from '../../api/client';
import { useAuthStore } from '../../stores/auth';
import { useIntegrationsStore } from '../../stores/integrations';
import { usePostsStore } from '../../stores/posts';
import type { PostGroupApi } from '../editor/types';

/**
 * How a settled group went, channel by channel — the screen that answers
 * "did it go out, and where can I see it?" without opening the editor.
 *
 * It reads `GET /posts/{group}` and the channels store and adds no
 * endpoint of its own. A card is one CHANNEL, not one segment: a thread
 * is one card whose link opens its first segment, and a thread that went
 * out only in part says so ("2 of 3 parts published") instead of looking
 * either fully done or fully failed.
 *
 * A retry stays on this screen. The group goes back to the queue, so the
 * screen asks for it again every few seconds until nothing is waiting
 * any more, and stops the moment it is left — an abandoned tab must not
 * keep polling forever. The error text is shown exactly as the
 * publishing pipeline stored it; turning provider errors into friendlier
 * wording belongs to the providers, not here.
 */
const props = defineProps<{ groupId: string }>();

const { t, locale } = useI18n();
const router = useRouter();
const auth = useAuthStore();
const integrations = useIntegrationsStore();
const posts = usePostsStore();

const POLL_MS = 3000;

type Outcome = 'published' | 'failed' | 'queued';
type Chain = PostGroupApi['posts'][number];

const group = ref<PostGroupApi | null>(null);
const loadFailed = ref(false);
const retrying = ref(false);
const duplicating = ref(false);

async function load(): Promise<void> {
    try {
        const { data } = await api.get<PostGroupApi>(`/posts/${props.groupId}`);
        group.value = data;
        loadFailed.value = false;
    } catch {
        loadFailed.value = true;
    }
}

if (integrations.list.length === 0) {
    void integrations.fetch();
}
if (integrations.providers.length === 0) {
    void integrations.fetchProviders();
}
void load();

function outcomeOf(chain: Chain): Outcome {
    const states = chain.value.map((segment) => segment.state);

    if (states.includes('ERROR')) {
        return 'failed';
    }

    return states.every((state) => state === 'PUBLISHED') ? 'published' : 'queued';
}

const cards = computed(() =>
    (group.value?.posts ?? []).map((chain) => {
        const ordered = [...chain.value].sort((a, b) => a.order - b.order);
        const integration = integrations.list.find((item) => item.id === chain.integration_id) ?? null;
        const provider = integration ? integrations.providers.find((item) => item.identifier === integration.provider_identifier) : undefined;
        const published = ordered.filter((segment) => segment.state === 'PUBLISHED').length;
        const failedSegment = ordered.find((segment) => segment.state === 'ERROR');

        return {
            id: chain.integration_id,
            integration,
            networkName: provider?.name ?? integration?.provider_identifier ?? '',
            outcome: outcomeOf(chain),
            // Only a thread can be "in part"; a single post is all or nothing.
            partial: ordered.length > 1 && published > 0 && published < ordered.length ? { published, total: ordered.length } : null,
            error: failedSegment?.error ?? null,
            url: ordered[0]?.release_url ?? null,
            publishedAt: [...ordered].reverse().find((segment) => segment.published_at !== null)?.published_at ?? null,
        };
    }),
);

const hasFailures = computed(() => cards.value.some((card) => card.outcome === 'failed'));
const waiting = computed(() => cards.value.some((card) => card.outcome === 'queued'));

/**
 * "Edit" is only honest while nothing has gone out: a group with a
 * released segment is locked at the API, so the button would lead to a
 * screen that cannot save over it.
 */
const canEdit = computed(() => hasFailures.value && !waiting.value && (group.value?.posts ?? []).every((chain) => chain.value.every((segment) => segment.published_at === null)));

const content = computed(() => group.value?.posts[0]?.value.slice().sort((a, b) => a.order - b.order)[0]?.content ?? '');

let timer: ReturnType<typeof setInterval> | null = null;

function stopPolling(): void {
    if (timer !== null) {
        clearInterval(timer);
        timer = null;
    }
}

watch(
    waiting,
    (isWaiting) => {
        if (isWaiting && timer === null) {
            timer = setInterval(() => void load(), POLL_MS);
        } else if (!isWaiting) {
            stopPolling();
        }
    },
    { immediate: true },
);

onBeforeUnmount(stopPolling);

async function retry(): Promise<void> {
    retrying.value = true;

    try {
        const { data } = await api.post<PostGroupApi>(`/posts/${props.groupId}/retry`);
        group.value = data;
    } catch {
        await load();
    } finally {
        retrying.value = false;
    }
}

async function duplicate(): Promise<void> {
    duplicating.value = true;

    try {
        const id = await posts.duplicate(props.groupId);
        await router.push({ name: 'post-edit', params: { id } });
    } catch {
        // The api client already toasts a plan-limit 402; the button simply comes back.
    } finally {
        duplicating.value = false;
    }
}

function badgeStatus(outcome: Outcome): 'success' | 'danger' | 'scheduled' {
    return outcome === 'published' ? 'success' : outcome === 'failed' ? 'danger' : 'scheduled';
}

function timeLabel(iso: string): string {
    return new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium', timeStyle: 'short', timeZone: auth.user?.timezone ?? 'UTC' }).format(new Date(iso));
}
</script>

<template>
    <section class="mx-auto flex w-full max-w-3xl flex-col gap-5 px-4 py-6">
        <header class="flex flex-col gap-1">
            <h1 class="text-xl font-semibold text-text">{{ t('postResult.title') }}</h1>
            <p class="text-sm text-muted">{{ waiting ? t('postResult.subtitleWaiting') : hasFailures ? t('postResult.subtitleFailed') : t('postResult.subtitlePublished') }}</p>
        </header>

        <p v-if="loadFailed && group === null" data-test="load-error" class="rounded-lg border border-danger-border bg-danger-soft px-4 py-3 text-sm text-danger">
            {{ t('postResult.loadError') }}
        </p>

        <ul v-if="group" class="flex flex-col gap-3">
            <li v-for="card in cards" :key="card.id" data-test="channel-card" class="flex flex-col gap-3 rounded-lg border border-border bg-surface p-4">
                <div class="flex items-center gap-3">
                    <ChannelAvatar v-if="card.integration" :name="card.integration.name" :picture="card.integration.picture" :provider-identifier="card.integration.provider_identifier" />
                    <div class="flex min-w-0 flex-1 flex-col">
                        <span class="truncate text-sm font-medium text-text">{{ card.integration?.name ?? t('postResult.channelRemoved') }}</span>
                        <span v-if="card.networkName" class="text-xs text-muted">{{ card.networkName }}</span>
                    </div>
                    <Badge :status="badgeStatus(card.outcome)">{{ t(`postResult.outcome.${card.outcome}`) }}</Badge>
                </div>

                <p v-if="card.partial" class="text-xs text-muted">{{ t('postResult.partial', { published: card.partial.published, total: card.partial.total }) }}</p>
                <p v-if="card.publishedAt" class="font-mono text-xs text-muted">{{ timeLabel(card.publishedAt) }}</p>
                <p v-if="card.error" class="rounded border border-danger-border bg-danger-soft px-3 py-2 text-sm text-danger">{{ card.error }}</p>

                <a
                    v-if="card.url"
                    data-test="open-in-network"
                    :href="card.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="self-start text-sm font-medium text-primary hover:text-primary-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                >
                    {{ t('postResult.openIn', { network: card.networkName }) }}
                </a>
            </li>
        </ul>

        <div v-if="group && content" data-test="post-content" class="rounded-lg border border-border bg-surface-2 p-4">
            <h2 class="mb-2 text-xs font-semibold uppercase tracking-wider text-muted">{{ t('postResult.content') }}</h2>
            <p class="whitespace-pre-wrap text-sm text-text">{{ content }}</p>
        </div>

        <div v-if="group" class="flex flex-wrap items-center gap-2">
            <Button v-if="hasFailures" data-test="retry" :loading="retrying" @click="retry">{{ t('postResult.retry') }}</Button>
            <Button v-else-if="!waiting" data-test="new-post" @click="router.push({ name: 'post-create' })">{{ t('postResult.newPost') }}</Button>
            <Button v-if="canEdit" data-test="edit" variant="secondary" @click="router.push({ name: 'post-edit', params: { id: groupId } })">{{ t('postResult.edit') }}</Button>
            <Button data-test="duplicate" variant="secondary" :loading="duplicating" @click="duplicate">{{ t('postResult.duplicate') }}</Button>
            <Button v-if="hasFailures" data-test="new-post-secondary" variant="secondary" @click="router.push({ name: 'post-create' })">{{ t('postResult.newPost') }}</Button>
        </div>
    </section>
</template>
