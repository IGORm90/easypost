<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Modal from '../ui/Modal.vue';
import Toast from '../ui/Toast.vue';
import Button from '../ui/Button.vue';
import TagFilter from '../calendar/TagFilter.vue';
import TagManager from '../tags/TagManager.vue';
import ChannelPicker from './ChannelPicker.vue';
import ChannelTab from './ChannelTab.vue';
import ThreadEditor from './ThreadEditor.vue';
import EmojiPicker from './EmojiPicker.vue';
import { useCaretInsertion } from '../../composables/useCaretInsertion';
import ScheduleControls from './ScheduleControls.vue';
import PostSettingsFields from './PostSettingsFields.vue';
import PreviewPane from '../previews/PreviewPane.vue';
import ShareLinkModal from '../posts/ShareLinkModal.vue';
import CommentThread from '../posts/CommentThread.vue';
import { useIntegrationsStore, type ProviderCapabilities, type ProviderPostSettingField } from '../../stores/integrations';
import { useAuthStore } from '../../stores/auth';
import { api } from '../../api/client';
import type { CalendarTag } from '../../stores/posts';
import { SIGNATURE_SEPARATOR, useEditorSession, type SaveOutcome } from '../../composables/useEditorSession';
import type { SaveType, SetDto, SignatureDto } from './types';

/**
 * The post composer (Task 25): pick channels (individually or via a
 * Set), write shared text, vary it per channel on that channel's own
 * tab, thread within a channel, and save as draft / scheduled / now.
 *
 * `groupId === null` composes a brand-new group (`POST /api/posts`);
 * a non-null id loads and edits an existing one (`PUT
 * /api/posts/{group}`) — the exact seam `Calendar/Index.vue`'s
 * `onEdit()` was left for.
 *
 * Task 26 fills the preview seam: `PreviewPane` (below) renders the
 * active channel's draft — signature included, since that is what
 * actually publishes, see `activePreviewSegments` — through
 * `resolvePreview()`'s registry, never by branching on
 * `provider_identifier` itself here.
 *
 * Task 29 fills the media seam: `ThreadEditor.vue` opens
 * `MediaPicker.vue` per segment, populating that segment's own
 * `media_ids` — this component only hydrates `useMediaStore()` from an
 * existing group's already-attached media (see `loadGroup()`) so those
 * thumbnails/selection resolve without a picker fetch. Nothing here
 * builds the publish job (Task 30).
 */
const props = defineProps<{ open: boolean; groupId: string | null }>();
const emit = defineEmits<{ close: []; saved: [] }>();

const { t } = useI18n();
const integrations = useIntegrationsStore();
const auth = useAuthStore();

// Same source CalendarGrid.vue's `timeZone` option and Channels'
// TimeSlotEditor.vue already use — see zonedDateTime.ts's docblock for
// why ScheduleControls must convert against this and never the
// browser's own OS timezone.
const timezone = computed(() => auth.user?.timezone ?? 'UTC');

// Catalogs: fetched and displayed here, with no rules to protect, so they
// stay out of the session. `signatures` is handed to it because the
// payload and the preview append the chosen one.
const sets = ref<SetDto[]>([]);
const signatures = ref<SignatureDto[]>([]);
const availableTags = ref<CalendarTag[]>([]);

const shareOpen = ref(false);

/**
 * The tag manager opens on top of this modal. Modal.vue keeps a stack of
 * open modals so Escape only reaches the topmost — the same mechanism
 * ShareLinkModal below already relies on.
 */
const tagManagerOpen = ref(false);

/**
 * Everything about the post being composed — drafts, live sync, loading
 * an existing group, and the save/lock/confirm state machine — lives in
 * the session. This component binds inputs to it and renders it.
 */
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
    commonContent,
    selectedTags,
    publishDate,
    repeat,
    shareToken,
    loadedFromServer,
    pendingSaveType,
    locked,
    isEditing,
    setChannels,
    setCommonContent,
    updateSegments,
    setSettings,
    signatureFor,
    previewSegments,
} = session;

/**
 * A tag created from here is almost always meant for the post being
 * written, so it goes straight into the selection rather than leaving
 * the user to hunt for it in the list they just added to.
 */
function onTagCreated(tag: CalendarTag): void {
    if (!selectedTags.value.includes(tag.id)) {
        selectedTags.value = [...selectedTags.value, tag.id];
    }
}

/**
 * Task 1.1's share link, keyed off `props.groupId` rather than the
 * session's `isEditing`: a group that loaded already published stops
 * being "edited" — and a published post is exactly the one people most
 * want to share.
 */
const canShare = computed(() => props.groupId !== null && loadedFromServer.value);

function providerCapabilities(identifier: string): ProviderCapabilities | undefined {
    return integrations.providers.find((provider) => provider.identifier === identifier)?.capabilities;
}

function integrationById(id: string) {
    return integrations.list.find((integration) => integration.id === id);
}

function integrationName(id: string): string {
    return integrationById(id)?.name ?? id;
}

function providerNameFor(id: string): string {
    const identifier = integrationById(id)?.provider_identifier;
    return integrations.providers.find((provider) => provider.identifier === identifier)?.name ?? identifier ?? '';
}

const selectedIntegrations = computed(() =>
    selectedChannelIds.value.map((id) => integrationById(id)).filter((integration): integration is NonNullable<typeof integration> => Boolean(integration)),
);

const activeIntegration = computed(() => (activeChannelId.value ? integrationById(activeChannelId.value) : undefined));
const activeCapabilities = computed(() => (activeIntegration.value ? providerCapabilities(activeIntegration.value.provider_identifier) : undefined));
const activeDraft = computed(() => (activeChannelId.value ? channelDrafts[activeChannelId.value] : undefined));

/**
 * The per-post fields this channel's provider declares (Block 5.0.6) —
 * read off the provider's own declaration, never off its identifier. A
 * provider that needs nothing per post declares an empty list, and the
 * form does not render at all.
 */
const activePostSettings = computed<ProviderPostSettingField[]>(() => {
    const identifier = activeIntegration.value?.provider_identifier;
    const provider = identifier ? integrations.providers.find((p) => p.identifier === identifier) : undefined;

    return provider?.post_settings ?? [];
});

function signatureLength(channelId: string): number {
    const signature = signatureFor(channelId);
    return signature ? [...SIGNATURE_SEPARATOR, ...signature.content].length : 0;
}

/**
 * The active channel's thread as it will actually be PUBLISHED, for
 * `PreviewPane` (Task 26): the session's own `previewSegments()`, so the
 * preview and the payload can never disagree about the signature.
 */
const activePreviewSegments = computed(() =>
    activeChannelId.value ? previewSegments(activeChannelId.value).map((segment) => ({ content: segment.content })) : [],
);

/**
 * Drives the "!" tab badge: a channel is in error if the server already
 * rejected it, or if the client can already tell it would be rejected
 * (over the channel's own `maxCharacters` incl. its signature, a thread
 * on a network without `supportsThreads`, or past `maxThreadLength`) —
 * all sourced from that channel's own `ProviderCapabilities`, never a
 * shared constant.
 */
function channelHasError(id: string): boolean {
    if (Object.keys(channelErrors[id] ?? {}).length > 0) {
        return true;
    }

    const draft = channelDrafts[id];
    const integration = integrationById(id);
    const capabilities = integration ? providerCapabilities(integration.provider_identifier) : undefined;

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

    return draft.segments.some((segment, index, all) => {
        const count = [...segment.content].length + (index === all.length - 1 ? extra : 0);
        return count > capabilities.maxCharacters;
    });
}

/**
 * The shared field gets the emoji picker but deliberately NO format
 * toolbar (Block 3). One body is mirrored into several channels whose
 * `supportedMarks` differ, so a bold typed here would be bold on one
 * channel and a pair of asterisks on the next — formatting belongs on
 * the per-channel tabs, where the target is unambiguous. Emoji are just
 * characters and behave the same everywhere, so they belong here.
 */
const commonField = ref<HTMLTextAreaElement | null>(null);

const { insertAtCaret: insertIntoCommon } = useCaretInsertion(
    commonField,
    () => commonContent.value,
    (value) => setCommonContent(value),
);

async function fetchSets(): Promise<void> {
    const { data } = await api.get<SetDto[]>('/sets');
    sets.value = data;
}

/**
 * Task 1.4. ChannelPicker collects the name only — it stays store-less
 * and HTTP-less — so the request lives here, next to the `sets` list it
 * feeds. The created set is appended rather than triggering a refetch:
 * `POST /api/sets` returns the same SetResource shape `GET /api/sets`
 * does, and a round trip would only be a second chance to fail.
 */
async function saveSet(name: string): Promise<void> {
    try {
        const { data } = await api.post<SetDto>('/sets', {
            name,
            integration_ids: selectedChannelIds.value,
        });

        sets.value = [...sets.value, data];
    } catch {
        // One line in the modal's existing error block rather than a
        // field-level message: the picker's form is already closed by
        // the time this resolves, and the only field it had — the name —
        // was non-empty or the submit button would not have fired.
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

async function init(): Promise<void> {
    shareOpen.value = false;

    await session.open(() => Promise.all([integrations.fetch(), integrations.fetchProviders(), fetchSets(), fetchSignatures(), fetchTags()]));
}

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            void init();
        }
    },
    { immediate: true },
);

// Saving is only ever blocked by "nothing to save" — a locked group no
// longer disables it (Finding 2): the save actions stay live so the
// composed text can still reach the server, just as a new group.
const saveDisabled = computed(() => selectedChannelIds.value.length === 0);

const scheduleNotice = computed(() => (locked.value ? t('editor.lockedRetry') : null));

/** `saved` is the only outcome that ends the session; every other one is already on screen via the session's state. */
function onOutcome(outcome: SaveOutcome): void {
    if (outcome === 'saved') {
        emit('saved');
        emit('close');
    }
}

async function requestSave(type: SaveType): Promise<void> {
    onOutcome(await session.save(type));
}

async function confirmPendingSave(): Promise<void> {
    onOutcome(await session.confirm());
}

// Keyed off the session's `isEditing`, not `props.groupId`: after a 409
// re-target (or a group that loaded already published) the next save
// creates a NEW group, so the header must stop claiming this is still
// "editing" the original the moment that becomes true. Task 25 review,
// round 2 cosmetic finding. Deliberately a DIFFERENT flag from
// `loadedFromServer` (used by the signature selector) — see the session.
const modalTitle = computed(() => (isEditing.value ? t('editor.titleEdit') : t('editor.titleNew')));

</script>

<template>
    <Modal :open="open" :title="modalTitle" :ignore-backdrop-click="true" size="page" @close="emit('close')">
        <template v-if="canShare" #actions>
            <Button variant="secondary" @click="shareOpen = true">{{ t('calendar.share.menuItem') }}</Button>
        </template>

        <div v-if="loading" class="flex-1 py-16 text-center text-sm text-muted">{{ t('ui.loading') }}</div>

        <!--
            «Кобальт» composer: three columns — channels | text | preview —
            over a footer that holds the schedule and the save actions. Each
            column scrolls on its own (`min-h-0` lets the grid row shrink to
            the page instead of growing past it); below `lg` the columns
            stack and the whole body scrolls as one.
        -->
        <div v-else class="flex min-h-0 flex-1 flex-col">
            <div class="grid min-h-0 flex-1 grid-cols-1 overflow-y-auto lg:grid-cols-[264px_minmax(0,1fr)_minmax(320px,400px)] lg:overflow-hidden">
                <aside data-test="editor-channels" class="flex flex-col gap-3 border-b border-border bg-surface p-5 lg:overflow-y-auto lg:border-b-0 lg:border-r">
                    <ChannelPicker
                        :model-value="selectedChannelIds"
                        :integrations="integrations.list"
                        :providers="integrations.providers"
                        :sets="sets"
                        @update:model-value="setChannels"
                        @save-set="saveSet"
                    />
                </aside>

                <section data-test="editor-text" class="flex min-w-0 flex-col gap-4 bg-bg p-6 lg:overflow-y-auto">
                    <!-- variant="muted", not "warning" (color.md §3.8, final review
                         Important 9): this screen renders accent-tinted channel
                         avatars, and --warning here would be the third unrelated
                         meaning that colour carried on one screen. It is reserved
                         for the plan-limit toast. -->
                    <Toast v-if="locked" variant="muted">{{ t('editor.locked') }}</Toast>
                    <Toast v-if="networkError" variant="danger" @dismiss="networkError = false">{{ t('editor.networkError') }}</Toast>
                    <Toast v-if="generalErrors.length" variant="danger" @dismiss="generalErrors = []">
                        <p v-for="(message, index) in generalErrors" :key="index">{{ message }}</p>
                    </Toast>


                    <!-- «Кобальт»: the shared text is a card — a toolbar row on top,
                         a borderless writing area under it. -->
                    <div v-if="selectedChannelIds.length > 0" class="rounded-lg border border-border-strong bg-surface focus-within:ring-2 focus-within:ring-primary">
                        <div class="flex flex-wrap items-center gap-2 border-b border-border px-3 py-1.5">
                            <label for="common-content" class="text-[13px] font-medium text-text">{{ t('editor.commonContent') }}</label>
                            <div class="ml-auto flex items-center gap-1">
                                <EmojiPicker @select="insertIntoCommon" />
                                <span class="font-mono text-xs text-muted">{{ commonContent.length }}</span>
                            </div>
                        </div>
                        <textarea
                            id="common-content"
                            ref="commonField"
                            :value="commonContent"
                            :placeholder="t('editor.commonContentPlaceholder')"
                            rows="6"
                            class="block w-full resize-y rounded-b-lg border-0 bg-surface px-4 py-3 text-[15px] leading-relaxed text-text placeholder:text-muted focus:outline-none focus:ring-0"
                            @input="setCommonContent(($event.target as HTMLTextAreaElement).value)"
                        />
                    </div>

                    <div v-if="selectedChannelIds.length > 0" class="flex flex-col gap-3">
                        <div class="flex flex-wrap self-start overflow-hidden rounded-xl border border-border-strong bg-surface" role="group" :aria-label="t('editor.picker.channels')">
                            <ChannelTab
                                v-for="id in selectedChannelIds"
                                :key="id"
                                :name="integrationName(id)"
                                :provider-name="providerNameFor(id)"
                                :active="id === activeChannelId"
                                :has-error="channelHasError(id)"
                                @click="activeChannelId = id"
                            />
                        </div>

                        <div v-if="activeChannelId && activeDraft && activeCapabilities" class="flex flex-col gap-3 rounded-lg border border-border bg-surface p-4">
                            <div class="flex flex-wrap items-center gap-2">
                                <label for="channel-signature" class="text-xs font-medium text-muted">{{ t('editor.signature') }}</label>
                                <select
                                    id="channel-signature"
                                    v-model="activeDraft.signatureId"
                                    class="rounded-xl border border-border-strong bg-surface px-2 py-1.5 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
                                >
                                    <!--
                                        Finding 4: editing an existing group can never
                                        truthfully claim "no signature" — the API has
                                        nowhere to record whether the stored text
                                        already carries one (see loadGroup()'s
                                        docblock), so a plain "No signature" default
                                        reads as "none was applied", inviting the user
                                        to "correct" it and append a second, invisible
                                        copy. The relabelled option makes picking one
                                        here a deliberate, informed act instead.
                                    -->
                                    <option :value="null">{{ loadedFromServer ? t('editor.signatureUnknown') : t('editor.noSignature') }}</option>
                                    <option v-for="signature in signatures" :key="signature.id" :value="signature.id">
                                        {{ signature.content.slice(0, 40) }}
                                    </option>
                                </select>
                                <!--
                                    Task 1.5: a new tab, not a router-link. The
                                    signatures screen is a page rather than a
                                    stacked modal (unlike TagManager), so
                                    navigating to it from inside the editor would
                                    unmount this modal and take the unsaved draft
                                    with it. Opening it alongside costs the user
                                    nothing and loses nothing.
                                -->
                                <a
                                    href="/settings/signatures"
                                    target="_blank"
                                    rel="noopener"
                                    class="text-xs text-primary underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                >
                                    {{ t('signatures.manage') }}
                                </a>
                            </div>
                            <p v-if="loadedFromServer" class="text-xs text-muted">{{ t('editor.signatureEditHint') }}</p>

                            <PostSettingsFields
                                v-if="activePostSettings.length > 0"
                                :fields="activePostSettings"
                                :integration-id="activeChannelId"
                                :model-value="activeDraft.settings"
                                @update:model-value="setSettings(activeChannelId as string, $event)"
                            />

                            <ThreadEditor
                                :model-value="activeDraft.segments"
                                :capabilities="activeCapabilities"
                                :signature-length="signatureLength(activeChannelId)"
                                :label="integrationName(activeChannelId)"
                                :errors="channelErrors[activeChannelId] ?? {}"
                                @update:model-value="updateSegments(activeChannelId as string, $event)"
                            />

                        </div>
                    </div>

                    <!--
                        Deliberately not gated on `availableTags.length`: the block
                        used to disappear entirely when the organization had no
                        tags, which hid the "New tag" trigger in the one situation
                        where it is the only way forward.
                    -->
                    <div class="flex flex-col gap-1">
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-medium text-text">{{ t('editor.tags') }}</span>
                            <!-- secondary, not primary: color.md §3.1 — the save button owns primary here. -->
                            <Button variant="secondary" @click="tagManagerOpen = true">{{ t('tags.add') }}</Button>
                        </div>
                        <TagFilter v-model="selectedTags" :tags="availableTags" />
                    </div>


                    <!--
                        Task 1.6: keyed on `props.groupId`, not `effectiveGroupId`
                        — the latter is nulled when a 409 or a published lock
                        forces the editor into "this will be a new post" mode,
                        and the comments still belong to the group that was
                        opened. A brand-new post has no group to comment on at
                        all, so the thread is simply absent. Same reasoning as
                        `canShare` above.
                    -->
                    <CommentThread v-if="props.groupId" :group-id="props.groupId" />

                    <!--
                        Task 25 review, Finding 3: saving while the session is `locked`
                        true would silently create a second, live copy of an
                        already-published post. requestSave() routes here
                        instead of saving directly whenever that's the case —
                        the primary action stops being one click away from a
                        duplicate publish.
                    -->
                    <Toast v-if="pendingSaveType" variant="muted">
                        <p>{{ t('editor.confirmNewPost') }}</p>
                        <div class="mt-2 flex gap-2">
                            <!--
                                No :loading="saving" here (Task 25 review, round
                                3, trivia 1): confirmPendingSave() sets
                                pendingSaveType to null before executeSave() ever
                                sets saving=true, so this Toast — and this button
                                with it — always unmounts before `saving` could
                                become true. The prop was dead code implying a
                                loading state that can never actually render.
                            -->
                            <Button variant="primary" type="button" @click="confirmPendingSave">
                                {{ t('editor.confirmNewPostYes') }}
                            </Button>
                            <Button variant="ghost" type="button" @click="session.cancel">{{ t('ui.cancel') }}</Button>
                        </div>
                    </Toast>

                    <!--
                        Deliberately NOT "Cancel" (Task 25 review, round 3,
                        trivia 2): with the confirmation Toast above, two
                        simultaneously visible buttons both saying "Cancel" would
                        carry different, easy-to-confuse consequences — one
                        dismisses the confirmation (composition intact), this one
                        closes the whole modal and discards everything typed.
                        The label itself must carry that difference, not just
                        position on screen.
                    -->
                </section>

                <aside data-test="editor-preview" class="flex flex-col gap-3 border-t border-border bg-surface-2 p-5 lg:overflow-y-auto lg:border-l lg:border-t-0">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-muted">
                        {{ t('editor.preview') }}<template v-if="activeChannelId"> · {{ integrationName(activeChannelId) }}</template>
                    </h3>
                    <p v-if="!activeChannelId || !activeDraft" class="text-sm text-muted">{{ t('editor.previewEmpty') }}</p>
                    <template v-else>
                        <PreviewPane
                            :provider-identifier="activeIntegration?.provider_identifier ?? ''"
                            :channel-name="integrationName(activeChannelId)"
                            :channel-picture="activeIntegration?.picture ?? null"
                            :segments="activePreviewSegments"
                        />
                    </template>
                </aside>
            </div>

            <footer data-test="editor-footer" class="flex shrink-0 flex-wrap items-end gap-3 border-t border-border bg-surface px-6 py-3">
                <ScheduleControls
                    v-model="publishDate"
                    :integrations="selectedIntegrations"
                    :saving="saving"
                    :disabled="saveDisabled"
                    :timezone="timezone"
                    :notice="scheduleNotice"
                    :repeat="repeat"
                    @update:repeat="repeat = $event"
                    @save-draft="requestSave('draft')"
                    @save-schedule="requestSave('schedule')"
                    @save-now="requestSave('now')"
                />
                <Button variant="ghost" type="button" class="order-first" @click="emit('close')">{{ t('editor.closeWithoutSaving') }}</Button>
            </footer>
        </div>
        <ShareLinkModal
            :open="shareOpen"
            :group-id="groupId"
            :share-token="shareToken"
            @close="shareOpen = false"
            @changed="shareToken = $event"
        />

        <TagManager
            :open="tagManagerOpen"
            @close="tagManagerOpen = false"
            @changed="fetchTags"
            @created="onTagCreated"
        />
    </Modal>
</template>
