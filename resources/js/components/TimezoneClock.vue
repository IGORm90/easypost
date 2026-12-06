<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useAuthStore } from '../stores/auth';

const props = withDefaults(defineProps<{ tone?: 'default' | 'nav' }>(), { tone: 'default' });

const auth = useAuthStore();

// Display-only on purpose: changing the zone moves every date on the screen
// and the next run of every recurring post, so it lives behind a confirmation
// on the profile page (settings/Profile.vue), not one click away in a sidebar.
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
</script>

<template>
    <div
        class="flex items-baseline gap-2 rounded-xl px-2.5 py-2 text-sm"
        :class="props.tone === 'nav' ? 'border border-nav-border bg-nav-active text-on-nav' : 'border border-border-strong bg-surface text-text'"
    >
        <span class="font-medium tabular-nums">{{ time }}</span>
        <span class="truncate text-xs opacity-70">{{ timezone }}</span>
    </div>
</template>
