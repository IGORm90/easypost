export interface TimezoneOption {
    zone: string;
    offsetMinutes: number;
    label: string;
}

// Regions in order of popularity. Several zones share an offset (Dubai and
// Tbilisi are both +04:00), and the picker shows one row per offset, so the
// first zone of this list that lands on an offset right now is the one shown.
// The order is therefore the "most popular region" rule. The list is
// deliberately redundant: daylight saving moves a region to another offset, so
// every offset needs a few candidates to be covered all year.
const POPULAR_ZONES = [
    'UTC',
    'Europe/London',
    'Europe/Berlin',
    'Europe/Moscow',
    'America/New_York',
    'America/Los_Angeles',
    'America/Chicago',
    'America/Denver',
    'Asia/Kolkata',
    'Asia/Shanghai',
    'Asia/Tokyo',
    'Asia/Dubai',
    'Asia/Singapore',
    'Asia/Seoul',
    'Asia/Bangkok',
    'Asia/Jakarta',
    'Asia/Karachi',
    'Asia/Almaty',
    'Asia/Dhaka',
    'Asia/Tehran',
    'Asia/Kabul',
    'Asia/Kathmandu',
    'Asia/Yangon',
    'Europe/Istanbul',
    'Europe/Athens',
    'Africa/Cairo',
    'Africa/Lagos',
    'Africa/Nairobi',
    'Africa/Johannesburg',
    'America/Sao_Paulo',
    'America/Argentina/Buenos_Aires',
    'America/Bogota',
    'America/Mexico_City',
    'America/Halifax',
    'America/St_Johns',
    'America/Caracas',
    'America/Anchorage',
    'Pacific/Honolulu',
    'Pacific/Pago_Pago',
    'Pacific/Gambier',
    'Pacific/Marquesas',
    'Atlantic/South_Georgia',
    'Atlantic/Azores',
    'Atlantic/Reykjavik',
    'Australia/Sydney',
    'Australia/Adelaide',
    'Australia/Darwin',
    'Australia/Perth',
    'Australia/Eucla',
    'Australia/Lord_Howe',
    'Pacific/Noumea',
    'Pacific/Auckland',
    'Pacific/Chatham',
    'Pacific/Tongatapu',
    'Pacific/Kiritimati',
];

function offsetMinutes(zone: string, now: Date): number {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: zone,
        hourCycle: 'h23',
        year: 'numeric',
        month: 'numeric',
        day: 'numeric',
        hour: 'numeric',
        minute: 'numeric',
    }).formatToParts(now);
    const get = (type: string): number => Number(parts.find((p) => p.type === type)?.value);
    const local = Date.UTC(get('year'), get('month') - 1, get('day'), get('hour'), get('minute'));

    // Truncate `now` to the minute, as the formatter did, so seconds don't skew the difference.
    return Math.round((local - Math.floor(now.getTime() / 60_000) * 60_000) / 60_000);
}

function formatOffset(minutes: number): string {
    const abs = Math.abs(minutes);

    return `UTC${minutes < 0 ? '-' : '+'}${String(Math.floor(abs / 60)).padStart(2, '0')}:${String(abs % 60).padStart(2, '0')}`;
}

function clock(zone: string, now: Date): string {
    return new Intl.DateTimeFormat('en-GB', { timeZone: zone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(now);
}

/**
 * One option per UTC offset, e.g. "UTC+04:00 17:14 Asia/Tbilisi", sorted by
 * offset. The region shown for an offset is the user's own zone when it sits
 * there (so what they have is never swapped for another region), else the most
 * popular one. Offsets are read at `now`, so daylight saving is respected.
 */
export function timezoneOptions(now: Date, current: string): TimezoneOption[] {
    const byOffset = new Map<number, string>();

    for (const zone of [current, ...POPULAR_ZONES]) {
        let minutes: number;

        try {
            minutes = offsetMinutes(zone, now);
        } catch {
            // The engine doesn't know this identifier; skip it rather than break the picker.
            continue;
        }

        if (!byOffset.has(minutes)) {
            byOffset.set(minutes, zone);
        }
    }

    return [...byOffset.entries()]
        .sort(([a], [b]) => a - b)
        .map(([minutes, zone]) => ({
            zone,
            offsetMinutes: minutes,
            label: `${formatOffset(minutes)} ${clock(zone, now)} ${zone}`,
        }));
}
