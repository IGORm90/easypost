import { daysUntilLoginExpiry, loginExpiresSoon, loginExpiresBefore } from '../loginExpiry';

/*
 * «Срок входа» (GLOSSARY): when a channel's sign-in runs out and only a
 * reconnect renews it. `login_expires_at` is null for channels the app
 * renews silently, so every helper treats null as "nothing to warn about".
 */

const now = new Date('2026-12-24T12:00:00Z');

it('counts whole days left, rounding a part-day up', () => {
    expect(daysUntilLoginExpiry('2026-12-31T12:00:00Z', now)).toBe(7);
    expect(daysUntilLoginExpiry('2026-12-24T13:00:00Z', now)).toBe(1);
    expect(daysUntilLoginExpiry(null, now)).toBeNull();
});

it('calls a sign-in expiring within 7 days "soon", and not one further out', () => {
    expect(loginExpiresSoon('2026-12-31T12:00:00Z', now)).toBe(true);
    expect(loginExpiresSoon('2026-12-31T12:00:01Z', now)).toBe(false);
    expect(loginExpiresSoon('2026-12-24T12:30:00Z', now)).toBe(true);
});

it('does not call an already expired sign-in "soon" — that is the reconnect state, not a warning', () => {
    expect(loginExpiresSoon('2026-12-24T11:59:59Z', now)).toBe(false);
});

it('never warns without an expiry', () => {
    expect(loginExpiresSoon(null, now)).toBe(false);
});

it('tells whether a sign-in runs out before the publish time', () => {
    expect(loginExpiresBefore('2026-12-30T00:00:00Z', '2026-12-31T09:00:00.000Z')).toBe(true);
    expect(loginExpiresBefore('2026-12-30T00:00:00Z', '2026-12-29T09:00:00.000Z')).toBe(false);
});

it('stays silent when either side is unknown — a queued post has no publish time yet', () => {
    expect(loginExpiresBefore(null, '2026-12-31T09:00:00.000Z')).toBe(false);
    expect(loginExpiresBefore('2026-12-30T00:00:00Z', null)).toBe(false);
});
