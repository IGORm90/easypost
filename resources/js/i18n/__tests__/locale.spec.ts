import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The module builds its i18n instance at import time from whatever is in
// localStorage / navigator.language, so every test re-imports it fresh.
async function loadModule() {
    vi.resetModules();

    return import('../index');
}

function browserLanguage(language: string) {
    vi.spyOn(window.navigator, 'language', 'get').mockReturnValue(language);
}

describe('initial interface language', () => {
    beforeEach(() => {
        localStorage.clear();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        window.history.replaceState({}, '', '/');
    });

    it('uses the visitor\'s saved choice over the browser language', async () => {
        localStorage.setItem('easypost.locale', 'en');
        browserLanguage('ru-RU');

        const { i18n } = await loadModule();

        expect(i18n.global.locale.value).toBe('en');
    });

    it('falls back to the browser language when nothing was chosen', async () => {
        browserLanguage('en-US');

        const { i18n } = await loadModule();

        expect(i18n.global.locale.value).toBe('en');
    });

    it('falls back to ru when the browser language is not supported', async () => {
        browserLanguage('de-DE');

        const { i18n } = await loadModule();

        expect(i18n.global.locale.value).toBe('ru');
    });

    it('ignores a saved value the app has no messages for', async () => {
        localStorage.setItem('easypost.locale', 'de');
        browserLanguage('en-US');

        const { i18n } = await loadModule();

        expect(i18n.global.locale.value).toBe('en');
    });

    it('takes the language a link from the landing page carries when nothing was chosen here', async () => {
        browserLanguage('ru-RU');
        window.history.replaceState({}, '', '/register?lang=en');

        const { i18n } = await loadModule();

        expect(i18n.global.locale.value).toBe('en');
        // Kept, so it survives the SPA navigating on and dropping the query.
        expect(localStorage.getItem('easypost.locale')).toBe('en');
    });

    it('lets a choice already made on this device win over the link', async () => {
        localStorage.setItem('easypost.locale', 'ru');
        window.history.replaceState({}, '', '/register?lang=en');

        const { i18n } = await loadModule();

        expect(i18n.global.locale.value).toBe('ru');
    });

    it('ignores an unsupported language in the link', async () => {
        browserLanguage('en-US');
        window.history.replaceState({}, '', '/register?lang=de');

        const { i18n } = await loadModule();

        expect(i18n.global.locale.value).toBe('en');
    });

    it('survives localStorage throwing', async () => {
        browserLanguage('en-US');
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('blocked');
        });

        const { i18n } = await loadModule();

        expect(i18n.global.locale.value).toBe('en');
    });
});

describe('setLocale', () => {
    beforeEach(() => {
        localStorage.clear();
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('switches the interface and remembers the choice on this device', async () => {
        browserLanguage('ru-RU');
        const { i18n, setLocale } = await loadModule();

        setLocale('en');

        expect(i18n.global.locale.value).toBe('en');
        expect(localStorage.getItem('easypost.locale')).toBe('en');
    });

    it('ignores an unsupported locale', async () => {
        browserLanguage('ru-RU');
        const { i18n, setLocale } = await loadModule();

        setLocale('de');

        expect(i18n.global.locale.value).toBe('ru');
        expect(localStorage.getItem('easypost.locale')).toBeNull();
    });

    it('still switches the interface when localStorage throws on write', async () => {
        browserLanguage('ru-RU');
        const { i18n, setLocale } = await loadModule();
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('quota');
        });

        setLocale('en');

        expect(i18n.global.locale.value).toBe('en');
    });
});

describe('applyUserLocale', () => {
    beforeEach(() => {
        localStorage.clear();
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('lets the profile language win and refreshes the device cache', async () => {
        localStorage.setItem('easypost.locale', 'en');
        const { i18n, applyUserLocale } = await loadModule();

        applyUserLocale('ru');

        expect(i18n.global.locale.value).toBe('ru');
        expect(localStorage.getItem('easypost.locale')).toBe('ru');
    });

    it('ignores null and unknown values', async () => {
        localStorage.setItem('easypost.locale', 'en');
        const { i18n, applyUserLocale } = await loadModule();

        applyUserLocale(null);
        applyUserLocale('de');

        expect(i18n.global.locale.value).toBe('en');
        expect(localStorage.getItem('easypost.locale')).toBe('en');
    });
});
