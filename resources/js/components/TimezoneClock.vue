<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api/client';
import { useAuthStore } from '../stores/auth';

const props = withDefaults(defineProps<{ tone?: 'default' | 'nav' }>(), { tone: 'default' });

const { t } = useI18n();
const auth = useAuthStore();

// Falls back to a short curated list when the browser doesn't support
// Intl.supportedValuesOf (older Safari) — same list and same reason as the
// profile page's select.
const FALLBACK_ZONES = ['UTC', 'Europe/Moscow', 'Europe/London', 'America/New_York', 'America/Los_Angeles', 'Asia/Tokyo', 'Asia/Almaty', 'Asia/Tbilisi'];

const timezone = computed(() => auth.user?.timezone ?? 'UTC');

const now = ref(new Date());
let timer: ReturnType<typeof setInterval> | undefined;

// Ticks every second rather than once a minute: a minute-long interval
// started mid-minute would show the new minute up to 59s late.
onMounted(() => {
    timer = setInterval(() => {
        now.value = new Date();
    }, 1000);
});

onBeforeUnmount(() => clearInterval(timer));

const time = computed(() =>
    new Intl.DateTimeFormat('en-GB', { timeZone: timezone.value, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(now.value),
);

const open = ref(false);
const query = ref('');
const failed = ref(false);

const zones = computed<string[]>(() => {
    const supportedValuesOf = (Intl as unknown as { supportedValuesOf?: (key: string) => string[] }).supportedValuesOf;
    const all = supportedValuesOf ? supportedValuesOf('timeZone') : FALLBACK_ZONES;
    // Some engines leave 'UTC' out of the list; it is the default zone, so it must stay pickable.
    const withUtc = all.includes('UTC') ? all : ['UTC', ...all];

    return withUtc.includes(timezone.value) ? withUtc : [timezone.value, ...withUtc];
});

const matches = computed(() => {
    const needle = query.value.trim().toLowerCase().replace(/ /g, '_');

    return needle === '' ? zones.value : zones.value.filter((zone) => zone.toLowerCase().includes(needle));
});

function toggle(): void {
    open.value = !open.value;
    query.value = '';
    failed.value = false;
}

/**
 * The store is only updated once the server accepts the zone, so a failed
 * save leaves the clock, the calendar and the scheduler agreeing with the
 * profile instead of showing a zone the server never stored.
 */
async function choose(zone: string): Promise<void> {
    failed.value = false;

    if (zone === timezone.value) {
        open.value = false;

        return;
    }

    try {
        const { data } = await api.put('/profile/timezone', { timezone: zone });
        auth.user = data.user;
        open.value = false;
    } catch {
        failed.value = true;
    }
}
</script>

<template>
    <div class="relative inline-flex flex-col gap-1">
        <button
            type="button"
            :aria-label="t('nav.timezone', { tz: timezone })"
            :aria-expanded="open"
            class="flex items-baseline gap-2 rounded-xl px-2.5 py-2 text-sm focus:outline-none focus:ring-2"
            :class="props.tone === 'nav' ? 'border border-nav-border bg-nav-active text-on-nav focus:ring-nav-muted' : 'border border-border-strong bg-surface text-text focus:ring-primary'"
            @click="toggle"
        >
            <span class="font-medium tabular-nums">{{ time }}</span>
            <span class="truncate text-xs opacity-70">{{ timezone }}</span>
        </button>
        <p v-if="failed" role="alert" class="text-xs text-danger">{{ t('nav.timezoneSaveFailed') }}</p>
        <div
            v-if="open"
            class="absolute bottom-full left-0 z-30 mb-1 flex w-64 max-w-[calc(100vw-2rem)] flex-col gap-2 rounded-xl border border-border-strong bg-surface p-2 shadow-lg"
        >
            <input
                v-model="query"
                type="search"
                :aria-label="t('nav.timezoneSearch')"
                :placeholder="t('nav.timezoneSearch')"
                class="rounded-lg border border-border-strong bg-surface px-2.5 py-1.5 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
            />
            <ul role="listbox" :aria-label="t('nav.timezoneList')" class="max-h-60 overflow-y-auto">
                <li
                    v-for="zone in matches"
                    :key="zone"
                    role="option"
                    :aria-selected="zone === timezone"
                    tabindex="0"
                    class="cursor-pointer rounded-lg px-2.5 py-1.5 text-sm text-text hover:bg-surface-2 focus:bg-surface-2 focus:outline-none"
                    :class="zone === timezone ? 'font-semibold' : ''"
                    @click="choose(zone)"
                    @keydown.enter.prevent="choose(zone)"
                >
                    {{ zone }}
                </li>
            </ul>
        </div>
    </div>
</template>
