<script setup lang="ts">
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api/client';
import { LOCALE_NAMES, SUPPORTED_LOCALES, setLocale, type SupportedLocale } from '../i18n';
import { useAuthStore } from '../stores/auth';

// `persist` is off on the landing page: it is served from its own host, which
// has no session, so a profile save from there could only fail.
const props = withDefaults(defineProps<{ tone?: 'default' | 'nav'; persist?: boolean }>(), { tone: 'default', persist: true });

const { t, locale } = useI18n();
const auth = useAuthStore();

const failed = ref(false);

/**
 * The screen switches first and the profile is saved in the background: a
 * signed-in user's profile is the source of truth, so if saving fails the
 * language is rolled back rather than left disagreeing with the profile
 * ("chose Russian, got English again after a reload").
 */
async function change(event: Event): Promise<void> {
    const next = (event.target as HTMLSelectElement).value;
    const previous = locale.value as SupportedLocale;

    failed.value = false;
    setLocale(next);

    if (!props.persist || auth.user === null) {
        return;
    }

    try {
        const { data } = await api.put('/profile/locale', { locale: next });
        auth.user = data.user;
    } catch {
        setLocale(previous);
        failed.value = true;
    }
}
</script>

<template>
    <div class="inline-flex flex-col gap-1">
        <select
            :value="locale"
            :aria-label="t('nav.language')"
            class="rounded-xl px-2.5 py-2 text-sm focus:outline-none focus:ring-2"
            :class="tone === 'nav' ? 'border border-nav-border bg-nav-active text-on-nav focus:ring-nav-muted' : 'border border-border-strong bg-surface text-text focus:ring-primary'"
            @change="change"
        >
            <option v-for="code in SUPPORTED_LOCALES" :key="code" :value="code">{{ LOCALE_NAMES[code] }}</option>
        </select>
        <p v-if="failed" role="alert" class="text-xs text-danger">{{ t('nav.languageSaveFailed') }}</p>
    </div>
</template>
