import { createI18n } from 'vue-i18n';
import ru from './ru.json';
import en from './en.json';

export const SUPPORTED_LOCALES = ['ru', 'en'] as const;
export type SupportedLocale = (typeof SUPPORTED_LOCALES)[number];

// Each language under its own name, the same in every interface language, so
// someone who landed on a language they cannot read can still find theirs.
export const LOCALE_NAMES: Record<SupportedLocale, string> = { ru: 'Русский', en: 'English' };

/**
 * Where this device remembers the interface language. For a guest it is the
 * only store; for a signed-in user it is a cache of `users.locale` (the
 * source of truth), which keeps the first paint, the login screen after a
 * logout and the guest pages in the language the person last used.
 */
const STORAGE_KEY = 'easypost.locale';

function isSupported(locale: unknown): locale is SupportedLocale {
    return typeof locale === 'string' && (SUPPORTED_LOCALES as readonly string[]).includes(locale);
}

// localStorage can throw (private window, blocked site data); the app must
// still render, so every access is guarded and a failure reads as "nothing
// stored".
function readStoredLocale(): SupportedLocale | null {
    try {
        const stored = localStorage.getItem(STORAGE_KEY);

        return isSupported(stored) ? stored : null;
    } catch {
        return null;
    }
}

function storeLocale(locale: SupportedLocale): void {
    try {
        localStorage.setItem(STORAGE_KEY, locale);
    } catch {
        // Not remembering the choice is acceptable; failing to switch is not.
    }
}

// The landing page lives on another host in production, so it cannot share
// this origin's localStorage; its links to the app carry `?lang=xx` instead.
function readLinkedLocale(): SupportedLocale | null {
    try {
        const linked = new URLSearchParams(window.location.search).get('lang');

        return isSupported(linked) ? linked : null;
    } catch {
        return null;
    }
}

function detectLocale(): SupportedLocale {
    const stored = readStoredLocale();

    if (stored !== null) {
        return stored;
    }

    const linked = readLinkedLocale();

    if (linked !== null) {
        // Remembered now: the SPA drops the query on its first navigation.
        storeLocale(linked);

        return linked;
    }

    const browserLocale = navigator.language.slice(0, 2);

    return isSupported(browserLocale) ? browserLocale : 'ru';
}

/**
 * Switches the interface language and remembers it on this device. Used by
 * the language switcher; persisting to the profile for a signed-in user is
 * the caller's job (it needs the network and can fail).
 */
export function setLocale(locale: string): void {
    if (!isSupported(locale)) {
        return;
    }

    i18n.global.locale.value = locale;
    storeLocale(locale);
}

/**
 * Applies the locale the server holds for the signed-in user (see
 * UserResource::locale), called from the auth store whenever session
 * state arrives. The profile is the source of truth for a signed-in user,
 * so it wins over whatever this device had cached, and it refreshes that
 * cache. An unknown value is ignored rather than applied blindly.
 */
export function applyUserLocale(locale: string | null | undefined): void {
    setLocale(locale ?? '');
}

export const i18n = createI18n({
    legacy: false,
    locale: detectLocale(),
    fallbackLocale: 'ru',
    messages: { ru, en },
});
