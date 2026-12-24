<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Button from '../ui/Button.vue';
import RepeatControl from './RepeatControl.vue';
import { api } from '../../api/client';
import { isAxiosError } from 'axios';
import { utcIsoToZonedInput, zonedInputToUtcIso } from '../../utils/zonedDateTime';
import { quickTimes } from '../../utils/quickTimes';
import { loginExpiresBefore } from '../../utils/loginExpiry';
import type { Integration } from '../../stores/integrations';
import type { RepeatRule } from './types';

type PublishMode = 'now' | 'schedule' | 'queue';

/**
 * The composer's "Publication" card (variant A): publish now or at a
 * time — chosen once — then ONE primary button that says exactly what it
 * is about to do, the moment included ("Schedule for Aug 20, 12:00").
 * "Save as draft" sits under it as a quiet button in either mode: a draft
 * is not a third way to publish, and as a third tab it hid the publish
 * button behind a choice that did not publish anything. It replaced a footer of three side-by-side buttons
 * whose blue one sat disabled with no word as to why.
 *
 * The emits are unchanged — `save-draft` / `save-schedule` / `save-now`
 * — so everything about *what* gets saved still lives in the parent
 * (PostEditor.vue and its session). `modelValue` is `publish_date`
 * as a UTC ISO string, or `null` while no date is chosen.
 */
const props = defineProps<{
    modelValue: string | null;
    integrations: Integration[];
    saving: boolean;
    /** The signed-in user's profile timezone (`auth.user.timezone`) — same value `CalendarGrid.vue` renders every entry in, so a date picked here lands on the exact slot the calendar shows it at. */
    timezone: string;
    /** Disables every save action — currently only "no channel selected" (see PostEditor.vue). */
    disabled?: boolean;
    /** Shown just above the save buttons — e.g. "saving now creates a new post" after a 409 (see PostEditor.vue). */
    notice?: string | null;
    /** Block 4: the post's recurrence rule. Repeating IS part of scheduling, which is why it lives in this component rather than beside it. */
    repeat: RepeatRule;
    /**
     * The mode the person used last (`user_preferences`), which the card opens on. It is a
     * default, never an order: a post that already has a date opens on «pick a time», because
     * showing a queue hint over a date the user chose would hide that date. This component
     * stays store-less — the editor owns the preference and hands it in.
     */
    preferredMode?: 'at' | 'queue';
}>();

const emit = defineEmits<{
    'update:modelValue': [string | null];
    'update:repeat': [RepeatRule];
    /** «В очередь»: the nearest slot this card shows as a hint (`null` = unknown or none). The editor keeps it to tell, after saving, whether the server's slot is the one the user saw. */
    'update:queueHint': [string | null];
    /** The person picked «pick a time» (`at`) or «queue» by hand. «Now» is never reported: it is not something to remember. */
    'mode-chosen': ['at' | 'queue'];
    'save-draft': [];
    'save-schedule': [];
    'save-now': [];
    'save-queue': [];
}>();

const { t, locale } = useI18n();

const MODES: PublishMode[] = ['now', 'schedule', 'queue'];
const MODE_LABEL: Record<PublishMode, string> = {
    now: 'editor.publish.modeNow',
    schedule: 'editor.publish.modeSchedule',
    queue: 'editor.publish.modeQueue',
};

const mode = ref<PublishMode>(props.preferredMode === 'queue' && props.modelValue === null ? 'queue' : 'schedule');

/** A click, as opposed to the mode the card opened on — only a click is worth remembering. */
function chooseMode(option: PublishMode): void {
    mode.value = option;

    if (option !== 'now') {
        emit('mode-chosen', option === 'queue' ? 'queue' : 'at');
    }
}

/**
 * «Срок входа»: channels whose sign-in runs out before the chosen time.
 * A warning, never a block — the user may reconnect before then. Only in
 * "at a time" mode: "now" publishes before any expiry the card has not
 * already flagged, and a queued post's slot is unknown until it is saved.
 */
const expiringBeforePublish = computed(() =>
    mode.value === 'schedule'
        ? props.integrations.filter((integration) => loginExpiresBefore(integration.login_expires_at, props.modelValue))
        : [],
);

/**
 * With one channel there is nothing to choose: the slot is that channel's.
 * The select only appears once there are several — and then starts on the
 * first rather than on an empty "choose a channel" that disabled the
 * button next to it.
 */
const slotIntegrationId = ref<string>('');
const slotTarget = computed(() =>
    props.integrations.some((integration) => integration.id === slotIntegrationId.value) ? slotIntegrationId.value : (props.integrations[0]?.id ?? ''),
);

const whenLabel = computed(() =>
    props.modelValue
        ? new Intl.DateTimeFormat(locale.value, {
              day: 'numeric',
              month: 'short',
              hour: '2-digit',
              minute: '2-digit',
              timeZone: props.timezone,
          }).format(new Date(props.modelValue))
        : null,
);

const primaryLabel = computed(() => {
    if (mode.value === 'now') {
        return t('editor.actions.publishNow');
    }

    if (mode.value === 'queue') {
        return t('editor.publish.queueNow');
    }

    return whenLabel.value ? t('editor.publish.scheduleFor', { when: whenLabel.value }) : t('editor.actions.schedule');
});

const primaryDisabled = computed(
    () =>
        props.disabled ||
        (mode.value === 'schedule' && (!props.modelValue || repeatIncomplete.value)) ||
        // No slot to take is not something saving could fix; say so up front.
        (mode.value === 'queue' && (queueUnavailable.value || repeatIncomplete.value)),
);

function submit(): void {
    if (mode.value === 'now') {
        emit('save-now');
    } else if (mode.value === 'queue') {
        emit('save-queue');
    } else {
        emit('save-schedule');
    }
}

/**
 * «В очередь»: the nearest slot free on EVERY selected channel, shown as a
 * hint only. The server picks the real slot when it saves (two people can
 * queue at once), so this is never sent back — it is kept in `queueHint` so
 * the editor can tell the user when the post landed somewhere else.
 */
const queueLoading = ref(false);
const queueUnavailable = ref(false);
const nextSlot = ref<string | null>(null);
const channelIds = computed(() => props.integrations.map((integration) => integration.id));

async function loadQueueHint(): Promise<void> {
    if (channelIds.value.length === 0) {
        return;
    }

    queueLoading.value = true;
    queueUnavailable.value = false;

    try {
        const { data } = await api.get<{ publish_date: string }>('/posts/find-slot', {
            params: { integration_id: channelIds.value, count: 1 },
        });
        nextSlot.value = data.publish_date;
        emit('update:queueHint', data.publish_date);
    } catch (error) {
        // 422: none of the channels has a free slot — a state to explain, not
        // a failure. Anything else is a failed request: the hint is simply
        // unknown, and saving can still ask the server.
        queueUnavailable.value = isAxiosError(error) && error.response?.status === 422;
        nextSlot.value = null;
        emit('update:queueHint', null);
    } finally {
        queueLoading.value = false;
    }
}

watch(
    [mode, channelIds],
    ([current]) => {
        if (current === 'queue') {
            void loadQueueHint();
        }
    },
    // `immediate`: the card can open already in queue mode (the remembered one),
    // and then there is no change for the watcher to see.
    { deep: true, immediate: true },
);

const queueHintLabel = computed(() => {
    if (!nextSlot.value) {
        return null;
    }

    return new Intl.DateTimeFormat(locale.value, {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: props.timezone,
    }).format(new Date(nextSlot.value));
});

/** Quick times — see utils/quickTimes.ts. */
const presets = computed(() => quickTimes(props.integrations.flatMap((integration) => integration.time_slots ?? []), props.timezone));

/**
 * Puts `time` ("HH:mm", profile timezone) on the chosen day. With no day
 * chosen yet it is today — or tomorrow when that time has already passed,
 * since a preset that lands in the past could never be saved.
 */
function applyPreset(time: string): void {
    const base = props.modelValue ?? new Date().toISOString();
    const day = utcIsoToZonedInput(base, props.timezone).slice(0, 10);
    let iso = zonedInputToUtcIso(`${day}T${time}`, props.timezone);

    if (!props.modelValue && new Date(iso).getTime() <= Date.now()) {
        const next = new Date(`${day}T00:00:00Z`);
        next.setUTCDate(next.getUTCDate() + 1);
        iso = zonedInputToUtcIso(`${next.toISOString().slice(0, 10)}T${time}`, props.timezone);
    }

    emit('update:modelValue', iso);
}

function isPresetChosen(time: string): boolean {
    return props.modelValue !== null && utcIsoToZonedInput(props.modelValue, props.timezone).slice(11, 16) === time;
}
const findingSlot = ref(false);
const slotError = ref(false);

/**
 * «Кобальт»: "Find free slot" lists several upcoming free slots (the API's
 * `count`) as buttons. The first is applied at once — what the button
 * always did — and the others stay one click away.
 */
const SLOT_OPTIONS = 4;
const slotOptions = ref<string[]>([]);

const slotLabel = computed(() => {
    const format = new Intl.DateTimeFormat(locale.value, {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: props.timezone,
    });

    return (iso: string) => format.format(new Date(iso));
});

function isChosen(iso: string): boolean {
    return props.modelValue !== null && new Date(props.modelValue).getTime() === new Date(iso).getTime();
}

// datetime-local is always the BROWSER's own local wall clock — it has
// no timezone concept of its own. Converting through `props.timezone`
// (the user's profile zone, not the browser's OS zone) on both edges is
// what keeps this picker agreeing with CalendarGrid.vue's rendering —
// see zonedDateTime.ts's docblock.
const localValue = computed({
    get(): string {
        return props.modelValue ? utcIsoToZonedInput(props.modelValue, props.timezone) : '';
    },
    set(value: string) {
        emit('update:modelValue', value ? zonedInputToUtcIso(value, props.timezone) : null);
    },
});

// A repeat with no end date is rejected by the server on purpose — an
// endless series would consume the organization's monthly post quota
// forever. Blocking the button here means the user is told before the
// round trip rather than by a 422 afterwards.
const repeatIncomplete = computed(() => props.repeat.unit !== null && !props.repeat.until);

async function findSlot(): Promise<void> {
    if (!slotTarget.value) {
        return;
    }

    findingSlot.value = true;
    slotError.value = false;

    try {
        const { data } = await api.get<{ publish_date: string; publish_dates?: string[] }>('/posts/find-slot', {
            params: { integration_id: slotTarget.value, count: SLOT_OPTIONS },
        });
        slotOptions.value = data.publish_dates?.length ? data.publish_dates : [data.publish_date];
        emit('update:modelValue', data.publish_date);
    } catch {
        slotError.value = true;
    } finally {
        findingSlot.value = false;
    }
}
</script>

<template>
    <section class="flex flex-col gap-4 rounded-lg border border-border bg-surface p-5">
        <h2 class="text-[15px] font-semibold text-text">{{ t('editor.publish.title') }}</h2>

        <!-- The chosen mode is state, not action: surface + weight +
             aria-pressed, never --primary (color.md §3.1). -->
        <div data-test="publish-mode" role="group" :aria-label="t('editor.publish.modeLabel')" class="grid grid-cols-3 overflow-hidden rounded-xl border border-border-strong">
            <button
                v-for="option in MODES"
                :key="option"
                type="button"
                class="border-l border-border-strong py-2 text-[13px] transition first:border-l-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary"
                :class="mode === option ? 'bg-surface-2 font-semibold text-text' : 'bg-surface text-muted hover:text-text'"
                :aria-pressed="mode === option"
                @click="chooseMode(option)"
            >
                {{ t(MODE_LABEL[option]) }}
            </button>
        </div>

        <template v-if="mode === 'schedule'">
            <div class="flex flex-col gap-1">
                <label for="publish-date" class="text-xs font-medium text-muted">{{ t('editor.schedule.publishDate') }}</label>
                <input
                    id="publish-date"
                    v-model="localValue"
                    type="datetime-local"
                    class="w-full rounded-xl border border-border-strong bg-surface px-3 py-2 font-mono text-[13px] text-text focus:outline-none focus:ring-2 focus:ring-primary"
                />
                <p class="text-[11px] text-muted">{{ t('editor.schedule.timezoneHint', { tz: timezone }) }}</p>
                <div class="flex flex-wrap items-center gap-1.5" role="group" :aria-label="t('editor.schedule.quickTime')">
                    <span class="text-xs text-muted">{{ t('editor.schedule.quickTime') }}</span>
                    <button
                        v-for="time in presets"
                        :key="time"
                        type="button"
                        data-test="time-preset"
                        class="rounded-xl border px-2.5 py-1.5 font-mono text-xs transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                        :class="isPresetChosen(time) ? 'border-text bg-surface font-semibold text-text' : 'border-border-strong bg-surface text-muted hover:text-text'"
                        :aria-pressed="isPresetChosen(time)"
                        @click="applyPreset(time)"
                    >
                        {{ time }}
                    </button>
                </div>
            </div>

            <div v-if="integrations.length > 0" class="flex flex-col gap-2 rounded-xl border border-border bg-surface-2 p-3">
                <div class="flex flex-wrap items-end gap-2">
                    <div v-if="integrations.length > 1" class="flex min-w-0 flex-1 flex-col gap-1">
                        <label for="slot-integration" class="text-xs font-medium text-muted">{{ t('editor.schedule.findSlotFor') }}</label>
                        <select
                            id="slot-integration"
                            :value="slotTarget"
                            class="rounded-xl border border-border-strong bg-surface px-2 py-1.5 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
                            @change="slotIntegrationId = ($event.target as HTMLSelectElement).value"
                        >
                            <option v-for="integration in integrations" :key="integration.id" :value="integration.id">
                                {{ integration.name }}
                            </option>
                        </select>
                    </div>
                    <p v-else class="min-w-0 flex-1 text-xs text-muted">{{ t('editor.publish.slotHint') }}</p>
                    <Button data-test="find-slot" variant="secondary" type="button" :loading="findingSlot" @click="findSlot">
                        {{ t('editor.schedule.findSlot') }}
                    </Button>
                </div>
                <p v-if="slotError" class="text-sm text-danger">{{ t('editor.schedule.findSlotError') }}</p>
                <div v-if="slotOptions.length > 1" class="flex flex-wrap gap-1.5" role="group" :aria-label="t('editor.schedule.freeSlots')">
                    <button
                        v-for="option in slotOptions"
                        :key="option"
                        type="button"
                        data-test="slot-option"
                        class="rounded-xl border px-2.5 py-1.5 font-mono text-xs transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                        :class="isChosen(option) ? 'border-text bg-surface font-semibold text-text' : 'border-border-strong bg-surface text-muted hover:text-text'"
                        :aria-pressed="isChosen(option)"
                        @click="emit('update:modelValue', option)"
                    >
                        {{ slotLabel(option) }}
                    </button>
                </div>
            </div>

        </template>

        <!-- The server chooses the time: nothing to type, only the slot it
             would take right now, as a hint. -->
        <div v-if="mode === 'queue'" data-test="queue-hint" class="flex flex-col gap-1 rounded-xl border border-border bg-surface-2 p-3">
            <p v-if="queueUnavailable" class="text-sm text-muted">{{ t('editor.publish.noSlots') }}</p>
            <p v-else-if="queueHintLabel" class="font-mono text-sm text-text">{{ t('editor.publish.nextSlot', { when: queueHintLabel }) }}</p>
            <p v-else-if="queueLoading" class="text-sm text-muted">{{ t('editor.publish.queueLoading') }}</p>
            <p class="text-[11px] text-muted">{{ t('editor.publish.queueHint') }}</p>
        </div>

        <template v-if="mode !== 'now'">
            <RepeatControl :model-value="repeat" :timezone="timezone" @update:model-value="emit('update:repeat', $event)" />
            <p v-if="repeatIncomplete" class="text-sm text-muted">{{ t('editor.repeat.needsEnd') }}</p>
        </template>

        <!-- --muted, not --warning (color.md §3.8, final review Important
             9): --warning is reserved on this screen for the plan-limit toast. -->
        <p v-if="notice" class="text-sm text-muted">{{ notice }}</p>
        <p v-if="expiringBeforePublish.length > 0" data-test="login-expires-warning" role="status" class="rounded-lg border border-warning-border bg-warning-soft px-3 py-2 text-sm text-warning">
            {{ t('editor.publish.loginExpiresBefore', { names: expiringBeforePublish.map((integration) => integration.name).join(', ') }) }}
        </p>

        <!-- The composer's one primary action (color.md §3.1). -->
        <Button data-test="publish-primary" variant="primary" type="button" class="w-full py-3 text-[15px]" :loading="saving" :disabled="primaryDisabled" @click="submit">
            {{ primaryLabel }}
        </Button>
        <p v-if="mode === 'schedule' && !modelValue && !disabled" class="-mt-2 text-center text-xs text-muted">{{ t('editor.publish.needsDate') }}</p>
        <!-- Quiet on purpose: the card keeps one primary button (color.md §3.1).
             A draft keeps whatever date is set, so it still lands on that day
             in the calendar, and needs none to be saved. -->
        <Button data-test="save-draft" variant="ghost" type="button" class="-mt-1 w-full" :loading="saving" :disabled="disabled" @click="emit('save-draft')">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M5 3h11l3 3v15H5z" />
                <path d="M8 3v5h8V3M8 21v-7h8v7" />
            </svg>
            {{ t('editor.actions.saveAsDraft') }}
        </Button>
        <p data-test="publish-summary" class="-mt-2 text-center text-xs text-muted">{{ t('editor.publish.channelCount', { count: integrations.length }) }}</p>
    </section>
</template>
