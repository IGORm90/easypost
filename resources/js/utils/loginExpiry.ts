/**
 * «Срок входа» (GLOSSARY): the moment a channel's sign-in runs out when
 * only a reconnect can renew it. The API sends `login_expires_at` only for
 * such channels (null for ones the app refreshes silently), so these
 * helpers stay provider-agnostic: no network is ever named here.
 */

const DAY_MS = 24 * 60 * 60 * 1000;

/** How far ahead of expiry the channel card starts warning. */
export const LOGIN_EXPIRY_WARNING_DAYS = 7;

/** Whole days left, a part-day rounded up; null when there is no expiry. */
export function daysUntilLoginExpiry(expiresAt: string | null | undefined, now: Date): number | null {
    if (!expiresAt) {
        return null;
    }

    return Math.ceil((new Date(expiresAt).getTime() - now.getTime()) / DAY_MS);
}

/**
 * Within the warning window and not yet expired. An expired sign-in is
 * not "soon": the backend flags it refresh_needed, and the card's
 * reconnect-needed state takes over from the warning.
 */
export function loginExpiresSoon(expiresAt: string | null | undefined, now: Date): boolean {
    if (!expiresAt) {
        return false;
    }

    const left = new Date(expiresAt).getTime() - now.getTime();

    return left > 0 && left <= LOGIN_EXPIRY_WARNING_DAYS * DAY_MS;
}

/**
 * Whether the sign-in runs out before a post's publish time. False when
 * either is unknown — notably a queued post, whose slot is not chosen
 * until it is saved: guessing would warn about the wrong time.
 */
export function loginExpiresBefore(expiresAt: string | null | undefined, publishAt: string | null | undefined): boolean {
    if (!expiresAt || !publishAt) {
        return false;
    }

    return new Date(expiresAt).getTime() < new Date(publishAt).getTime();
}
