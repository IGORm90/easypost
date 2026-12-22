<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '../../layouts/AppLayout.vue';
import Badge from '../../components/ui/Badge.vue';
import Button from '../../components/ui/Button.vue';
import Modal from '../../components/ui/Modal.vue';
import Toast from '../../components/ui/Toast.vue';
import { api } from '../../api/client';

/**
 * The platform operator's feedback inbox: who wrote, what, and whether it
 * has been dealt with.
 *
 * Instance-wide, like the user list: a message belongs to the platform, not
 * to the workspace it was sent from, so this reads `GET /admin/feedback`,
 * which carries no tenant middleware. Reachable only to a holder of the
 * instance-level `is_superadmin` flag — enforced by the `superadmin`
 * middleware server-side and mirrored by the router guard, which is a
 * courtesy, never the boundary.
 *
 * The list rows carry only the start of each message. The full text and the
 * file links come from `GET /admin/feedback/{id}` when one is opened: those
 * links are signed per request and expire, so they are not worth minting for
 * every row of a list nobody opens.
 *
 * There is no reply here. The operator answers the author by email and then
 * marks the message handled by hand, in either direction.
 */
type Status = 'NEW' | 'HANDLED';
type Filter = 'NEW' | 'ALL';

interface FeedbackRow {
    id: string;
    author_name: string;
    author_email: string;
    organization: string | null;
    status: Status;
    excerpt: string;
    attachments_count: number;
    created_at: string;
}

interface FeedbackAttachment {
    id: string;
    mime: string;
    size_bytes: number;
    original_filename: string;
    url: string;
}

interface FeedbackDetail extends Omit<FeedbackRow, 'excerpt' | 'attachments_count'> {
    body: string;
    attachments: FeedbackAttachment[];
}

interface PageMeta {
    current_page: number;
    last_page: number;
}

const { t, locale } = useI18n();

const rows = ref<FeedbackRow[]>([]);
const filter = ref<Filter>('NEW');
const page = ref(1);
const lastPage = ref(1);
const loading = ref(false);
/** Set when the list itself could not be read, so an empty table is not mistaken for "nothing to do". */
const loadFailed = ref(false);
const error = ref<string | null>(null);

const opening = ref<string | null>(null);
const detail = ref<FeedbackDetail | null>(null);
const saving = ref(false);
const saveError = ref<string | null>(null);

const hasMore = computed(() => page.value < lastPage.value);

async function load(nextPage: number, { append = false } = {}): Promise<void> {
    loading.value = true;

    try {
        const { data } = await api.get<{ data: FeedbackRow[]; meta: PageMeta }>('/admin/feedback', {
            params: { page: nextPage, status: filter.value === 'NEW' ? 'NEW' : undefined },
        });

        rows.value = append ? [...rows.value, ...data.data] : data.data;
        page.value = data.meta.current_page;
        lastPage.value = data.meta.last_page;
        loadFailed.value = false;
        error.value = null;
    } catch {
        loadFailed.value = true;
        error.value = t('admin.feedback.loadError');
    } finally {
        loading.value = false;
    }
}

onMounted(() => load(1));

function setFilter(next: Filter): void {
    if (filter.value === next) {
        return;
    }

    filter.value = next;
    load(1);
}

function formatDate(iso: string): string {
    return new Intl.DateTimeFormat(locale.value, { year: 'numeric', month: 'short', day: 'numeric' }).format(new Date(iso));
}

function formatSize(bytes: number): string {
    const mb = bytes / (1024 * 1024);

    return mb >= 1 ? `${mb.toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

/**
 * The dialog opens only once the message is in hand: a half-empty dialog
 * with a spinner would have to show its own failure state, and a failed
 * open is better said once on the page.
 */
async function open(row: FeedbackRow): Promise<void> {
    if (opening.value) {
        return;
    }

    opening.value = row.id;
    error.value = null;
    saveError.value = null;

    try {
        const { data } = await api.get<{ data: FeedbackDetail }>(`/admin/feedback/${row.id}`);

        detail.value = data.data;
    } catch {
        error.value = t('admin.feedback.detailError');
    } finally {
        opening.value = null;
    }
}

function close(): void {
    detail.value = null;
    saveError.value = null;
}

async function toggleStatus(): Promise<void> {
    if (!detail.value || saving.value) {
        return;
    }

    const id = detail.value.id;
    const next: Status = detail.value.status === 'NEW' ? 'HANDLED' : 'NEW';

    saving.value = true;
    saveError.value = null;

    try {
        const { data } = await api.patch<{ data: FeedbackDetail }>(`/admin/feedback/${id}`, { status: next });

        detail.value = data.data;

        // On the "New" list a handled message has nothing left to do here;
        // on "All" it stays, with its new badge.
        rows.value =
            filter.value === 'NEW' && next === 'HANDLED'
                ? rows.value.filter((row) => row.id !== id)
                : rows.value.map((row) => (row.id === id ? { ...row, status: next } : row));
    } catch {
        saveError.value = t('admin.feedback.saveError');
    } finally {
        saving.value = false;
    }
}

function statusLabel(status: Status): string {
    return status === 'NEW' ? t('admin.feedback.statusNew') : t('admin.feedback.statusHandled');
}
</script>

<template>
    <AppLayout>
        <div class="flex max-w-6xl flex-col gap-5">
            <div class="flex flex-col gap-1">
                <h1 class="text-[26px] font-semibold leading-tight tracking-tight text-text">{{ t('admin.feedback.title') }}</h1>
                <p class="max-w-2xl text-sm text-muted">{{ t('admin.feedback.intro') }}</p>
            </div>

            <div class="flex flex-col gap-4">
                <Toast v-if="error" variant="danger" @dismiss="error = null">{{ error }}</Toast>

                <div role="group" :aria-label="t('admin.feedback.filterLabel')" class="flex gap-2">
                    <Button
                        data-test="feedback-filter-new"
                        :variant="filter === 'NEW' ? 'primary' : 'secondary'"
                        :aria-pressed="filter === 'NEW'"
                        @click="setFilter('NEW')"
                    >
                        {{ t('admin.feedback.filterNew') }}
                    </Button>
                    <Button
                        data-test="feedback-filter-all"
                        :variant="filter === 'ALL' ? 'primary' : 'secondary'"
                        :aria-pressed="filter === 'ALL'"
                        @click="setFilter('ALL')"
                    >
                        {{ t('admin.feedback.filterAll') }}
                    </Button>
                </div>

                <p v-if="loading && rows.length === 0" class="text-sm text-muted">{{ t('ui.loading') }}</p>

                <div v-else-if="!loadFailed && rows.length === 0" class="flex flex-col gap-1">
                    <p class="text-sm text-text">{{ t('admin.feedback.empty') }}</p>
                    <p class="text-sm text-muted">{{ t('admin.feedback.emptyHint') }}</p>
                </div>

                <div v-else-if="rows.length > 0" class="overflow-x-auto rounded-lg border border-border bg-surface">
                    <table class="w-full min-w-[820px] text-left text-[13px]">
                        <thead class="bg-surface-2 text-xs text-muted">
                            <tr>
                                <th scope="col" class="px-3.5 py-2.5 font-medium">{{ t('admin.feedback.columnAuthor') }}</th>
                                <th scope="col" class="px-3.5 py-2.5 font-medium">{{ t('admin.feedback.columnOrganization') }}</th>
                                <th scope="col" class="px-3.5 py-2.5 font-medium">{{ t('admin.feedback.columnMessage') }}</th>
                                <th scope="col" class="px-3.5 py-2.5 font-medium">{{ t('admin.feedback.columnFiles') }}</th>
                                <th scope="col" class="px-3.5 py-2.5 font-medium">{{ t('admin.feedback.columnDate') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="row in rows"
                                :key="row.id"
                                data-test="feedback-row"
                                class="cursor-pointer border-t border-border hover:bg-surface-2"
                                @click="open(row)"
                            >
                                <td class="px-3.5 py-3">
                                    <span class="flex flex-col">
                                        <span class="font-medium text-text">{{ row.author_name }}</span>
                                        <span class="text-muted">{{ row.author_email }}</span>
                                    </span>
                                </td>
                                <td class="px-3.5 py-3 text-muted">
                                    <span v-if="row.organization">{{ row.organization }}</span>
                                    <span v-else>{{ t('admin.feedback.noOrganization') }}</span>
                                </td>
                                <td class="px-3.5 py-3">
                                    <!--
                                        The row is clickable for the mouse; this
                                        button is the same action for the keyboard
                                        and for a screen reader, which cannot reach
                                        a bare <tr>.
                                    -->
                                    <button
                                        type="button"
                                        class="flex flex-wrap items-center gap-2 rounded text-left text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                        @click.stop="open(row)"
                                    >
                                        <Badge :status="row.status === 'NEW' ? 'warning' : 'success'">{{ statusLabel(row.status) }}</Badge>
                                        <span>{{ row.excerpt }}</span>
                                    </button>
                                </td>
                                <td class="px-3.5 py-3 font-mono text-xs text-muted">{{ row.attachments_count }}</td>
                                <td class="px-3.5 py-3 font-mono text-xs text-muted">{{ formatDate(row.created_at) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="hasMore">
                    <Button data-test="feedback-more" variant="secondary" :loading="loading" @click="load(page + 1, { append: true })">
                        {{ t('admin.feedback.more') }}
                    </Button>
                </div>
            </div>
        </div>

        <Modal :open="detail !== null" :title="t('admin.feedback.dialogTitle')" @close="close">
            <div v-if="detail" class="flex flex-col gap-4">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium text-text">{{ detail.author_name }}</span>
                    <Badge :status="detail.status === 'NEW' ? 'warning' : 'success'">{{ statusLabel(detail.status) }}</Badge>
                </div>

                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                    <dt class="text-muted">{{ t('admin.feedback.email') }}</dt>
                    <dd class="text-text"><a :href="`mailto:${detail.author_email}`" class="underline">{{ detail.author_email }}</a></dd>
                    <dt class="text-muted">{{ t('admin.feedback.columnOrganization') }}</dt>
                    <dd class="text-text">{{ detail.organization ?? t('admin.feedback.noOrganization') }}</dd>
                    <dt class="text-muted">{{ t('admin.feedback.columnDate') }}</dt>
                    <dd class="text-text">{{ formatDate(detail.created_at) }}</dd>
                </dl>

                <!-- pre-wrap, not v-html: the text is the author's and is shown as typed, line breaks included. -->
                <p data-test="feedback-body" class="whitespace-pre-wrap break-words text-[15px] leading-relaxed text-text">{{ detail.body }}</p>

                <div v-if="detail.attachments.length > 0" class="flex flex-col gap-3">
                    <h3 class="text-[13px] font-semibold text-text">{{ t('admin.feedback.attachments') }}</h3>
                    <ul class="flex flex-col gap-3">
                        <li v-for="file in detail.attachments" :key="file.id" class="flex flex-col gap-1">
                            <img
                                v-if="file.mime.startsWith('image/')"
                                :src="file.url"
                                :alt="file.original_filename"
                                class="max-h-96 max-w-full rounded-lg border border-border object-contain"
                            />
                            <video
                                v-else
                                :src="file.url"
                                controls
                                preload="metadata"
                                :aria-label="file.original_filename"
                                class="max-h-96 max-w-full rounded-lg border border-border"
                            />
                            <span class="text-xs text-muted">{{ file.original_filename }} · {{ formatSize(file.size_bytes) }}</span>
                        </li>
                    </ul>
                </div>

                <Toast v-if="saveError" variant="danger" @dismiss="saveError = null">{{ saveError }}</Toast>

                <div>
                    <Button
                        data-test="feedback-toggle-status"
                        :variant="detail.status === 'NEW' ? 'primary' : 'secondary'"
                        :loading="saving"
                        @click="toggleStatus"
                    >
                        {{ detail.status === 'NEW' ? t('admin.feedback.markHandled') : t('admin.feedback.markNew') }}
                    </Button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
