import { timezoneOptions } from '../timezoneOptions';

// 13:14 UTC on 6 Dec 2026 is 17:14 in Tbilisi (+4, no DST).
const winter = new Date('2026-12-06T13:14:00Z');
const summer = new Date('2026-07-06T13:14:00Z');

it('labels an option as offset, local time and region', () => {
    const options = timezoneOptions(winter, 'Asia/Tbilisi');

    expect(options.find((o) => o.zone === 'Asia/Tbilisi')?.label).toBe('UTC+04:00 17:14 Asia/Tbilisi');
});

it('offers exactly one option per UTC offset', () => {
    for (const now of [winter, summer]) {
        const offsets = timezoneOptions(now, 'UTC').map((o) => o.offsetMinutes);

        expect(new Set(offsets).size).toBe(offsets.length);
    }
});

it('picks the most popular region for an offset the user is not in', () => {
    const zones = timezoneOptions(winter, 'UTC').map((o) => o.zone);

    expect(zones).toContain('Asia/Dubai');
    expect(zones).not.toContain('Asia/Tbilisi');
});

it("shows the user's own zone instead of the popular one at its offset", () => {
    const zones = timezoneOptions(winter, 'Asia/Tbilisi').map((o) => o.zone);

    expect(zones).toContain('Asia/Tbilisi');
    expect(zones).not.toContain('Asia/Dubai');
});

it('sorts by offset and formats negative and half-hour offsets', () => {
    const options = timezoneOptions(winter, 'UTC');
    const offsets = options.map((o) => o.offsetMinutes);

    expect(offsets).toEqual([...offsets].sort((a, b) => a - b));
    expect(options.find((o) => o.zone === 'America/New_York')?.label).toBe('UTC-05:00 08:14 America/New_York');
    expect(options.find((o) => o.zone === 'Asia/Kolkata')?.label).toBe('UTC+05:30 18:44 Asia/Kolkata');
    expect(options.find((o) => o.zone === 'UTC')?.label).toBe('UTC+00:00 13:14 UTC');
});

it('follows daylight saving: the same region has another offset in summer', () => {
    const options = timezoneOptions(summer, 'UTC');

    expect(options.find((o) => o.zone === 'America/New_York')?.label).toBe('UTC-04:00 09:14 America/New_York');
});
