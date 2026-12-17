import { utcMinutesToLocal } from './timeSlots';

/** Used when no selected channel has slots to learn from. */
export const DEFAULT_QUICK_TIMES = ['11:00', '15:00', '19:00'];

const QUICK_TIME_COUNT = 3;

const pad = (value: number): string => String(value).padStart(2, '0');

/**
 * The times of day offered as one-click presets next to the date picker: the
 * most frequent local time among the given channels' slots (so a channel
 * that posts at 09:00 on three days offers 09:00 once, ranked by those
 * three), at most three, earliest first. Slots are stored as minutes from
 * Monday 00:00 UTC; each is shown in `timeZone`, the profile zone the date
 * picker itself uses, so "09:00" here is the 09:00 the user will see.
 *
 * With no slots there is nothing to infer from, so the usual 11:00 / 15:00 /
 * 19:00 apply.
 */
export function quickTimes(slotMinutes: number[], timeZone: string): string[] {
    const counts = new Map<string, number>();

    for (const minutes of slotMinutes) {
        const { hour, minute } = utcMinutesToLocal(minutes, timeZone);
        const key = `${pad(hour)}:${pad(minute)}`;
        counts.set(key, (counts.get(key) ?? 0) + 1);
    }

    if (counts.size === 0) {
        return DEFAULT_QUICK_TIMES;
    }

    return [...counts.entries()]
        .sort(([timeA, countA], [timeB, countB]) => countB - countA || timeA.localeCompare(timeB))
        .slice(0, QUICK_TIME_COUNT)
        .map(([time]) => time)
        .sort();
}
