<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Toast from '../ui/Toast.vue';
import Button from '../ui/Button.vue';
import TagFilter from '../calendar/TagFilter.vue';
import TagManager from '../tags/TagManager.vue';
import ChannelPicker from './ChannelPicker.vue';
import ChannelAvatar from './ChannelAvatar.vue';
import SharedComposer, { type ComposerCounter } from './SharedComposer.vue';
import ChannelVariations, { type VariationRow } from './ChannelVariations.vue';
import ThreadEditor from './ThreadEditor.vue';
import ScheduleControls from './ScheduleControls.vue';
import PostSettingsFields from './PostSettingsFields.vue';
import PreviewPane from '../previews/PreviewPane.vue';
import ShareLinkModal from '../posts/ShareLinkModal.vue';
import CommentThread from '../posts/CommentThread.vue';
import { mergeCapabilities } from './mergeCapabilities';
import { useIntegrationsStore, type ProviderCapabilities, type ProviderPostSettingField } from '../../stores/integrations';
import { useAuthStore } from '../../stores/auth';
import { useNoticeStore } from '../../stores/notice';
import { usePreferencesStore } from '../../stores/preferences';
import { api } from '../../api/client';
import type { CalendarTag } from '../../stores/posts';
import { SIGNATURE_SEPARATOR, useEditorSession, type SaveOutcome } from '../../composables/useEditorSession';
import type { SaveType, SetDto, SignatureDto } from './types';

/**
 * The post composer — the body of the /posts/new and /posts/:id/edit
 * pages (pages/Posts/Editor.vue), laid out as the redesign's variant A
 * ("one field + a publication card"). It used to be a full-screen modal
 * over the calendar; as a page it has an address, Back leaves it, and
 * the sidebar's "New post" reaches it from anywhere.
 *
 *
 *  - left: the channels as avatar toggles, then ONE field — the shared
 *    thread every channel publishes — and a row of chips that open the
 *    post's settings: texts per channel, signature, tags, comments;
 *  - right: the publication card (now / at a time / draft, and one
 *    primary button that names the moment) over the preview.
 *
 * It replaced two fields for one text: a "shared text" box AND a
 * per-channel tab underneath it, both on screen at once even with a
 * single channel. Now a channel follows the shared thread until the user
 * deliberately gives it its own text under "Texts per channel" — and the
 * row says which of the two it is.
 *
 * `groupId === null` composes a brand-new group (`POST /api/posts`); a
 * non-null id loads and edits an existing one (`PUT /api/posts/{group}`).
 * Everything about the post itself — drafts, sync, the save/lock/confirm
 * state machine — lives in `useEditorSession`; this component binds to it.
 *
 * Provider identity never branches here: previews go through
 * `PreviewPane`'s registry and channel marks through `ChannelAvatar`'s.
 */
const props = defineProps<{ groupId: string | null }>();
/**
 * `dirty` tells the page whether leaving would lose work, so it can ask
 * first — a page, unlike the modal it replaced, can be left by any link.
 */
/**
 * `published` is the editor saying "this group is fully out — there is
 * nothing here to edit, its result screen is the place for it". The page
 * decides where that is; the editor only reports what it loaded.
 */
const emit = defineEmits<{ close: []; saved: []; dirty: [boolean]; published: [] }>();

const { t, locale } = useI18n();
const integrations = useIntegrationsStore();
const auth = useAuthStore();
const notice = useNoticeStore();
const preferences = usePreferencesStore();

// Same source CalendarGrid.vue renders in — see zonedDateTime.ts for why
// the publication card must convert against this and never the OS zone.
const timezone = computed(() => auth.user?.timezone ?? 'UTC');

// Catalogs: fetched and displayed here, with no rules to protect, so they
// stay out of the session. `signatures` is handed to it because the
// payload and the preview append the chosen one.
const sets = ref<SetDto[]>([]);
const signatures = ref<SignatureDto[]>([]);
const availableTags = ref<CalendarTag[]>([]);

const shareOpen = ref(false);
/** The tag manager opens as a dialog over the page. */
const tagManagerOpen = ref(false);

const session = useEditorSession({ groupId: () => props.groupId, signatures });
const {
    loading,
    saving,
    networkError,
    generalErrors,
    channelErrors,
    selectedChannelIds,
    channelDrafts,
    activeChannelId,
    commonSegments,
    selectedTags,
    publishDate,
    repeat,
    shareToken,
    loadedFromServer,
    pendingSaveType,
    locked,
    isEditing,
    setChannels,
    setCommonSegments,
    updateSegments,
    setSettings,
    detach,
    reattach,
    setSignatureForAll,
    signatureFor,
    previewSegments,
} = session;

/** A tag created from here is meant for this post: it goes straight into the selection. */
function onTagCreated(tag: CalendarTag): void {
    if (!selectedTags.value.includes(tag.id)) {
        selectedTags.value = [...selectedTags.value, tag.id];
    }
}

/**
 * Keyed off `props.groupId`, not the session's `isEditing`: a group that
 * loaded already published stops being "edited" — and a published post is
 * exactly the one people most want to share (Task 1.1).
 */
const canShare = computed(() => props.groupId !== null && loadedFromServer.value);

function providerFor(identifier: string | undefined) {
    return integrations.providers.find((provider) => provider.identifier === identifier);
}

function integrationById(id: string) {
    return integrations.list.find((integration) => integration.id === id);
}

function integrationName(id: string): string {
    return integrationById(id)?.name ?? id;
}

function capabilitiesFor(id: string): ProviderCapabilities | undefined {
    return providerFor(integrationById(id)?.provider_identifier)?.capabilities;
}

function postSettingsFor(id: string): ProviderPostSettingField[] {
    return providerFor(integrationById(id)?.provider_identifier)?.post_settings ?? [];
}

const selectedIntegrations = computed(() =>
    selectedChannelIds.value.map((id) => integrationById(id)).filter((integration): integration is NonNullable<typeof integration> => Boolean(integration)),
);

/**
 * The shared thread only has to suit the channels that still follow it: a
 * channel with its own text no longer receives it, so it must not hold the
 * shared field to its limits either. With every channel detached the
 * field still works, against all of them.
 */
const composerCapabilities = computed(() => {
    const following = selectedChannelIds.value.filter((id) => !channelDrafts[id]?.dirty);
    const ids = following.length > 0 ? following : selectedChannelIds.value;

    return mergeCapabilities(ids.map(capabilitiesFor).filter((capabilities): capabilities is ProviderCapabilities => Boolean(capabilities)));
});

function signatureLength(channelId: string): number {
    const signature = signatureFor(channelId);
    return signature ? [...SIGNATURE_SEPARATOR, ...signature.content].length : 0;
}

/**
 * One counter per channel, of what it will actually PUBLISH — signature
 * included, its own text if it has one — counted in code points like the
 * server's `mb_strlen`. The longest message of the thread is the one that
 * can break the limit, so that is the one counted.
 */
const counters = computed<ComposerCounter[]>(() =>
    selectedChannelIds.value.flatMap((id) => {
        const capabilities = capabilitiesFor(id);
        if (!capabilities) {
            return [];
        }

        const count = Math.max(0, ...previewSegments(id).map((segment) => [...segment.content].length));

        return [{ id, label: integrationName(id), count, limit: capabilities.maxCharacters }];
    }),
);

/**
 * A channel is in error if the server already rejected it, or if the
 * client can already tell it would be: over its own `maxCharacters`
 * (signature included), a thread on a network without `supportsThreads`,
 * or past `maxThreadLength` — all from that channel's own capabilities.
 */
function channelHasError(id: string): boolean {
    if (Object.keys(channelErrors[id] ?? {}).length > 0) {
        return true;
    }

    const draft = channelDrafts[id];
    const capabilities = capabilitiesFor(id);

    if (!draft || !capabilities) {
        return false;
    }

    if (draft.segments.length > 1 && !capabilities.supportsThreads) {
        return true;
    }

    if (capabilities.maxThreadLength !== null && draft.segments.length > capabilities.maxThreadLength) {
        return true;
    }

    const extra = signatureLength(id);

    return draft.segments.some((segment, index, all) => [...segment.content].length + (index === all.length - 1 ? extra : 0) > capabilities.maxCharacters);
}

const variationRows = computed<VariationRow[]>(() =>
    selectedIntegrations.value.map((integration) => ({
        id: integration.id,
        name: integration.name,
        providerName: providerFor(integration.provider_identifier)?.name ?? integration.provider_identifier,
        providerIdentifier: integration.provider_identifier,
        picture: integration.picture,
        own: channelDrafts[integration.id]?.dirty ?? false,
        hasError: channelHasError(integration.id),
    })),
);

const ownCount = computed(() => variationRows.value.filter((row) => row.own).length);
const anyChannelError = computed(() => variationRows.value.some((row) => row.hasError));

function errorsFor(id: string): string[] {
    return Object.values(channelErrors[id] ?? {}).flat();
}

// --- The settings chips under the text ----------------------------------

type Panel = 'variations' | 'signature' | 'tags' | 'comments';

/** One panel at a time: they all open into the same spot under the chips. */
const openPanel = ref<Panel | null>(null);
/** Which channel row "Texts per channel" opens on — set when an error points at one. */
const variationFocus = ref<string | null>(null);

function togglePanel(panel: Panel): void {
    openPanel.value = openPanel.value === panel ? null : panel;
}

/**
 * A server error lands on a channel and segment (see the session's
 * `applyServerErrors`). The channel's row is where that error is shown,
 * so the editor opens it there instead of leaving a red "!" somewhere the
 * user has to go looking for.
 */
watch(
    () => selectedChannelIds.value.find((id) => errorsFor(id).length > 0) ?? null,
    (id) => {
        if (id) {
            openPanel.value = 'variations';
            variationFocus.value = id;
        }
    },
);

/** What the "Signature" chip shows: one signature for the whole post, or "different per channel". */
const postSignature = computed<string | null | 'mixed'>(() => {
    const ids = new Set(selectedChannelIds.value.map((id) => channelDrafts[id]?.signatureId ?? null));

    return ids.size > 1 ? 'mixed' : ([...ids][0] ?? null);
});

function signatureExcerpt(signature: SignatureDto): string {
    return signature.content.slice(0, 40);
}

const signatureChipLabel = computed(() => {
    if (postSignature.value === 'mixed') {
        return t('editor.panels.signatureMixed');
    }

    const signature = signatures.value.find((candidate) => candidate.id === postSignature.value);

    return signature ? signatureExcerpt(signature) : t('editor.panels.signatureNone');
});

function onPostSignature(event: Event): void {
    const value = (event.target as HTMLSelectElement).value;

    if (value !== 'mixed') {
        setSignatureForAll(value === '' ? null : value);
    }
}

// --- Catalogs and lifecycle ----------------------------------------------

async function fetchSets(): Promise<void> {
    const { data } = await api.get<SetDto[]>('/sets');
    sets.value = data;
}

/**
 * Task 1.4. ChannelPicker collects the name only — it stays store-less
 * and HTTP-less — so the request lives here, next to the `sets` list it
 * feeds. The created set is appended rather than refetched: `POST` returns
 * the same SetResource shape `GET` does.
 */
async function saveSet(name: string): Promise<void> {
    try {
        const { data } = await api.post<SetDto>('/sets', { name, integration_ids: selectedChannelIds.value });
        sets.value = [...sets.value, data];
    } catch {
        generalErrors.value.push(t('sets.saveError'));
    }
}

async function fetchSignatures(): Promise<void> {
    const { data } = await api.get<SignatureDto[]>('/signatures');
    signatures.value = data;
}

async function fetchTags(): Promise<void> {
    const { data } = await api.get<CalendarTag[]>('/tags');
    availableTags.value = data;
}

/**
 * Everything a save would send, as one string. "Unsaved" means this
 * differs from what it was right after opening — not "the form is
 * non-empty": an existing post opens full of text and has nothing to lose
 * until something in it changes.
 */
const composition = computed(() =>
    JSON.stringify([selectedChannelIds.value, commonSegments.value, channelDrafts, selectedTags.value, publishDate.value, repeat.value]),
);
const openedAs = ref<string | null>(null);
const dirty = computed(() => openedAs.value !== null && composition.value !== openedAs.value);

watch(dirty, (value) => emit('dirty', value));

// --- Remembered channels ----------------------------------------------------
//
// Only a brand-new post uses them: an existing post's channels come from the
// post, and a duplicate arrives as an existing post. So the switch is offered
// there and nowhere else, and the selection is written down only when a new
// post is actually saved — never on a click, never from an abandoned editor.

const remembered = computed(() => preferences.rememberedChannels);
const isNewPost = computed(() => props.groupId === null);
/** `undefined` hides the switch in the picker: there is nothing to remember on an existing post. */
const rememberSwitch = computed(() => (isNewPost.value ? remembered.value.enabled : undefined));
/** How many remembered channels no longer exist — said once, quietly, instead of dropping them without a word. */
const droppedRemembered = ref(0);

/**
 * Preselects the remembered channels on a new post that came with none.
 * Only a channel that is gone is dropped; a merely disabled one stays, as it
 * would if picked by hand (ChannelPicker allows it). Runs before `openedAs` is
 * taken, so the preselection is not an unsaved change.
 */
function applyRememberedChannels(): void {
    droppedRemembered.value = 0;

    // A failed load leaves the channel list empty, and everything would then look "gone".
    if (!isNewPost.value || networkError.value || selectedChannelIds.value.length > 0 || !remembered.value.enabled) {
        return;
    }

    const live = remembered.value.integration_ids.filter((id) => integrationById(id) !== undefined);
    droppedRemembered.value = remembered.value.integration_ids.length - live.length;

    if (live.length > 0) {
        setChannels(live);
    }
}

function onRememberSwitch(enabled: boolean): void {
    // Off empties the list (the server does the same), so an old selection cannot come back with the switch.
    void preferences.set('editor.remembered_channels', { enabled, integration_ids: enabled ? remembered.value.integration_ids : [] });
}

function rememberSelection(): void {
    if (isNewPost.value && remembered.value.enabled) {
        void preferences.set('editor.remembered_channels', { enabled: true, integration_ids: selectedChannelIds.value.slice(0, 100) });
    }
}

async function init(): Promise<void> {
    shareOpen.value = false;
    openPanel.value = null;
    variationFocus.value = null;
    openedAs.value = null;

    await session.open(() =>
        Promise.all([integrations.fetch(), integrations.fetchProviders(), fetchSets(), fetchSignatures(), fetchTags(), preferences.fetch()]),
    );

    applyRememberedChannels();
    openedAs.value = composition.value;

    if (session.groupState.value === 'PUBLISHED') {
        emit('published');
    }
}

// The page reuses this component when the address changes from one post
// to another (or to /posts/new), so a new id is a new session.
watch(
    () => props.groupId,
    () => void init(),
    { immediate: true },
);

// Saving is only ever blocked by "nothing to save" — a locked group no
// longer disables it (Finding 2): the composed text can still reach the
// server, just as a new group.
const saveDisabled = computed(() => selectedChannelIds.value.length === 0);

/** Some channels are out and the group is not settled: say how far it got, not just that it is locked. */
const partlyPublished = computed(() => locked.value && session.releasedChannels.value.released > 0 && session.groupState.value !== 'PUBLISHED');

const scheduleNotice = computed(() => (locked.value ? t('editor.lockedRetry') : null));

/** `saved` is the only outcome that ends the session; every other one is already on screen via the session's state. */
function onOutcome(outcome: SaveOutcome): void {
    if (outcome === 'saved') {
        rememberSelection();
        announceQueuedSlot();
        emit('saved');
    }
}

/**
 * «В очередь»: the nearest slot the card showed before saving. The server
 * picks the real one on save, so this is only ever compared, never sent.
 */
const queueHint = ref<string | null>(null);

/**
 * After a queue save, says when the post really goes out — the editor is
 * about to close, so it goes through the app-wide notice. If the slot the
 * user was shown was taken in the meantime (someone else queued first), it
 * says that instead of quietly showing a different time as if nothing
 * happened.
 */
function announceQueuedSlot(): void {
    const saved = session.lastSaved.value;
    if (!saved?.queuedSlot) {
        return;
    }

    const format = new Intl.DateTimeFormat(locale.value, {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: timezone.value,
    });
    const when = format.format(new Date(saved.queuedSlot));
    const wasShown = queueHint.value !== null && new Date(queueHint.value).getTime() !== new Date(saved.queuedSlot).getTime();

    notice.show(wasShown ? t('editor.queue.shifted', { slot: format.format(new Date(queueHint.value as string)), when }) : t('editor.queue.queued', { when }));
}

async function requestSave(type: SaveType): Promise<void> {
    onOutcome(await session.save(type));
}

async function confirmPendingSave(): Promise<void> {
    onOutcome(await session.confirm());
}

// Keyed off `isEditing`, not `props.groupId`: after a 409 re-target the
// next save creates a NEW group, so the header stops saying "edit".
const pageTitle = computed(() => (isEditing.value ? t('editor.titleEdit') : t('editor.titleNew')));

const previewIntegration = computed(() => (activeChannelId.value ? integrationById(activeChannelId.value) : undefined));
const previewSegmentsForActive = computed(() =>
    activeChannelId.value ? previewSegments(activeChannelId.value).map((segment) => ({ content: segment.content })) : [],
);
</script>

<template>
    <div class="flex flex-col gap-5">
        <header class="flex flex-wrap items-center gap-3">
            <h1 class="text-2xl font-semibold text-text">{{ pageTitle }}</h1>
            <div class="ml-auto flex items-center gap-2">
                <Button v-if="canShare" variant="secondary" @click="shareOpen = true">{{ t('calendar.share.menuItem') }}</Button>
                <!--
                    "Close", not "Cancel": the locked-post confirmation has a
                    "Cancel" that KEEPS the composition, and two buttons with
                    one label and opposite consequences is the trap Task 25
                    round 3 removed. Leaving asks first if anything would be lost.
                -->
                <Button data-test="editor-cancel" variant="ghost" @click="emit('close')">{{ t('ui.close') }}</Button>
            </div>
        </header>

        <div v-if="loading" class="py-16 text-center text-sm text-muted">{{ t('ui.loading') }}</div>

        <!--
            Variant A: the post on the left, how it goes out on the right.
            The page scrolls as one; from `lg` up the right column sticks to
            the top, so the publish button stays in reach under a long
            thread. Below `lg` the columns stack. No footer: saving is the
            publication card's one primary button.
        -->
        <div v-else class="grid grid-cols-1 items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(340px,400px)]">
            <div class="flex min-w-0 flex-col gap-5">
                <!-- variant="muted", not "warning" (color.md §3.8): --warning
                     on this screen is reserved for the plan-limit toast. -->
                <Toast v-if="partlyPublished" data-test="partly-published" variant="muted">
                    {{ t('editor.partlyPublished', { released: session.releasedChannels.value.released, total: session.releasedChannels.value.total }) }}
                </Toast>
                <Toast v-else-if="locked" variant="muted">{{ t('editor.locked') }}</Toast>
                <Toast v-if="networkError" variant="danger" @dismiss="networkError = false">{{ t('editor.networkError') }}</Toast>
                <Toast v-if="generalErrors.length" variant="danger" @dismiss="generalErrors = []">
                    <p v-for="(message, index) in generalErrors" :key="index">{{ message }}</p>
                </Toast>

                <section data-test="editor-channels">
                    <ChannelPicker
                        :model-value="selectedChannelIds"
                        :integrations="integrations.list"
                        :providers="integrations.providers"
                        :sets="sets"
                        :remember="rememberSwitch"
                        @update:model-value="setChannels"
                        @update:remember="onRememberSwitch"
                        @save-set="saveSet"
                    />
                    <Toast v-if="droppedRemembered > 0" data-test="remembered-dropped" variant="muted" class="mt-3" @dismiss="droppedRemembered = 0">
                        {{ t('editor.remember.dropped', { count: droppedRemembered }) }}
                    </Toast>
                </section>

                <p v-if="selectedChannelIds.length === 0" class="text-sm text-muted">{{ t('editor.pickChannel') }}</p>

                <section v-else data-test="editor-text" class="flex flex-col gap-5">
                    <SharedComposer
                        v-if="composerCapabilities"
                        :model-value="commonSegments"
                        :capabilities="composerCapabilities"
                        :counters="counters"
                        @update:model-value="setCommonSegments"
                    />

                    <div class="flex flex-col gap-2.5">
                        <h3 class="text-xs font-medium text-muted">{{ t('editor.panels.title') }}</h3>
                        <!-- An open chip is state, not action: ring + surface +
                             weight + aria-expanded, never --primary (color.md §3.1). -->
                        <div class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                data-test="panel-toggle-variations"
                                :aria-expanded="openPanel === 'variations'"
                                aria-controls="editor-panel"
                                class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-2 text-[13px] transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                :class="openPanel === 'variations' ? 'border-text bg-surface-2 font-semibold text-text' : 'border-border-strong bg-surface text-text hover:bg-surface-2'"
                                @click="togglePanel('variations')"
                            >
                                {{ t('editor.panels.variations') }}<template v-if="ownCount > 0"> · {{ t('editor.panels.ownCount', { count: ownCount }) }}</template>
                                <span v-if="anyChannelError" class="rounded bg-danger-soft px-1.5 text-[11px] font-semibold text-danger">{{ t('editor.variations.hasError') }}</span>
                            </button>
                            <button
                                type="button"
                                data-test="panel-toggle-signature"
                                :aria-expanded="openPanel === 'signature'"
                                aria-controls="editor-panel"
                                class="inline-flex max-w-full items-center gap-1.5 rounded-xl border px-3 py-2 text-[13px] transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                :class="openPanel === 'signature' ? 'border-text bg-surface-2 font-semibold text-text' : 'border-border-strong bg-surface text-text hover:bg-surface-2'"
                                @click="togglePanel('signature')"
                            >
                                <span class="truncate">{{ t('editor.signature') }}: {{ signatureChipLabel }}</span>
                            </button>
                            <button
                                type="button"
                                data-test="panel-toggle-tags"
                                :aria-expanded="openPanel === 'tags'"
                                aria-controls="editor-panel"
                                class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-2 text-[13px] transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                :class="openPanel === 'tags' ? 'border-text bg-surface-2 font-semibold text-text' : 'border-border-strong bg-surface text-text hover:bg-surface-2'"
                                @click="togglePanel('tags')"
                            >
                                {{ t('editor.tags') }}<template v-if="selectedTags.length > 0"> · <span class="font-mono">{{ selectedTags.length }}</span></template>
                            </button>
                            <!-- Task 1.6: comments belong to a saved group, so a brand-new post has no chip at all. -->
                            <button
                                v-if="props.groupId"
                                type="button"
                                data-test="panel-toggle-comments"
                                :aria-expanded="openPanel === 'comments'"
                                aria-controls="editor-panel"
                                class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-2 text-[13px] transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                :class="openPanel === 'comments' ? 'border-text bg-surface-2 font-semibold text-text' : 'border-border-strong bg-surface text-text hover:bg-surface-2'"
                                @click="togglePanel('comments')"
                            >
                                {{ t('comments.title') }}
                            </button>
                        </div>

                        <div v-if="openPanel" id="editor-panel">
                            <ChannelVariations
                                v-if="openPanel === 'variations'"
                                :rows="variationRows"
                                :open="variationFocus"
                                @detach="detach"
                                @reattach="reattach"
                            >
                                <template #channel="{ id, own }">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <label :for="`channel-signature-${id}`" class="text-xs font-medium text-muted">{{ t('editor.signature') }}</label>
                                        <select
                                            :id="`channel-signature-${id}`"
                                            v-model="channelDrafts[id].signatureId"
                                            class="rounded-xl border border-border-strong bg-surface px-2 py-1.5 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
                                        >
                                            <!-- Finding 4: a loaded group cannot truthfully say "no signature" — see the signature panel below. -->
                                            <option :value="null">{{ loadedFromServer ? t('editor.signatureUnknown') : t('editor.noSignature') }}</option>
                                            <option v-for="signature in signatures" :key="signature.id" :value="signature.id">{{ signatureExcerpt(signature) }}</option>
                                        </select>
                                    </div>

                                    <PostSettingsFields
                                        v-if="postSettingsFor(id).length > 0"
                                        :fields="postSettingsFor(id)"
                                        :integration-id="id"
                                        :model-value="channelDrafts[id].settings"
                                        @update:model-value="setSettings(id, $event)"
                                    />

                                    <ThreadEditor
                                        v-if="own && capabilitiesFor(id)"
                                        :model-value="channelDrafts[id].segments"
                                        :capabilities="capabilitiesFor(id)!"
                                        :signature-length="signatureLength(id)"
                                        :label="integrationName(id)"
                                        :errors="channelErrors[id] ?? {}"
                                        @update:model-value="updateSegments(id, $event)"
                                    />
                                    <!-- A channel on the shared text has no editor of its own to
                                         carry the server's message, so it is spelled out here. -->
                                    <ul v-else-if="errorsFor(id).length > 0" class="flex flex-col gap-1">
                                        <li v-for="(message, index) in errorsFor(id)" :key="index" class="text-sm text-danger">{{ message }}</li>
                                    </ul>
                                </template>
                            </ChannelVariations>

                            <div v-else-if="openPanel === 'signature'" class="flex flex-col gap-2 rounded-lg border border-border bg-surface p-4">
                                <div class="flex flex-wrap items-center gap-2">
                                    <label for="post-signature" class="text-xs font-medium text-muted">{{ t('editor.panels.signatureLabel') }}</label>
                                    <select
                                        id="post-signature"
                                        :value="postSignature ?? ''"
                                        class="rounded-xl border border-border-strong bg-surface px-2 py-1.5 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
                                        @change="onPostSignature"
                                    >
                                        <!--
                                            Finding 4: editing an existing group can never
                                            truthfully claim "no signature" — the API has
                                            nowhere to record whether the stored text already
                                            carries one, so a plain "No signature" would invite
                                            the user to append a second, invisible copy.
                                        -->
                                        <option value="">{{ loadedFromServer ? t('editor.signatureUnknown') : t('editor.noSignature') }}</option>
                                        <option v-if="postSignature === 'mixed'" value="mixed" disabled>{{ t('editor.panels.signatureMixed') }}</option>
                                        <option v-for="signature in signatures" :key="signature.id" :value="signature.id">{{ signatureExcerpt(signature) }}</option>
                                    </select>
                                    <!-- A new tab: navigating away would unmount this modal and the unsaved post (Task 1.5). -->
                                    <a href="/settings/signatures" target="_blank" rel="noopener" class="text-xs text-primary underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                                        {{ t('signatures.manage') }}
                                    </a>
                                </div>
                                <p class="text-xs text-muted">{{ t('editor.panels.signatureHint') }}</p>
                                <p v-if="loadedFromServer" class="text-xs text-muted">{{ t('editor.signatureEditHint') }}</p>
                            </div>

                            <!--
                                Not gated on `availableTags.length`: hiding the block on an
                                organization with no tags hid the "New tag" trigger in the one
                                situation where it is the only way forward (Task 1.3).
                            -->
                            <div v-else-if="openPanel === 'tags'" class="flex flex-col gap-2 rounded-lg border border-border bg-surface p-4">
                                <div class="flex items-center gap-2">
                                    <span class="text-sm font-medium text-text">{{ t('editor.tags') }}</span>
                                    <!-- secondary, not primary: color.md §3.1 — the save button owns primary here. -->
                                    <Button variant="secondary" @click="tagManagerOpen = true">{{ t('tags.add') }}</Button>
                                </div>
                                <TagFilter v-model="selectedTags" :tags="availableTags" />
                            </div>

                            <!-- Keyed on `props.groupId`: the comments belong to the group that was opened, even after a 409 re-target. -->
                            <CommentThread v-else-if="openPanel === 'comments' && props.groupId" :group-id="props.groupId" />
                        </div>
                    </div>
                </section>
            </div>

            <aside class="flex min-w-0 flex-col gap-4 lg:sticky lg:top-6">
                <div data-test="editor-publish">
                    <ScheduleControls
                        v-model="publishDate"
                        :integrations="selectedIntegrations"
                        :saving="saving"
                        :disabled="saveDisabled"
                        :timezone="timezone"
                        :notice="scheduleNotice"
                        :repeat="repeat"
                        :preferred-mode="preferences.scheduleMode"
                        @update:repeat="repeat = $event"
                        @mode-chosen="preferences.set('editor.schedule_mode', $event)"
                        @save-draft="requestSave('draft')"
                        @save-schedule="requestSave('schedule')"
                        @save-now="requestSave('now')"
                        @save-queue="requestSave('queue')"
                        @update:queue-hint="queueHint = $event"
                    />
                </div>

                <!--
                    Task 25 review, Finding 3: saving a locked group would create a
                    second, live copy of an already-published post, so the save
                    stops here and asks. It sits right under the button that asked.
                -->
                <Toast v-if="pendingSaveType" variant="muted">
                    <p>{{ t('editor.confirmNewPost') }}</p>
                    <div class="mt-2 flex gap-2">
                        <Button variant="primary" type="button" @click="confirmPendingSave">{{ t('editor.confirmNewPostYes') }}</Button>
                        <Button variant="ghost" type="button" @click="session.cancel">{{ t('ui.cancel') }}</Button>
                    </div>
                </Toast>

                <section data-test="editor-preview" class="flex flex-col gap-3 rounded-lg border border-border bg-surface-2 p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-[13px] font-semibold text-text">{{ t('editor.preview') }}</h2>
                        <!-- Which channel is previewed is state: surface + weight + aria-pressed (color.md §3.1). -->
                        <div v-if="selectedIntegrations.length > 1" data-test="preview-switch" role="group" :aria-label="t('editor.previewSwitch')" class="ml-auto flex flex-wrap gap-1">
                            <button
                                v-for="integration in selectedIntegrations"
                                :key="integration.id"
                                type="button"
                                class="inline-flex items-center gap-1.5 rounded-xl border py-1 pl-1 pr-2 text-xs transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                :class="integration.id === activeChannelId ? 'border-text bg-surface font-semibold text-text' : 'border-border-strong bg-surface text-muted hover:text-text'"
                                :aria-pressed="integration.id === activeChannelId"
                                @click="activeChannelId = integration.id"
                            >
                                <ChannelAvatar :name="integration.name" :picture="integration.picture" :provider-identifier="integration.provider_identifier" size="sm" />
                                <span class="max-w-24 truncate">{{ integration.name }}</span>
                            </button>
                        </div>
                    </div>
                    <p v-if="!previewIntegration" class="text-sm text-muted">{{ t('editor.previewEmpty') }}</p>
                    <template v-else>
                        <PreviewPane
                            :provider-identifier="previewIntegration.provider_identifier"
                            :channel-name="previewIntegration.name"
                            :channel-picture="previewIntegration.picture"
                            :segments="previewSegmentsForActive"
                        />
                        <p class="text-[11px] text-muted">{{ t('preview.approximation') }}</p>
                    </template>
                </section>
            </aside>
        </div>

        <ShareLinkModal :open="shareOpen" :group-id="groupId" :share-token="shareToken" @close="shareOpen = false" @changed="shareToken = $event" />

        <TagManager :open="tagManagerOpen" @close="tagManagerOpen = false" @changed="fetchTags" @created="onTagCreated" />
    </div>
</template>
