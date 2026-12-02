import { format, isToday, isYesterday, differenceInCalendarDays, differenceInMinutes, isValid } from 'date-fns';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';

/**
 * Shared wording for Payments › Driver cash and Payments › Cash desk.
 */

function toDate(value) {
    if (!value) return null;
    const date = value instanceof Date ? value : new Date(value);
    return isValid(date) ? date : null;
}

/** "Today 08:12", "Yesterday", "Mon 30 Nov": since when a driver has held cash. */
export function sinceLabel(value, intl) {
    const date = toDate(value);
    if (!date) return '—';
    if (isToday(date)) return intl.t('driver-cash.today-at', { time: format(date, 'HH:mm') });
    if (isYesterday(date)) return intl.t('driver-cash.yesterday');
    return format(date, 'EEE d MMM');
}

/** "Today 11:20", "Yesterday 17:55", "Tue 18:40", "24 Nov 09:02": when a hand-in happened. */
export function whenLabel(value, intl) {
    const date = toDate(value);
    if (!date) return '—';
    const time = format(date, 'HH:mm');
    if (isToday(date)) return intl.t('driver-cash.today-at', { time });
    if (isYesterday(date)) return intl.t('driver-cash.yesterday-at', { time });
    if (differenceInCalendarDays(new Date(), date) < 7) return `${format(date, 'EEE')} ${time}`;
    return format(date, 'd MMM HH:mm');
}

/** "42 min", "2 h 5 min": how long a hand-in has waited for the depot. */
export function waitedLabel(value, intl) {
    const date = toDate(value);
    if (!date) return null;
    const minutes = Math.max(0, differenceInMinutes(new Date(), date));
    if (minutes < 60) return intl.t('driver-cash.minutes', { count: minutes });
    return intl.t('driver-cash.hours', { hours: Math.floor(minutes / 60), minutes: minutes % 60 });
}

export function money(amount, currency) {
    return formatCurrency(amount ?? 0, currency || 'USD');
}

/** The badge colour for a hand-over status (ember-ui status badges). */
export function statusColour(status) {
    return { waiting: 'yellow', confirmed: 'green', short: 'red', over: 'red', disputed: 'gray' }[status] ?? 'gray';
}

/** `over`, `near` or null for what a driver holds against the organisation's limit. */
export function limitState(settings, holding, currency) {
    const limit = settings?.limit;
    if (!limit || (settings.currency && currency && settings.currency !== currency)) return null;
    if (holding > limit) return 'over';
    return holding * 100 >= limit * (settings.near_limit_percent ?? 90) ? 'near' : null;
}

/** First name, for "Message Sam". */
export function firstName(name) {
    return (
        String(name ?? '')
            .trim()
            .split(/\s+/)[0] || name
    );
}
