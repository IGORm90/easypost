<script setup lang="ts">
import { isAxiosError } from 'axios';
import { computed, ref, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '../../layouts/AppLayout.vue';
import Button from '../../components/ui/Button.vue';
import Toast from '../../components/ui/Toast.vue';
import { api } from '../../api/client';

/**
 * "Contact us": a signed-in person writes to the platform operator, with
 * optional pictures or video.
 *
 * Not a workspace setting. The message goes to the platform, not to the
 * organization the person happens to be looking at, so this lives outside
 * the settings group and the request carries no plan limit — a person whose
 * plan is used up must still be able to say so.
 *
 * The limits below mirror config/feedback.php. They are a courtesy that
 * saves a minute of uploading a file the server would refuse, never the
 * boundary: the server validates all of it again and its 422 is shown as
 * is. Text and files travel in ONE multipart request, so a failed send
 * leaves nothing half-uploaded behind.
 */
const MAX_BODY = 5000;
const MAX_FILES = 5;
const MAX_FILE_MB = 50;
const MAX_TOTAL_MB = 100;
const MB = 1024 * 1024;
const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4'];

const { t } = useI18n();

const messageId = useId();
const filesId = useId();

const body = ref('');
const files = ref<File[]>([]);
const sending = ref(false);
const sent = ref(false);
/** Reasons the last pick was (partly) refused, or why the send failed. */
const problems = ref<string[]>([]);
const fileInput = ref<HTMLInputElement | null>(null);

const canSubmit = computed(() => body.value.trim() !== '' && !sending.value);

function sizeLabel(bytes: number): string {
    return `${(bytes / MB).toFixed(bytes >= MB ? 1 : 2)} MB`;
}

function openPicker(): void {
    fileInput.value?.click();
}

/**
 * Adds to what is already chosen — a second pick must not silently drop the
 * first. Each refusal says which file and why; the files that do fit are
 * still taken, so one oversize video does not throw away the screenshot
 * picked with it.
 */
function onFilesPicked(event: Event): void {
    const input = event.target as HTMLInputElement;
    const picked = Array.from(input.files ?? []);

    problems.value = [];
    sent.value = false;

    let total = files.value.reduce((sum, file) => sum + file.size, 0);
    let countRefused = false;

    for (const file of picked) {
        if (!ALLOWED_TYPES.includes(file.type)) {
            problems.value.push(t('feedback.errors.badType', { name: file.name }));
        } else if (file.size > MAX_FILE_MB * MB) {
            problems.value.push(t('feedback.errors.tooBig', { max: MAX_FILE_MB, name: file.name }));
        } else if (files.value.length >= MAX_FILES) {
            countRefused = true;
        } else if (total + file.size > MAX_TOTAL_MB * MB) {
            problems.value.push(t('feedback.errors.tooBigTotal', { max: MAX_TOTAL_MB, name: file.name }));
        } else {
            files.value.push(file);
            total += file.size;
        }
    }

    if (countRefused) {
        problems.value.push(t('feedback.errors.tooMany', { count: MAX_FILES }));
    }

    // Lets the same file be picked again after it was removed.
    try {
        input.value = '';
    } catch {
        // A read-only value (some test DOMs) is harmless: the next pick still reads `files`.
    }
}

function removeFile(index: number): void {
    files.value.splice(index, 1);
    problems.value = [];
}

/**
 * Each refusal means something different, and only some are the person's to
 * fix, so they get separate sentences instead of one shrug.
 */
function sendProblems(e: unknown): string[] {
    if (!isAxiosError(e)) {
        return [t('feedback.errors.generic')];
    }

    if (e.response?.status === 422) {
        const errors = (e.response.data?.errors ?? {}) as Record<string, string[]>;
        const messages = [...new Set(Object.values(errors).flat())];

        return messages.length > 0 ? messages : [t('feedback.errors.generic')];
    }

    if (e.response?.status === 429) {
        return [t('feedback.errors.throttled')];
    }

    if (e.response?.status === 403) {
        return [t('feedback.errors.forbidden')];
    }

    return [t('feedback.errors.generic')];
}

async function submit(): Promise<void> {
    if (!canSubmit.value) {
        return;
    }

    sending.value = true;
    sent.value = false;
    problems.value = [];

    const form = new FormData();
    form.append('body', body.value.trim());
    files.value.forEach((file) => form.append('attachments[]', file));

    try {
        await api.post('/feedback', form);

        body.value = '';
        files.value = [];
        sent.value = true;
    } catch (e) {
        // What was typed and picked stays, so a refusal costs nothing to retry.
        problems.value = sendProblems(e);
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <AppLayout>
        <div class="flex max-w-2xl flex-col gap-5">
            <div class="flex flex-col gap-1">
                <h1 class="text-[26px] font-semibold leading-tight tracking-tight text-text">{{ t('feedback.title') }}</h1>
                <p class="text-sm text-muted">{{ t('feedback.intro') }}</p>
            </div>

            <Toast v-if="sent" variant="success" data-test="feedback-sent" @dismiss="sent = false">{{ t('feedback.sent') }}</Toast>

            <form class="flex flex-col gap-4 rounded-lg border border-border bg-surface p-5" @submit.prevent="submit">
                <div class="flex flex-col gap-1.5">
                    <label :for="messageId" class="text-[13px] font-semibold text-text">{{ t('feedback.messageLabel') }}</label>
                    <textarea
                        :id="messageId"
                        v-model="body"
                        rows="8"
                        :maxlength="MAX_BODY"
                        class="block w-full resize-y rounded-lg border border-border-strong bg-surface px-3 py-2.5 text-[15px] leading-relaxed text-text placeholder:text-muted focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    />
                    <div class="flex items-center justify-between gap-3 text-xs text-muted">
                        <span>{{ t('feedback.messageHint') }}</span>
                        <span data-test="feedback-counter">{{ t('feedback.counter', { n: body.length, max: MAX_BODY }) }}</span>
                    </div>
                </div>

                <div class="flex flex-col gap-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <Button variant="secondary" data-test="feedback-attach" @click="openPicker">{{ t('feedback.attach') }}</Button>
                        <span class="text-xs text-muted">
                            {{ t('feedback.constraints', { count: MAX_FILES, file: MAX_FILE_MB, total: MAX_TOTAL_MB }) }}
                        </span>
                    </div>
                    <input
                        ref="fileInput"
                        type="file"
                        multiple
                        :accept="ALLOWED_TYPES.join(',')"
                        class="hidden"
                        :aria-label="t('feedback.attach')"
                        @change="onFilesPicked"
                    />

                    <ul v-if="files.length > 0" :aria-labelledby="filesId" class="flex flex-col gap-1.5">
                        <li :id="filesId" class="sr-only">{{ t('feedback.filesLabel') }}</li>
                        <li
                            v-for="(file, index) in files"
                            :key="`${file.name}-${index}`"
                            data-test="feedback-file"
                            class="flex items-center gap-3 rounded-lg border border-border bg-surface-2 px-3 py-2 text-sm"
                        >
                            <span class="min-w-0 flex-1 truncate text-text">{{ file.name }}</span>
                            <span class="shrink-0 font-mono text-xs text-muted">{{ sizeLabel(file.size) }}</span>
                            <Button
                                variant="danger-text"
                                data-test="feedback-file-remove"
                                :aria-label="t('feedback.removeFile', { name: file.name })"
                                @click="removeFile(index)"
                            >
                                ×
                            </Button>
                        </li>
                    </ul>
                </div>

                <Toast v-if="problems.length > 0" variant="danger" data-test="feedback-problems" @dismiss="problems = []">
                    <p v-for="(problem, index) in problems" :key="index">{{ problem }}</p>
                </Toast>

                <div>
                    <Button type="submit" data-test="feedback-submit" :loading="sending" :disabled="!canSubmit">
                        {{ t('feedback.submit') }}
                    </Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
