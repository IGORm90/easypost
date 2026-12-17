import { defineStore } from 'pinia';

interface NoticeState {
    /** Already-translated text of the one notice currently on screen; `null` = none. */
    message: string | null;
}

/**
 * A plain, neutral "this is what just happened" notice that has to outlive
 * the screen that caused it — saving a post closes the editor and returns to
 * the calendar, so a message the editor owned would vanish with it.
 * `NoticeToast.vue`, mounted once in `AppLayout.vue`, is the only reader.
 * Not for failures (those stay on the screen that can fix them) and not for
 * plan limits (`limitToast.ts`).
 */
export const useNoticeStore = defineStore('notice', {
    state: (): NoticeState => ({ message: null }),
    actions: {
        show(message: string): void {
            this.message = message;
        },
        dismiss(): void {
            this.message = null;
        },
    },
});
