<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Button from '../ui/Button.vue';
import { LIST_PERIODS, LIST_SORTS, type ListFilterState, type ListPeriod, type ListSort } from '../../utils/postListFilters';

/**
 * The list view's second row of filters: channel, network, period, sort
 * and search. Presentational, like the other calendar controls — it holds
 * no state of its own beyond whether the channel panel is open, reports
 * every change as a whole new `ListFilterState`, and leaves the URL, the
 * debounce and the fetching to Calendar/Index.vue.
 *
 * What a filter is, here, is a narrowing: the state tabs, the customer and
 * the tags sit outside this component, so "Reset" is the page's call
 * (`reset`), not this component's — it would otherwise clear only its own
 * half of the filters.
 *
 * Colour (color.md §3.1): the screen's one primary belongs to the page
 * action. The active period is marked by weight and a --text border like
 * StateFilter and TagFilter, never by primary.
 */
const props = defineProps<{
    modelValue: ListFilterState;
    channels: Array<{ id: string; name: string; picture: string | null; provider_identifier: string }>;
    providers: Array<{ id: string; name: string }>;
    /** What the server sorts by while no order is chosen, shown so the select never lies. */
    defaultSort: ListSort;
    /** Whether anything on the page — these filters or the others — is narrowing the list. */
    canReset: boolean;
}>();

const emit = defineEmits<{ 'update:modelValue': [ListFilterState]; reset: [] }>();

const { t } = useI18n();

const PERIOD_KEYS: Record<ListPeriod, string> = { all: 'all', '7': 'd7', '30': 'd30', '90': 'd90', custom: 'custom' };

function update(patch: Partial<ListFilterState>): void {
    emit('update:modelValue', { ...props.modelValue, ...patch });
}

const channelsOpen = ref(false);
const root = ref<HTMLElement | null>(null);

function toggleChannel(id: string): void {
    const selected = props.modelValue.integrations;

    update({ integrations: selected.includes(id) ? selected.filter((item) => item !== id) : [...selected, id] });
}

/** Closes the channel panel on a click outside it, like any popover; Escape closes it from inside. */
function onDocumentClick(event: MouseEvent): void {
    if (channelsOpen.value && root.value && !root.value.contains(event.target as Node)) {
        channelsOpen.value = false;
    }
}

onMounted(() => document.addEventListener('click', onDocumentClick));
onBeforeUnmount(() => document.removeEventListener('click', onDocumentClick));

const channelsLabel = computed(() =>
    props.modelValue.integrations.length > 0
        ? t('calendar.filters.channelsCount', { count: props.modelValue.integrations.length })
        : t('calendar.filters.channelsAll'),
);

const sortValue = computed(() => props.modelValue.sort || props.defaultSort);

const FIELD =
    'flex items-center gap-2 rounded-xl border border-border-strong bg-surface px-2.5 py-1.5 text-[13px] text-muted focus-within:ring-2 focus-within:ring-primary';
const CONTROL = 'border-0 bg-surface p-0 text-[13px] text-text focus:outline-none focus:ring-0';
</script>

<template>
    <div ref="root" class="flex flex-wrap items-center gap-2.5">
        <div class="relative" @keydown.esc="channelsOpen = false">
            <button
                type="button"
                data-test="channels-toggle"
                class="flex items-center gap-2 rounded-xl border border-border-strong bg-surface px-2.5 py-1.5 text-[13px] text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                :aria-expanded="channelsOpen"
                aria-haspopup="true"
                @click="channelsOpen = !channelsOpen"
            >
                <span class="text-muted">{{ t('calendar.filters.channels') }}</span>
                <span :class="modelValue.integrations.length > 0 ? 'font-mono font-semibold' : ''">{{ channelsLabel }}</span>
            </button>

            <div
                v-if="channelsOpen"
                role="group"
                :aria-label="t('calendar.filters.channels')"
                class="absolute left-0 top-full z-20 mt-1 flex max-h-72 min-w-[220px] flex-col gap-0.5 overflow-y-auto rounded-xl border border-border bg-surface p-1.5 shadow-lg"
            >
                <p v-if="channels.length === 0" class="px-2 py-1.5 text-[13px] text-muted">{{ t('calendar.filters.noChannels') }}</p>
                <label
                    v-for="channel in channels"
                    :key="channel.id"
                    data-test="channel-option"
                    class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-[13px] text-text hover:bg-surface-2"
                >
                    <input
                        type="checkbox"
                        class="h-3.5 w-3.5 rounded border-border-strong"
                        :checked="modelValue.integrations.includes(channel.id)"
                        @change="toggleChannel(channel.id)"
                    />
                    <img v-if="channel.picture" :src="channel.picture" alt="" class="h-5 w-5 shrink-0 rounded-full object-cover" />
                    <span v-else class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-accent-soft text-[10px] font-semibold text-accent" aria-hidden="true">
                        {{ channel.name.slice(0, 1).toUpperCase() }}
                    </span>
                    <span class="truncate">{{ channel.name }}</span>
                </label>
            </div>
        </div>

        <label :class="FIELD">
            {{ t('calendar.filters.provider') }}
            <select
                data-test="provider"
                :class="CONTROL"
                :value="modelValue.providers[0] ?? ''"
                @change="update({ providers: ($event.target as HTMLSelectElement).value ? [($event.target as HTMLSelectElement).value] : [] })"
            >
                <option value="">{{ t('calendar.filters.providerAll') }}</option>
                <option v-for="provider in providers" :key="provider.id" :value="provider.id">{{ provider.name }}</option>
            </select>
        </label>

        <div class="flex flex-wrap items-center gap-2.5">
            <div data-test="period" class="inline-flex overflow-hidden rounded-xl border border-border-strong bg-surface" role="group" :aria-label="t('calendar.filters.period')">
                <button
                    v-for="period in LIST_PERIODS"
                    :key="period"
                    type="button"
                    class="border-r border-border px-2.5 py-1.5 text-[13px] last:border-r-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary"
                    :class="modelValue.period === period ? 'bg-surface-2 font-semibold text-text' : 'text-muted hover:text-text'"
                    :aria-pressed="modelValue.period === period"
                    @click="update({ period })"
                >
                    {{ t(`calendar.filters.periods.${PERIOD_KEYS[period]}`) }}
                </button>
            </div>

            <template v-if="modelValue.period === 'custom'">
                <label :class="FIELD">
                    {{ t('calendar.filters.from') }}
                    <input type="date" data-test="from" :class="[CONTROL, 'font-mono']" :value="modelValue.from" :max="modelValue.to || undefined" @change="update({ from: ($event.target as HTMLInputElement).value })" />
                </label>
                <label :class="FIELD">
                    {{ t('calendar.filters.to') }}
                    <input type="date" data-test="to" :class="[CONTROL, 'font-mono']" :value="modelValue.to" :min="modelValue.from || undefined" @change="update({ to: ($event.target as HTMLInputElement).value })" />
                </label>
            </template>
        </div>

        <label :class="FIELD">
            {{ t('calendar.filters.sort') }}
            <select data-test="sort" :class="CONTROL" :value="sortValue" @change="update({ sort: ($event.target as HTMLSelectElement).value as ListSort })">
                <option v-for="sort in LIST_SORTS" :key="sort" :value="sort">{{ t(`calendar.filters.sorts.${sort}`) }}</option>
            </select>
        </label>

        <label :class="FIELD">
            {{ t('calendar.filters.search') }}
            <input
                type="search"
                data-test="search"
                :value="modelValue.q"
                :placeholder="t('calendar.filters.searchPlaceholder')"
                :class="[CONTROL, 'w-40 placeholder:text-muted']"
                @input="update({ q: ($event.target as HTMLInputElement).value })"
            />
        </label>

        <Button variant="ghost" data-test="reset" :disabled="!canReset" @click="emit('reset')">{{ t('calendar.filters.reset') }}</Button>
    </div>
</template>
