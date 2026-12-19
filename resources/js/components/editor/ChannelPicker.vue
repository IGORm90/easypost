<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Button from '../ui/Button.vue';
import Input from '../ui/Input.vue';
import ChannelAvatar from './ChannelAvatar.vue';
import type { Integration, Provider } from '../../stores/integrations';
import type { SetDto } from './types';

/**
 * Selects which channels a post goes to, either one at a time or in
 * bulk through a Set (Task 23). `modelValue` is always the flat list of
 * selected `integration_id`s — a Set is only ever a convenience that
 * toggles its member ids into/out of that list, never a distinct kind
 * of selection state the rest of the editor has to know about.
 *
 * Disabled channels (`integration.disabled`) are still selectable here:
 * disabling only pauses automatic scheduling elsewhere, it does not
 * forbid composing content for that channel by hand.
 *
 * Saving the current selection as a new set (Task 1.4) collects the name
 * here but does not POST it: this component stays store-less and
 * HTTP-less, as MediaGrid.vue cites it for, so `save-set` goes out and
 * the parent — which already owns the `sets` list it passes back in —
 * makes the request.
 */
const props = withDefaults(defineProps<{
    integrations: Integration[];
    providers: Provider[];
    sets: SetDto[];
    modelValue: string[];
    /**
     * Whether the next new post should start with this selection. `undefined` hides the
     * switch: only a brand-new post can be remembered, and for an existing one the channels
     * come from the post, not from a preference. The picker only shows the state and
     * reports a flip — the editor owns the preference, like it owns the sets request.
     */
    remember?: boolean;
}>(), {
    // Vue turns an absent Boolean prop into `false`, which would show the switch
    // as "off" on a post that cannot be remembered; `undefined` is "not offered".
    remember: undefined,
});

const emit = defineEmits<{ 'update:modelValue': [string[]]; 'save-set': [string]; 'update:remember': [boolean] }>();

const { t } = useI18n();

function providerName(identifier: string): string {
    return props.providers.find((provider) => provider.identifier === identifier)?.name ?? identifier;
}

function isSelected(id: string): boolean {
    return props.modelValue.includes(id);
}

function toggle(id: string): void {
    const next = isSelected(id) ? props.modelValue.filter((existing) => existing !== id) : [...props.modelValue, id];
    emit('update:modelValue', next);
}

function isSetFullySelected(set: SetDto): boolean {
    return set.integration_ids.length > 0 && set.integration_ids.every((id) => props.modelValue.includes(id));
}

/**
 * A set toggles as a unit: if every one of its members is already
 * selected, applying it again deselects them all; otherwise it selects
 * every member (leaving any other, unrelated selection untouched).
 */
function applySet(set: SetDto): void {
    const next = isSetFullySelected(set)
        ? props.modelValue.filter((id) => !set.integration_ids.includes(id))
        : Array.from(new Set([...props.modelValue, ...set.integration_ids]));

    emit('update:modelValue', next);
}

const hasSets = computed(() => props.sets.length > 0);

/** `null` while the name form is closed — it opens on demand rather than sitting on screen unused. */
const setName = ref<string | null>(null);

/**
 * `integration_ids` is `required` on POST /api/sets, so an empty
 * selection cannot become a set at all. Hiding the control says that up
 * front instead of letting the user name a set and then collect a 422.
 */
const canSaveSet = computed(() => props.modelValue.length > 0);

/** A name of nothing but spaces still passes the server's `required`, so it is refused here. */
const trimmedSetName = computed(() => (setName.value ?? '').trim());

watch(canSaveSet, (possible) => {
    // Deselecting the last channel mid-typing would otherwise leave a
    // form on screen whose submit can no longer do anything.
    if (!possible) {
        setName.value = null;
    }
});

function submitSetName(): void {
    if (trimmedSetName.value === '') {
        return;
    }

    emit('save-set', trimmedSetName.value);
    setName.value = null;
}
</script>

<template>
    <!--
        Variant A: a row of avatar toggles above the text. Each one is a real
        <button> with `aria-pressed`; "on" is drawn as a ring in --text plus
        full opacity — state, not action, so never --primary (color.md §3.1).
    -->
    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <h2 class="text-[13px] font-semibold text-text">{{ t('editor.picker.channels') }}</h2>
            <template v-if="hasSets">
                <span class="text-xs text-muted">{{ t('editor.picker.sets') }}:</span>
                <button
                    v-for="set in sets"
                    :key="set.id"
                    type="button"
                    class="rounded-xl border px-2.5 py-1 text-xs transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    :class="isSetFullySelected(set) ? 'border-text bg-surface font-semibold text-text' : 'border-border-strong bg-surface text-muted hover:text-text'"
                    :aria-pressed="isSetFullySelected(set)"
                    @click="applySet(set)"
                >
                    {{ set.name }}
                </button>
            </template>
            <button
                v-if="canSaveSet && setName === null"
                type="button"
                class="ml-auto text-xs text-primary underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                @click="setName = ''"
            >
                {{ t('sets.saveAsSet') }}
            </button>
        </div>

        <form v-if="setName !== null" data-test="save-set-form" class="flex flex-wrap items-end gap-2" @submit.prevent="submitSetName">
            <div data-test="save-set-name" class="min-w-48 flex-1">
                <Input v-model="setName" :label="t('sets.saveAsSetName')" />
            </div>
            <!-- secondary, not primary: the editor's own save button
                 is this screen's primary action (color.md §3.1). -->
            <Button type="submit" variant="secondary" :disabled="trimmedSetName === ''">{{ t('sets.save') }}</Button>
            <Button variant="ghost" @click="setName = null">{{ t('sets.cancel') }}</Button>
        </form>

        <p v-if="integrations.length === 0" class="text-sm text-muted">{{ t('editor.picker.empty') }}</p>

        <div v-if="remember !== undefined" class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <input
                id="remember-channels"
                data-test="remember-channels"
                type="checkbox"
                role="switch"
                class="h-4 w-4 accent-primary"
                aria-describedby="remember-channels-hint"
                :checked="remember"
                @change="emit('update:remember', ($event.target as HTMLInputElement).checked)"
            />
            <label for="remember-channels" class="text-xs font-medium text-text">{{ t('editor.remember.label') }}</label>
            <span id="remember-channels-hint" class="text-xs text-muted">{{ t('editor.remember.hint') }}</span>
        </div>

        <div class="flex flex-wrap gap-x-5 gap-y-3">
            <button
                v-for="integration in integrations"
                :key="integration.id"
                type="button"
                data-test="channel-toggle"
                class="flex w-20 flex-col items-center gap-1.5 rounded-xl p-1 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                :class="isSelected(integration.id) ? '' : 'opacity-60 hover:opacity-100'"
                :aria-pressed="isSelected(integration.id)"
                :aria-label="`${integration.name} · ${providerName(integration.provider_identifier)}`"
                @click="toggle(integration.id)"
            >
                <span class="rounded-full" :class="isSelected(integration.id) ? 'ring-2 ring-text ring-offset-2 ring-offset-bg' : ''">
                    <ChannelAvatar :name="integration.name" :picture="integration.picture" :provider-identifier="integration.provider_identifier" />
                </span>
                <span class="w-full truncate text-center text-xs" :class="isSelected(integration.id) ? 'font-semibold text-text' : 'text-muted'">
                    {{ integration.name }}
                </span>
                <span v-if="integration.refresh_needed" class="w-full truncate text-center text-[11px] text-danger">{{ t('channels.status.refreshNeeded') }}</span>
            </button>

            <!--
                A new tab, not a router-link: the channels page is a page,
                and navigating to it from inside the editor would unmount
                this modal and the unsaved post with it — the same reason
                the signatures link opens alongside (Task 1.5).
            -->
            <a
                href="/channels"
                target="_blank"
                rel="noopener"
                data-test="connect-channel"
                class="flex w-20 flex-col items-center gap-1.5 rounded-xl p-1 text-muted hover:text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            >
                <span class="flex h-12 w-12 items-center justify-center rounded-full border border-dashed border-border-strong" aria-hidden="true">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"><path d="M12 5v14M5 12h14" /></svg>
                </span>
                <span class="text-xs">{{ t('editor.picker.connect') }}</span>
            </a>
        </div>
    </div>
</template>
