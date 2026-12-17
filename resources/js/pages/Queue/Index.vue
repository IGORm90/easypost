<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '../../layouts/AppLayout.vue';
import Toast from '../../components/ui/Toast.vue';
import Button from '../../components/ui/Button.vue';
import TimeSlotEditor from '../../components/channels/TimeSlotEditor.vue';
import ChannelAvatar from '../../components/editor/ChannelAvatar.vue';
import { api } from '../../api/client';
import { useAuthStore } from '../../stores/auth';
import { useIntegrationsStore } from '../../stores/integrations';

/**
 * The «Очередь» page: each channel's upcoming slots, free or holding a post.
 * Which slot a post lands on is the server's decision when it saves
 * (`type=queue`); this shows the grid that decision is made on, so a person can
 * see where the gaps are, and — for someone allowed to — change that grid: "the
 * queue" is a channel's weekly schedule, edited with the same editor and the
 * same endpoint as the channel settings. One channel at a time, and no primary
 * button (color.md §3.1): the way to fill a gap is "New post" in the sidebar.
 */
interface QueueSlot {
    at: string;
    post_group_id: string | null;
    state: 'SCHEDULED' | 'QUEUE' | 'PUBLISHED' | null;
    excerpt: string | null;
}

interface QueueChannel {
    id: string;
    name: string;
    provider_identifier: string;
    picture: string | null;
    disabled: boolean;
    can_manage: boolean;
    /** The whole weekly schedule, UTC minutes from Monday 00:00 — what the editor edits. */
    time_slots: number[];
    slots: QueueSlot[];
}

const WEEK_CHOICES = [1, 2, 4];

const { t, locale } = useI18n();
const auth = useAuthStore();
const integrations = useIntegrationsStore();

const weeks = ref(2);
const channels = ref<QueueChannel[]>([]);
const loading = ref(false);
const loadFailed = ref(false);

// Same zone the calendar and the editor render in.
const timezone = computed(() => auth.user?.timezone ?? 'UTC');

const slotLabel = computed(() => {
    const format = new Intl.DateTimeFormat(locale.value, {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: timezone.value,
    });

    return (iso: string) => format.format(new Date(iso));
});

async function load(): Promise<void> {
    loading.value = true;
    loadFailed.value = false;

    try {
        const { data } = await api.get<QueueChannel[]>('/queue', { params: { weeks: weeks.value } });
        channels.value = data;
    } catch {
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
}

/** The channel whose schedule is being edited (one at a time), and the unsaved copy being edited. */
const editingId = ref<string | null>(null);
const draft = ref<number[]>([]);
const savingSchedule = ref(false);
const scheduleSaveFailed = ref(false);

function startEditing(channel: QueueChannel): void {
    editingId.value = channel.id;
    draft.value = [...channel.time_slots];
    scheduleSaveFailed.value = false;
}

function stopEditing(): void {
    editingId.value = null;
    scheduleSaveFailed.value = false;
}

async function saveSchedule(channel: QueueChannel): Promise<void> {
    savingSchedule.value = true;
    scheduleSaveFailed.value = false;

    try {
        // Through the integrations store, not api directly: the editor's quick
        // times and slot hints read `time_slots` from that same store.
        await integrations.update(channel.id, { time_slots: draft.value });
        editingId.value = null;
        await load();
    } catch {
        scheduleSaveFailed.value = true;
    } finally {
        savingSchedule.value = false;
    }
}

function chooseWeeks(count: number): void {
    if (count !== weeks.value) {
        weeks.value = count;
        void load();
    }
}

onMounted(load);
</script>

<template>
    <AppLayout>
        <div class="flex flex-col gap-[18px]">
            <div class="flex flex-wrap items-end gap-4">
                <div class="flex flex-col gap-1">
                    <h1 class="text-[26px] font-semibold leading-tight tracking-tight text-text">{{ t('queue.title') }}</h1>
                    <p class="text-sm text-muted">{{ t('queue.intro') }}</p>
                </div>

                <!-- The chosen period is state, not an action: surface + weight +
                     aria-pressed, never --primary (color.md §3.1). -->
                <div
                    data-test="queue-weeks"
                    role="group"
                    :aria-label="t('queue.periodLabel')"
                    class="ml-auto grid grid-cols-3 overflow-hidden rounded-xl border border-border-strong"
                >
                    <button
                        v-for="count in WEEK_CHOICES"
                        :key="count"
                        type="button"
                        class="border-l border-border-strong px-4 py-2 font-mono text-[13px] transition first:border-l-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary"
                        :class="weeks === count ? 'bg-surface-2 font-semibold text-text' : 'bg-surface text-muted hover:text-text'"
                        :aria-pressed="weeks === count"
                        @click="chooseWeeks(count)"
                    >
                        {{ t('queue.weeks', { count }) }}
                    </button>
                </div>
            </div>

            <Toast v-if="loadFailed" variant="danger" @dismiss="loadFailed = false">{{ t('queue.loadError') }}</Toast>

            <p v-if="loading && channels.length === 0" class="text-sm text-muted">{{ t('ui.loading') }}</p>

            <p v-else-if="!loading && !loadFailed && channels.length === 0" class="text-sm text-muted">
                {{ t('queue.noChannels') }}
                <RouterLink :to="{ name: 'channels' }" class="text-text underline underline-offset-2 hover:no-underline">{{ t('queue.noChannelsLink') }}</RouterLink>
            </p>

            <section
                v-for="channel in channels"
                :key="channel.id"
                data-test="queue-channel"
                class="flex flex-col gap-3 rounded-lg border border-border bg-surface p-5"
                :class="{ 'opacity-60': channel.disabled }"
            >
                <header class="flex items-center gap-3">
                    <ChannelAvatar :name="channel.name" :picture="channel.picture" :provider-identifier="channel.provider_identifier" />
                    <h2 class="text-[15px] font-semibold text-text">{{ channel.name }}</h2>
                    <Button
                        v-if="channel.can_manage && editingId !== channel.id"
                        data-test="queue-edit-schedule"
                        variant="secondary"
                        type="button"
                        class="ml-auto"
                        @click="startEditing(channel)"
                    >
                        {{ t('queue.editSchedule') }}
                    </Button>
                </header>

                <div v-if="editingId === channel.id" data-test="queue-schedule-editor" class="flex flex-col gap-3 rounded-xl border border-border bg-surface-2 p-3">
                    <TimeSlotEditor v-model="draft" :timezone="timezone" />
                    <p v-if="scheduleSaveFailed" role="alert" class="text-sm text-danger">{{ t('queue.scheduleSaveFailed') }}</p>
                    <div class="flex gap-2">
                        <Button data-test="queue-schedule-save" variant="secondary" type="button" :loading="savingSchedule" @click="saveSchedule(channel)">
                            {{ t('queue.saveSchedule') }}
                        </Button>
                        <Button data-test="queue-schedule-cancel" variant="ghost" type="button" :disabled="savingSchedule" @click="stopEditing">
                            {{ t('ui.cancel') }}
                        </Button>
                    </div>
                </div>

                <p v-if="channel.slots.length === 0" data-test="queue-no-slots" class="text-sm text-muted">
                    {{ t('queue.noSlots') }}
                    <RouterLink :to="{ name: 'channels' }" class="text-text underline underline-offset-2 hover:no-underline">{{ t('queue.noSlotsLink') }}</RouterLink>
                </p>

                <ul v-else class="flex flex-col divide-y divide-border">
                    <li v-for="slot in channel.slots" :key="slot.at" data-test="queue-slot" class="flex flex-wrap items-baseline gap-x-4 gap-y-1 py-2">
                        <time :datetime="slot.at" class="w-44 shrink-0 font-mono text-[13px] text-text">{{ slotLabel(slot.at) }}</time>

                        <RouterLink
                            v-if="slot.post_group_id && slot.state"
                            data-test="queue-slot-post"
                            :to="{ name: 'post-edit', params: { id: slot.post_group_id } }"
                            class="flex min-w-0 flex-1 items-baseline gap-3 text-sm text-text hover:underline"
                        >
                            <span class="min-w-0 flex-1 truncate">{{ slot.excerpt }}</span>
                            <span class="shrink-0 text-xs text-muted">{{ t(`queue.state.${slot.state}`) }}</span>
                        </RouterLink>
                        <span v-else class="text-sm text-muted">{{ t('queue.free') }}</span>
                    </li>
                </ul>
            </section>
        </div>
    </AppLayout>
</template>
