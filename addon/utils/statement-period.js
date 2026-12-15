/**
 * Reporting periods for the statements (H6): presets, the period to compare a
 * range with, and the change between two amounts.
 *
 * Dates are calendar days, `YYYY-MM-DD`, as the report endpoints take them.
 */

const pad = (n) => String(n).padStart(2, '0');

/** A local date as `YYYY-MM-DD`. */
export function isoDay(date) {
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** `YYYY-MM-DD` as a local date at midnight. */
export function parseDay(day) {
    const [year, month, date] = String(day).split('-').map(Number);
    return new Date(year, month - 1, date);
}

const range = (start, end) => ({ start: isoDay(start), end: isoDay(end) });

export const PRESETS = ['this-month', 'last-month', 'this-quarter', 'last-quarter', 'year-to-date', 'last-year'];

/** The range a preset names, as of `today`. */
export function presetRange(preset, today = new Date()) {
    const y = today.getFullYear();
    const m = today.getMonth();
    const quarter = Math.floor(m / 3) * 3;

    switch (preset) {
        case 'last-month':
            return range(new Date(y, m - 1, 1), new Date(y, m, 0));
        case 'this-quarter':
            return range(new Date(y, quarter, 1), new Date(y, quarter + 3, 0));
        case 'last-quarter':
            return range(new Date(y, quarter - 3, 1), new Date(y, quarter, 0));
        case 'year-to-date':
            return range(new Date(y, 0, 1), today);
        case 'last-year':
            return range(new Date(y - 1, 0, 1), new Date(y - 1, 11, 31));
        case 'this-month':
        default:
            return range(new Date(y, m, 1), new Date(y, m + 1, 0));
    }
}

/**
 * The period to compare `{ start, end }` with: `previous`, the same number of
 * days just before it (a whole month compares with the whole month before);
 * `last-year`, the same dates a year earlier; anything else, none.
 */
export function comparisonRange({ start, end }, mode = 'previous') {
    const from = parseDay(start);
    const to = parseDay(end);

    if (mode === 'last-year') {
        return range(new Date(from.getFullYear() - 1, from.getMonth(), from.getDate()), new Date(to.getFullYear() - 1, to.getMonth(), to.getDate()));
    }

    if (mode !== 'previous') {
        return null;
    }

    const wholeMonths = from.getDate() === 1 && new Date(to.getFullYear(), to.getMonth(), to.getDate() + 1).getDate() === 1;
    if (wholeMonths) {
        const months = (to.getFullYear() - from.getFullYear()) * 12 + to.getMonth() - from.getMonth() + 1;
        return range(new Date(from.getFullYear(), from.getMonth() - months, 1), new Date(from.getFullYear(), from.getMonth(), 0));
    }

    const days = Math.round((to - from) / 86400000) + 1;
    return range(new Date(from.getFullYear(), from.getMonth(), from.getDate() - days), new Date(from.getFullYear(), from.getMonth(), from.getDate() - 1));
}

/** The change from `previous` to `current` in percent, or null when there is nothing to compare with. */
export function percentChange(current, previous) {
    const a = Number(current) || 0;
    const b = Number(previous) || 0;
    if (b === 0) {
        return a === 0 ? 0 : null;
    }
    return ((a - b) / Math.abs(b)) * 100;
}

/** `+7.2%`, `−5.0%`, `0.0%`, or `—`. */
export function formatChange(change) {
    if (change === null || change === undefined || Number.isNaN(change)) {
        return '—';
    }
    const fixed = Math.abs(change).toFixed(1);
    if (fixed === '0.0') return '0.0%';
    return `${change > 0 ? '+' : '−'}${fixed}%`;
}

/** A short label for a range: `1 – 31 Oct 2026`, `28 Sep – 4 Oct 2026`, `1 Dec 2025 – 4 Jan 2026`. */
export function rangeLabel({ start, end }, locale = 'en-GB') {
    const from = parseDay(start);
    const to = parseDay(end);
    const day = (d) => d.getDate();
    // Named from a UTC date in UTC: the console may default toLocaleString to UTC, which would read local midnight as the day before.
    const month = (d) => new Date(Date.UTC(d.getFullYear(), d.getMonth(), 15)).toLocaleString(locale, { month: 'short', timeZone: 'UTC' });

    if (from.getFullYear() !== to.getFullYear()) {
        return `${day(from)} ${month(from)} ${from.getFullYear()} – ${day(to)} ${month(to)} ${to.getFullYear()}`;
    }
    if (from.getMonth() !== to.getMonth()) {
        return `${day(from)} ${month(from)} – ${day(to)} ${month(to)} ${to.getFullYear()}`;
    }
    return `${day(from)} – ${day(to)} ${month(to)} ${to.getFullYear()}`;
}

/** Points in time a statement can be taken at (balance sheet, trial balance, AR aging). */
export const AS_OF_PRESETS = ['today', 'end-of-last-month', 'end-of-last-quarter', 'end-of-last-year'];

/** The day an as-of preset names, as of `today`, as `YYYY-MM-DD`. */
export function asOfDay(preset, today = new Date()) {
    const y = today.getFullYear();
    const m = today.getMonth();

    switch (preset) {
        case 'end-of-last-month':
            return isoDay(new Date(y, m, 0));
        case 'end-of-last-quarter':
            return isoDay(new Date(y, Math.floor(m / 3) * 3, 0));
        case 'end-of-last-year':
            return isoDay(new Date(y - 1, 11, 31));
        case 'today':
        default:
            return isoDay(today);
    }
}

/** A day as `4 Oct 2026`. */
export function dayLabel(day, locale = 'en-GB') {
    const date = parseDay(day);
    const month = new Date(Date.UTC(date.getFullYear(), date.getMonth(), 15)).toLocaleString(locale, { month: 'short', timeZone: 'UTC' });
    return `${date.getDate()} ${month} ${date.getFullYear()}`;
}
