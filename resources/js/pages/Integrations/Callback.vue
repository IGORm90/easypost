<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import { isAxiosError } from 'axios';
import AppLayout from '../../layouts/AppLayout.vue';
import Badge from '../../components/ui/Badge.vue';
import Button from '../../components/ui/Button.vue';
import { useIntegrationsStore, type ChannelOption } from '../../stores/integrations';
import { PENDING_CONNECT_KEY, PENDING_CONNECT_TTL_MS, type PendingConnect } from '../../composables/useChannelConnect';

/**
 * The frontend half of Task 13's `INTEGRATIONS_REDIRECT_URL` contract
 * (`config('services.integrations_redirect_url')`, default
 * `.../integrations/callback`): every OAuth provider's consent screen
 * redirects the browser back here. Never reached by a manual-auth
 * provider (Telegram, Bluesky) — those submit straight to `callback()`
 * from ConnectProviderModal without ever navigating away.
 *
 * Task 37: a fast-connect oauth provider opens its login in a NEW tab
 * (`useChannelConnect().startOAuthConnect()`), so this page now typically
 * runs in that tab, not the one that started the connect — this tab does
 * not close itself on success or failure, it just shows the outcome.
 *
 * `extra` round-trips generically: `startOAuthConnect()` stashed whatever
 * `POST .../auth-url` returned in `extra` (an `{ instance }` host;
 * empty for providers that need nothing) into
 * `localStorage[PENDING_CONNECT_KEY]` right before the redirect —
 * `localStorage`, not `sessionStorage`, because the record must cross the
 * tab boundary between where it was written and where it is read here.
 * This component never inspects what's inside `extra` — it's spread into
 * the callback payload untouched, alongside the provider's own query
 * parameters (`code`, ...), so a provider needing a brand new `extra`
 * key tomorrow needs no change here.
 *
 * Choosing channels: a provider whose sign-in can yield several channels
 * (a Facebook login owns many pages) answers the callback with a choice
 * instead of a channel. The page then shows the options as a checklist
 * and nothing is connected until the user confirms; `POST .../select`
 * connects the ticked ones all or nothing. A 402 there keeps the list
 * open so the user can untick (the global toast already says why), a 422
 * means some option vanished, a 410 means the choice expired and the
 * connection must start again.
 *
 * Four distinct failure paths, per this task's brief, each shown as
 * words — never a raw server message, never a blank page:
 *  - the provider denied consent / reported its own error (`?error=...`
 *    on the redirect — the OAuth2 standard shape);
 *  - `pending` is missing, older than `PENDING_CONNECT_TTL_MS`, or its
 *    `state` doesn't match the redirect's (expired session, reused/forged
 *    link, or this page opened without ever starting a connect flow);
 *  - the backend rejected the callback itself (expired/consumed
 *    `state`, provider-side auth failure, ...) — caught generically,
 *    never displaying `e.response.data.message` raw to the user.
 */

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const store = useIntegrationsStore();

const status = ref<'pending' | 'selecting' | 'success' | 'error'>('pending');
const errorMessage = ref('');
const connectedName = ref('');
const connectedCount = ref(1);
const provider = ref('');
const selectionId = ref('');
const options = ref<ChannelOption[]>([]);
const picked = ref<string[]>([]);
const submitting = ref(false);
// Shown while still choosing (a 422); terminal failures go through fail().
const selectError = ref('');
// Task 36 fix round 1, Minor 5: true only when the callback failed with a
// 402 — the global warning toast (api/client.ts's interceptor) already
// surfaces that event, so this page's own local --danger alert must stay
// hidden for it (color.md §3.8), even though `status` still moves to
// 'error' so the "Back to channels" button appears exactly as it does
// for every other terminal failure.
const limitExceeded = ref(false);

function firstString(value: unknown): string | undefined {
    if (typeof value === 'string') {
        return value;
    }

    if (Array.isArray(value) && typeof value[0] === 'string') {
        return value[0];
    }

    return undefined;
}

function fail(message: string): void {
    status.value = 'error';
    errorMessage.value = message;
}

onMounted(async () => {
    const raw = localStorage.getItem(PENDING_CONNECT_KEY);
    // Consumed on first read regardless of outcome: a stale entry must
    // never be reused by a later, unrelated navigation to this route.
    localStorage.removeItem(PENDING_CONNECT_KEY);

    // `null` is a real outcome here (no entry, or unparseable JSON), so
    // the type says so rather than being cast away — the guard below
    // already handles it, and the cast only hid that from the compiler.
    let pending: PendingConnect | null;

    try {
        pending = raw ? JSON.parse(raw) : null;
    } catch {
        pending = null;
    }

    // localStorage outlives the browser session sessionStorage did, so an
    // abandoned connect's record could otherwise be picked up by an
    // unrelated visit to this URL days later — treated exactly like no
    // pending record at all.
    const expired = pending ? Date.now() - pending.created_at > PENDING_CONNECT_TTL_MS : false;

    if (!pending || expired || !pending.state || !pending.provider) {
        fail(t('integrations.callback.errors.invalidState'));

        return;
    }

    if (firstString(route.query.error)) {
        fail(t('integrations.callback.errors.denied'));

        return;
    }

    const returnedState = firstString(route.query.state);

    if (!returnedState || returnedState !== pending.state) {
        fail(t('integrations.callback.errors.invalidState'));

        return;
    }

    const forwarded: Record<string, unknown> = { ...pending.extra };

    for (const [key, value] of Object.entries(route.query)) {
        if (key === 'state') {
            continue;
        }

        const str = firstString(value);

        if (str !== undefined) {
            forwarded[key] = str;
        }
    }

    try {
        provider.value = pending.provider;
        const outcome = await store.finishConnect(pending.provider, { state: pending.state, ...forwarded });

        if (outcome.kind === 'selection') {
            // No selection id means the sign-in offers nothing to connect:
            // say so instead of showing an empty picker.
            if (outcome.selection.selection_id === null || outcome.selection.options.length === 0) {
                fail(t('integrations.callback.selection.empty'));

                return;
            }

            selectionId.value = outcome.selection.selection_id;
            options.value = outcome.selection.options;
            status.value = 'selecting';

            return;
        }

        status.value = 'success';
        connectedName.value = outcome.integration.name;
    } catch (e) {
        if (isAxiosError(e) && e.response?.status === 402) {
            status.value = 'error';
            limitExceeded.value = true;

            return;
        }

        fail(isAxiosError(e) && e.response?.status === 422 ? t('integrations.callback.errors.invalidState') : t('integrations.callback.errors.generic'));
    }
});

async function confirmSelection(): Promise<void> {
    if (submitting.value || picked.value.length === 0) {
        return;
    }

    submitting.value = true;
    selectError.value = '';

    try {
        const connected = await store.selectChannels(provider.value, selectionId.value, picked.value);
        status.value = 'success';
        connectedName.value = connected.length === 1 ? connected[0].name : '';
        connectedCount.value = connected.length;
    } catch (e) {
        const httpStatus = isAxiosError(e) ? e.response?.status : undefined;

        if (httpStatus === 402) {
            // The global toast already explains the limit; the list stays so
            // the user can untick something and confirm again.
            return;
        }

        if (httpStatus === 422) {
            selectError.value = t('integrations.callback.errors.unavailable');

            return;
        }

        fail(httpStatus === 410 ? t('integrations.callback.errors.selectionExpired') : t('integrations.callback.errors.generic'));
    } finally {
        submitting.value = false;
    }
}

function backToChannels(): void {
    router.push({ name: 'channels' });
}
</script>

<template>
    <AppLayout>
        <div class="mx-auto mt-10 flex max-w-md flex-col items-start gap-3.5 rounded-xl border border-border bg-surface p-7">
            <h1 class="text-xl font-semibold tracking-tight text-text">{{ t('integrations.callback.title') }}</h1>

            <p v-if="status === 'pending'" class="text-sm text-muted">{{ t('integrations.callback.inProgress') }}</p>

            <div v-else-if="status === 'selecting'" class="flex w-full flex-col gap-3">
                <p class="text-sm text-muted">{{ t('integrations.callback.selection.title') }}</p>

                <label
                    v-for="option in options"
                    :key="option.value"
                    class="flex cursor-pointer items-center gap-2.5 rounded-xl px-2 py-2 text-[13px] text-text hover:bg-surface-2"
                >
                    <input v-model="picked" type="checkbox" :value="option.value" class="h-4 w-4 rounded border-border-strong text-primary focus:ring-primary" />
                    <img v-if="option.picture" :src="option.picture" alt="" class="h-6 w-6 rounded-full object-cover" />
                    <span class="min-w-0 flex-1 truncate font-medium">{{ option.label }}</span>
                    <Badge v-if="option.connected" status="neutral">{{ t('integrations.callback.selection.connected') }}</Badge>
                </label>

                <p v-if="selectError" role="alert" class="w-full rounded-xl border border-danger-border bg-danger-soft px-3 py-2 text-[13px] text-danger">{{ selectError }}</p>

                <Button data-test="confirm-selection" :disabled="picked.length === 0 || submitting" @click="confirmSelection">
                    {{ t('integrations.callback.selection.confirm') }}
                </Button>
            </div>

            <p v-else-if="status === 'success'" role="status" class="w-full rounded-xl border border-success-border bg-success-soft px-3 py-2 text-[13px] text-success">
                {{ connectedCount === 1 ? t('integrations.callback.success', { name: connectedName }) : t('integrations.callback.selection.successMany', { count: connectedCount }) }}
            </p>

            <p v-else-if="!limitExceeded" role="alert" class="w-full rounded-xl border border-danger-border bg-danger-soft px-3 py-2 text-[13px] text-danger">{{ errorMessage }}</p>

            <Button v-if="status === 'success' || status === 'error'" variant="secondary" @click="backToChannels">
                {{ t('integrations.callback.backToChannels') }}
            </Button>
        </div>
    </AppLayout>
</template>
