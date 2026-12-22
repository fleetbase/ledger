import { differenceInCalendarDays, format, isValid } from 'date-fns';

/** Out and not yet settled. */
export const OPEN_STATUSES = ['sent', 'viewed', 'partial', 'overdue'];
const CLOSED_STATUSES = ['paid', 'credited', 'refunded', 'refund_pending', 'partial_refund_pending', 'void', 'voided', 'cancelled', 'canceled'];
const VOID_STATUSES = ['void', 'voided', 'cancelled', 'canceled'];

const LABELS = {
    draft: 'Draft',
    sent: 'Sent',
    viewed: 'Viewed',
    partial: 'Part paid',
    overdue: 'Overdue',
    paid: 'Paid',
    credited: 'Credited',
    partial_refund_pending: 'Part refund pending',
    refund_pending: 'Refund pending',
    refunded: 'Refunded',
    void: 'Void',
    voided: 'Void',
    cancelled: 'Cancelled',
    canceled: 'Cancelled',
};
const TONES = { sent: 'info', viewed: 'info', partial: 'warn', partial_refund_pending: 'warn', refund_pending: 'warn', paid: 'ok', overdue: 'critical' };

/** The statuses to filter by, in the order an invoice goes through them. */
export const STATUS_OPTIONS = ['draft', 'sent', 'viewed', 'partial', 'overdue', 'paid', 'credited', 'partial_refund_pending', 'refund_pending', 'refunded', 'void', 'cancelled'].map(
    (value) => ({ value, label: LABELS[value] })
);

const dateOf = (value) => {
    if (!value) {
        return null;
    }
    const date = value instanceof Date ? value : new Date(value);
    return isValid(date) ? date : null;
};

/** "17 Jan", with the year when it is not this one. */
export function shortDate(value, now = new Date()) {
    const date = dateOf(value);
    if (!date) {
        return null;
    }
    return format(date, date.getFullYear() === now.getFullYear() ? 'd MMM' : 'd MMM yyyy');
}

/** "18 Dec, 09:12". */
export function shortTime(value, now = new Date()) {
    const date = dateOf(value);
    return date ? `${shortDate(date, now)}, ${format(date, 'HH:mm')}` : null;
}

/** "18 Dec 2026". */
export function longDate(value) {
    const date = dateOf(value);
    return date ? format(date, 'd MMM yyyy') : null;
}

export function isOpen(invoice) {
    return OPEN_STATUSES.includes(invoice?.status);
}

export function isVoid(invoice) {
    return VOID_STATUSES.includes(invoice?.status);
}

/** Whole days past the due date of an invoice still asking for money; 0 when it is not late. */
export function daysLate(invoice, now = new Date()) {
    const due = dateOf(invoice?.due_date);
    return due && isOpen(invoice) ? Math.max(0, differenceInCalendarDays(now, due)) : 0;
}

/** Whole days until it is due, or null without a due date. */
export function daysLeft(invoice, now = new Date()) {
    const due = dateOf(invoice?.due_date);
    return due ? differenceInCalendarDays(due, now) : null;
}

/** A sent or opened invoice past its due date reads Overdue, before the nightly job says so. */
export function shownStatus(invoice, now = new Date()) {
    const status = invoice?.status ?? 'draft';
    return ['sent', 'viewed'].includes(status) && daysLate(invoice, now) > 0 ? 'overdue' : status;
}

export function statusLabel(status) {
    return LABELS[status] ?? String(status ?? '').replaceAll('_', ' ');
}

export function statusTone(status) {
    return TONES[status] ?? 'muted';
}

/** `{ status, label, tone }` of the invoice's pill. */
export function statusPill(invoice, now = new Date()) {
    const status = shownStatus(invoice, now);
    return { status, label: statusLabel(status), tone: statusTone(status) };
}

/** What the list's Due column says: "17 Jan", or "5 Dec, 16 days late". */
export function dueLine(invoice, now = new Date()) {
    const late = daysLate(invoice, now);
    const due = shortDate(invoice?.due_date, now);
    return { text: due && late ? `${due}, ${lateWords(late)}` : due, isLate: late > 0 };
}

export function lateWords(days) {
    return `${days} ${days === 1 ? 'day' : 'days'} late`;
}

/** Money received, or a credit against it: the lines can no longer change underneath it. */
export function hasPayments(invoice) {
    const paid = Number(invoice?.amount_paid ?? 0);
    return paid > 0 || (isOpen(invoice) && Number(invoice.total_amount ?? 0) - Number(invoice.balance ?? 0) > 0);
}

/** Until a payment arrives an invoice can be changed; after that it is corrected. */
export function canEdit(invoice) {
    return Boolean(invoice) && !CLOSED_STATUSES.includes(invoice.status) && !hasPayments(invoice);
}

export function canRecordPayment(invoice) {
    return isOpen(invoice) && Number(invoice?.balance ?? 0) > 0;
}

export function canSend(invoice) {
    return invoice?.status === 'draft';
}

export function canRemind(invoice) {
    return isOpen(invoice) && Number(invoice?.balance ?? 0) > 0;
}

/** Voiding is for an invoice without money or credit against it; the server refuses the rest. */
export function canVoid(invoice) {
    return Boolean(invoice) && !CLOSED_STATUSES.includes(invoice.status) && !hasPayments(invoice);
}

/** Issued and not void: what is wrong with it is put right with a credit note, a refund or a void. */
export function canCorrect(invoice) {
    return Boolean(invoice) && !['draft', 'credited', 'refunded', ...VOID_STATUSES].includes(invoice.status);
}

/**
 * The line under the invoice's actions: created, sent, viewed, paid, each `done`, `now`, `late`
 * or `next`, with what is known of when.
 */
export function invoiceSteps(invoice, { money = (cents) => String(cents), now = new Date() } = {}) {
    const status = invoice?.status ?? 'draft';
    const late = daysLate(invoice, now);
    const paid = Number(invoice?.amount_paid ?? 0);
    const isRefunded = status === 'refunded';
    const isSettled = ['paid', 'refunded', 'refund_pending', 'partial_refund_pending', 'credited'].includes(status);
    const stopped = isVoid(invoice);
    const isSent = Boolean(invoice?.sent_at) || (status !== 'draft' && !stopped);
    const isViewed = Boolean(invoice?.viewed_at) || status === 'viewed';
    const due = shortDate(invoice?.due_date, now);

    let last = { state: 'next', note: isSent && due && !stopped ? `Due ${due}` : null };
    if (isSettled) {
        last = { state: 'done', note: shortDate(invoice?.paid_at, now) };
    } else if (late) {
        last = { state: 'late', note: lateWords(late) };
    } else if (paid > 0) {
        last = { state: 'now', note: `${money(paid)} so far` };
    }

    const steps = [
        { id: 'created', label: 'Created', state: 'done', note: shortTime(invoice?.created_at, now) },
        { id: 'sent', label: 'Sent', state: isSent ? 'done' : 'next', note: shortTime(invoice?.sent_at, now) },
        { id: 'viewed', label: 'Viewed', state: isViewed ? 'done' : 'next', note: shortTime(invoice?.viewed_at, now) ?? (isSent && !stopped && !isSettled ? 'Not yet' : null) },
        { id: 'paid', label: isRefunded ? 'Refunded' : status === 'credited' ? 'Credited' : 'Paid', ...last },
    ];

    // The furthest step reached is where it is now, unless the money says something louder.
    if (!stopped && !['late', 'now', 'done'].includes(last.state)) {
        const reached = steps.filter((step) => step.state === 'done').at(-1);
        reached.state = 'now';
    }

    return steps;
}

/** The invoice's lines, in the order they were written. */
export function itemsOf(invoice) {
    return invoice?.items?.toArray?.() ?? Array.from(invoice?.items ?? []);
}

/** The tax row's name: "Tax 9%" when every taxed line has the same rate, else "Tax". */
export function taxLabel(items) {
    const rates = [...new Set(items.map((item) => Number(item.tax_rate) || 0).filter(Boolean))];
    return rates.length === 1 ? `Tax ${rates[0]}%` : 'Tax';
}

/** "Bank transfer" for `bank_transfer`. */
export function methodLabel(method) {
    const words = String(method ?? '')
        .replaceAll('_', ' ')
        .trim();
    return words ? words.charAt(0).toUpperCase() + words.slice(1) : null;
}
