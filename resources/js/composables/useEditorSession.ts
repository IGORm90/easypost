import { computed, reactive, ref, type Ref } from 'vue';
import { isAxiosError } from 'axios';
import { api } from '../api/client';
import { useMediaStore } from '../stores/media';
import type { ChannelDraft, PostGroupApi, PostSegment, RepeatRule, SaveType, SignatureDto } from '../components/editor/types';

/**
 * What a save attempt came to. The composable never emits or closes
 * anything itself — the modal decides what each outcome means on screen.
 *
 * - `saved`            the server accepted it.
 * - `needs-confirm`    the group is locked; nothing was sent, `pendingSaveType` is set.
 * - `locked`           this very attempt hit a 409; the next save will ask first.
 * - `invalid`          a 422; `channelErrors` / `generalErrors` say where.
 * - `failed`           anything else (network, 5xx); `networkError` is set.
 * - `nothing-to-save`  no channel selected, or `confirm()` with nothing pending.
 */
/** The part of the save response this session reads. */
interface SavedGroupApi {
    publish_date?: string | null;
    queued_slot?: string | null;
}

export type SaveOutcome = 'saved' | 'needs-confirm' | 'locked' | 'invalid' | 'failed' | 'nothing-to-save';

export const SIGNATURE_SEPARATOR = '\n\n';

const SEGMENT_ERROR_PATH = /^posts\.(\d+)\.value\.(\d+)(?:\.(content|media_ids))?$/;

function emptySegment(): PostSegment {
    return { content: '', media_ids: [] };
}

/** A deep copy: a channel's thread must never share arrays with the shared thread or with another channel. */
function copySegments(segments: PostSegment[]): PostSegment[] {
    return segments.map((segment) => ({ content: segment.content, media_ids: [...segment.media_ids] }));
}

function sameSegments(a: PostSegment[], b: PostSegment[]): boolean {
    return (
        a.length === b.length &&
        a.every((segment, index) => segment.content === b[index].content && segment.media_ids.join('\u0000') === b[index].media_ids.join('\u0000'))
    );
}

/**
 * One post being composed, from open to save: the draft model, the
 * live sync of the shared text into per-channel drafts, loading an
 * existing group, and the save state machine around "this group may
 * already be published".
 *
 * Why it is one module and not three: `buildPayload`, `loadGroup` and the
 * lock flags all read and write the same state, and the worst failure
 * this product can produce is publishing a customer's post twice. The
 * rule that prevents it — a locked group is never re-saved without an
 * explicit confirmation, and that save is a CREATE, never a retry of
 * the locked PUT — lives here, behind `save()`/`confirm()`, where the
 * modal cannot reach `effectiveGroupId` to bypass it.
 *
 * Catalogs (sets, tags, the signatures list, integrations) are not part
 * of the session: the modal fetches them and passes them in / hands the
 * fetch to `open()` as `prefetch`.
 */
export function useEditorSession(options: { groupId: () => string | null; signatures: Ref<SignatureDto[]> }) {
    const media = useMediaStore();

    const loading = ref(false);
    const saving = ref(false);
    const networkError = ref(false);
    const generalErrors = ref<string[]>([]);
    const channelErrors = reactive<Record<string, Record<number, string[]>>>({});

    const selectedChannelIds = ref<string[]>([]);
    const channelDrafts = reactive<Record<string, ChannelDraft>>({});
    const activeChannelId = ref<string | null>(null);
    /**
     * The shared thread every channel follows until it is detached: text,
     * media and replies alike. It used to be text only, with media and
     * replies living on each channel's tab — which meant attaching one
     * picture to three channels took three trips to three tabs.
     */
    const commonSegments = ref<PostSegment[]>([emptySegment()]);
    /** The shared thread's first message — what the composer's main field shows. */
    const commonContent = computed(() => commonSegments.value[0]?.content ?? '');
    const selectedTags = ref<string[]>([]);
    const publishDate = ref<string | null>(null);
    // `unit: null` is "does not repeat" — the same single flag the API uses.
    const repeat = ref<RepeatRule>({ unit: null, interval: 1, until: null });
    const shareToken = ref<string | null>(null);

    /**
     * True once this group is known to be un-editable via PUT: it loaded
     * already published, or a save got a 409 (it published while the
     * editor was open). The composed model is NOT cleared and saving is
     * NOT disabled — `effectiveGroupId` is reset to null so the next save
     * re-targets `POST /api/posts`, which is what actually gets the
     * user's work to the server. Task 25 review, Finding 2.
     */
    const groupLocked = ref(false);
    /** `null` composes via POST; an id composes via PUT. Private on purpose: see the module docblock. */
    const effectiveGroupId = ref<string | null>(null);
    /** The save type awaiting an explicit "yes, create a second post"; set only while locked. */
    const pendingSaveType = ref<SaveType | null>(null);
    /**
     * True once content was populated from the server. A separate flag
     * from `effectiveGroupId` on purpose (Task 25 review, round 3): the
     * signature warning is about the PROVENANCE of the text — it may
     * already carry a baked-in signature — not about which HTTP verb the
     * next save uses. A 409 re-target nulls `effectiveGroupId` but leaves
     * the text, and therefore this flag, unchanged.
     */
    const loadedFromServer = ref(false);
    /** The loaded group's own state, so the page can tell a settled group from one still on its way. */
    const groupState = ref<string | null>(null);
    /** How many of the loaded group's channels have fully released, out of how many it has. */
    const releasedChannels = ref({ released: 0, total: 0 });

    /**
     * What the server answered to the last successful save: the stored time,
     * and — for a `queue` save — the slot it picked, before jitter. The editor
     * uses `queuedSlot` to say whether the post landed on the slot the user
     * was shown or on a later one.
     */
    const lastSaved = ref<{ publishDate: string | null; queuedSlot: string | null } | null>(null);

    /** Whether the header should say "edit": keyed off the verb the next save will use, not the prop. */
    const isEditing = computed(() => effectiveGroupId.value !== null);

    function clearErrors(): void {
        generalErrors.value = [];
        for (const key of Object.keys(channelErrors)) {
            delete channelErrors[key];
        }
    }

    function newDraft(): ChannelDraft {
        return { segments: copySegments(commonSegments.value), signatureId: null, settings: {}, dirty: false };
    }

    /** Copies every channel still in sync over from the shared thread. */
    function mirrorCommon(): void {
        for (const id of selectedChannelIds.value) {
            const draft = channelDrafts[id];
            if (draft && !draft.dirty) {
                draft.segments = copySegments(commonSegments.value);
            }
        }
    }

    /**
     * Sets the selected channels and brings the drafts in line: a new
     * channel starts as a mirror of the shared text, a deselected one
     * loses its draft, and the active channel falls back to the first.
     */
    function setChannels(ids: string[]): void {
        selectedChannelIds.value = ids;

        for (const id of ids) {
            channelDrafts[id] ??= newDraft();
        }

        for (const id of Object.keys(channelDrafts)) {
            if (!ids.includes(id)) {
                delete channelDrafts[id];
            }
        }

        if (!activeChannelId.value || !ids.includes(activeChannelId.value)) {
            activeChannelId.value = ids[0] ?? null;
        }
    }

    /** Replaces the shared thread and mirrors it into every channel still in sync. */
    function setCommonSegments(segments: PostSegment[]): void {
        commonSegments.value = segments.length > 0 ? copySegments(segments) : [emptySegment()];
        mirrorCommon();
    }

    /** Typing in the main field: only the shared thread's first message changes. */
    function setCommonContent(value: string): void {
        const [first, ...rest] = commonSegments.value;
        setCommonSegments([{ content: value, media_ids: first?.media_ids ?? [] }, ...rest]);
    }

    /**
     * Any edit of a channel's own copy — text, media or a reply — makes it
     * that channel's own version. This reverses Task 29's finding 5 ("a
     * media-only change must not freeze sync") on purpose: the shared
     * thread now carries media too, so a channel still in sync gets its
     * media overwritten by the next shared edit, and an attachment made
     * on the channel alone would silently vanish. The channel's editor is
     * only offered after `detach()` anyway; this is the backstop.
     */
    function updateSegments(channelId: string, segments: ChannelDraft['segments']): void {
        const draft = channelDrafts[channelId];
        if (!draft) {
            return;
        }

        draft.dirty = true;
        draft.segments = segments;
    }

    /** Gives a channel its own version, starting from what it shows right now. */
    function detach(channelId: string): void {
        const draft = channelDrafts[channelId];
        if (draft) {
            draft.dirty = true;
        }
    }

    /** Throws a channel's own version away; it follows the shared thread again. */
    function reattach(channelId: string): void {
        const draft = channelDrafts[channelId];
        if (draft) {
            draft.dirty = false;
            draft.segments = copySegments(commonSegments.value);
        }
    }

    /** The "Signature" setting of the whole post: the same signature on every selected channel. */
    function setSignatureForAll(signatureId: string | null): void {
        for (const id of selectedChannelIds.value) {
            const draft = channelDrafts[id];
            if (draft) {
                draft.signatureId = signatureId;
            }
        }
    }

    /**
     * Replaces a channel's per-post settings wholesale rather than merging
     * key by key: the settings form already carries through keys it does
     * not own, so merging again would resurrect a value the customer just
     * cleared.
     */
    function setSettings(channelId: string, settings: Record<string, unknown>): void {
        const draft = channelDrafts[channelId];

        if (draft) {
            draft.settings = settings;
        }
    }

    function signatureFor(channelId: string): SignatureDto | undefined {
        const signatureId = channelDrafts[channelId]?.signatureId;

        return signatureId ? options.signatures.value.find((signature) => signature.id === signatureId) : undefined;
    }

    /** A channel's thread as it will actually be PUBLISHED: the signature goes on the last segment only. */
    function previewSegments(channelId: string): Array<{ content: string; media_ids: string[] }> {
        const draft = channelDrafts[channelId];
        if (!draft) {
            return [];
        }

        const signature = signatureFor(channelId);

        return draft.segments.map((segment, index, all) => ({
            content: signature && index === all.length - 1 ? `${segment.content}${SIGNATURE_SEPARATOR}${signature.content}` : segment.content,
            media_ids: segment.media_ids,
        }));
    }

    /**
     * Clears the whole composed model, unconditionally on every open —
     * otherwise `commonContent` (and any undirtied channel's root
     * segment) survived a save/close and seeded the NEXT group with a
     * different post's text. Task 25 review, Finding 1.
     */
    function reset(): void {
        selectedChannelIds.value = [];
        for (const key of Object.keys(channelDrafts)) {
            delete channelDrafts[key];
        }
        activeChannelId.value = null;
        commonSegments.value = [emptySegment()];
        selectedTags.value = [];
        publishDate.value = null;
        repeat.value = { unit: null, interval: 1, until: null };
        groupLocked.value = false;
        pendingSaveType.value = null;
        loadedFromServer.value = false;
        groupState.value = null;
        releasedChannels.value = { released: 0, total: 0 };
        shareToken.value = null;
    }

    /**
     * Loads an existing group. The first channel's thread becomes the
     * shared thread; every channel whose saved thread is identical stays
     * in sync with it, and any other comes back detached. Either way no
     * saved text can be overwritten by the shared field — a channel only
     * follows it when it already says exactly the same. `signatureId`
     * always starts unset — the API cannot say which signature produced
     * the stored text, so one is never guessed at or doubled.
     */
    async function loadGroup(id: string): Promise<void> {
        const { data } = await api.get<PostGroupApi>(`/posts/${id}`);

        loadedFromServer.value = true;
        groupState.value = data.state;
        releasedChannels.value = {
            // A channel counts once every segment of its thread is out.
            released: data.posts.filter((chain) => chain.value.every((segment) => segment.published_at !== null)).length,
            total: data.posts.length,
        };
        shareToken.value = data.share_token;
        selectedTags.value = [...data.tags];
        publishDate.value = data.publish_date;
        repeat.value = {
            unit: data.repeat_unit,
            interval: data.repeat_interval ?? 1,
            until: data.repeat_until,
        };

        const alreadyPublished = data.state === 'PUBLISHED' || data.posts.some((post) => post.value.some((segment) => segment.published_at !== null));
        if (alreadyPublished) {
            // Skip straight to "save = create a new group" rather than
            // waiting for PUT to 409 — same end state, no wasted round trip.
            groupLocked.value = true;
            effectiveGroupId.value = null;
        }

        selectedChannelIds.value = data.posts.map((post) => post.integration_id);

        // Seeds the media store so thumbnails and the picker's "already
        // selected" highlighting resolve without fetching a page first.
        media.hydrate(data.posts.flatMap((post) => post.value.flatMap((segment) => segment.media ?? [])));

        const threads = data.posts.map((post) => post.value.map((segment) => ({ content: segment.content, media_ids: segment.media_ids ?? [] })));
        commonSegments.value = threads[0] ? copySegments(threads[0]) : [emptySegment()];

        data.posts.forEach((post, index) => {
            channelDrafts[post.integration_id] = {
                segments: threads[index],
                signatureId: null,
                settings: post.settings ?? {},
                dirty: !sameSegments(threads[index], commonSegments.value),
            };
        });

        activeChannelId.value = selectedChannelIds.value[0] ?? null;
    }

    /**
     * Starts a session for `options.groupId()`. `prefetch` is the modal's
     * catalog fetches; a failure there and a failure loading the group
     * both surface as the one `networkError`.
     */
    async function open(prefetch: () => Promise<unknown>): Promise<void> {
        loading.value = true;
        networkError.value = false;
        clearErrors();

        reset();
        const groupId = options.groupId();
        effectiveGroupId.value = groupId;

        try {
            await prefetch();

            if (groupId) {
                await loadGroup(groupId);
            }
        } catch {
            networkError.value = true;
        } finally {
            loading.value = false;
        }
    }

    function buildPayload(type: SaveType): Record<string, unknown> {
        return {
            type,
            // `queue`: the server picks the time, and refuses a client-sent one.
            publish_date: type === 'now' || type === 'queue' ? null : publishDate.value,
            // Sent on every save, nulls included: PUT is a full replace, so
            // omitting them would read as "leave the rule alone" — and
            // clearing the unit is exactly how a user stops a series.
            repeat_unit: repeat.value.unit,
            repeat_interval: repeat.value.unit ? repeat.value.interval : null,
            repeat_until: repeat.value.unit ? repeat.value.until : null,
            tags: selectedTags.value,
            // A selected id with no draft is skipped rather than dereferenced.
            posts: selectedChannelIds.value
                .filter((id) => Boolean(channelDrafts[id]))
                .map((id) => ({
                    integration_id: id,
                    settings: channelDrafts[id].settings,
                    value: previewSegments(id),
                })),
        };
    }

    /**
     * Maps the API's `errors` (paths like `posts.0.value.0.content`) back
     * onto the channel/segment they came from, by `selectedChannelIds`'s
     * order — the order `buildPayload()` sent `posts[]` in. Anything that
     * does not fit goes to `generalErrors` rather than being dropped.
     */
    function applyServerErrors(errors: Record<string, string[]>): void {
        for (const [path, messages] of Object.entries(errors)) {
            const match = path.match(SEGMENT_ERROR_PATH);

            if (match) {
                const channelId = selectedChannelIds.value[Number(match[1])];
                const segmentIndex = Number(match[2]);

                if (channelId) {
                    channelErrors[channelId] ??= {};
                    channelErrors[channelId][segmentIndex] = [...(channelErrors[channelId][segmentIndex] ?? []), ...messages];
                    continue;
                }
            }

            generalErrors.value.push(...messages);
        }
    }

    async function execute(type: SaveType): Promise<SaveOutcome> {
        saving.value = true;
        networkError.value = false;
        clearErrors();

        const payload = buildPayload(type);

        try {
            const { data } = effectiveGroupId.value
                ? await api.put<SavedGroupApi>(`/posts/${effectiveGroupId.value}`, payload)
                : await api.post<SavedGroupApi>('/posts', payload);

            lastSaved.value = { publishDate: data?.publish_date ?? null, queuedSlot: data?.queued_slot ?? null };

            return 'saved';
        } catch (error) {
            if (isAxiosError(error)) {
                if (error.response?.status === 409) {
                    // It published (or started publishing) while the editor
                    // was open. Nothing above mutates a draft, so the text is
                    // intact; the NEXT save goes through the confirmation gate.
                    groupLocked.value = true;
                    effectiveGroupId.value = null;

                    return 'locked';
                }

                if (error.response?.status === 422) {
                    applyServerErrors(error.response.data?.errors ?? {});

                    return 'invalid';
                }
            }

            networkError.value = true;

            return 'failed';
        } finally {
            saving.value = false;
        }
    }

    /** Saves, or — for a locked group — records the request and waits for `confirm()`. */
    async function save(type: SaveType): Promise<SaveOutcome> {
        if (selectedChannelIds.value.length === 0) {
            return 'nothing-to-save';
        }

        if (groupLocked.value) {
            pendingSaveType.value = type;

            return 'needs-confirm';
        }

        return execute(type);
    }

    async function confirm(): Promise<SaveOutcome> {
        const type = pendingSaveType.value;
        if (!type) {
            return 'nothing-to-save';
        }

        pendingSaveType.value = null;

        return execute(type);
    }

    function cancel(): void {
        pendingSaveType.value = null;
    }

    return {
        // state
        loading,
        saving,
        networkError,
        generalErrors,
        channelErrors,
        selectedChannelIds,
        channelDrafts,
        activeChannelId,
        commonContent,
        commonSegments: computed(() => commonSegments.value),
        selectedTags,
        publishDate,
        repeat,
        shareToken,
        loadedFromServer,
        groupState: computed(() => groupState.value),
        releasedChannels: computed(() => releasedChannels.value),
        lastSaved,
        pendingSaveType: computed(() => pendingSaveType.value),
        locked: computed(() => groupLocked.value),
        isEditing,
        // actions
        open,
        save,
        confirm,
        cancel,
        setChannels,
        setCommonContent,
        setCommonSegments,
        updateSegments,
        detach,
        reattach,
        setSignatureForAll,
        setSettings,
        signatureFor,
        previewSegments,
    };
}
