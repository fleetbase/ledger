import { tracked } from '@glimmer/tracking';
import { format } from 'date-fns';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';

const ADDRESS = /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/;

/** Whether this can be sent to. */
export function isAddress(value) {
    return ADDRESS.test(String(value ?? '').trim());
}

/** The addresses in "a@x.com, b@y.com". */
export function addressesIn(text) {
    return String(text ?? '')
        .split(/[\s,;]+/)
        .filter(Boolean);
}

const dayOf = (value) => (value ? format(new Date(value), 'd MMMM yyyy') : null);

/**
 * The email an invoice goes out with, as it is being written: an invoice that is out already gets
 * a reminder. Starts as the words most people would send.
 */
export default class InvoiceEmail {
    @tracked to;
    @tracked cc = '';
    @tracked hasCc = false;
    @tracked subject;
    @tracked message;
    @tracked attachPdf = true;
    @tracked savesAddress = true;
    /** Whether reminders follow it, and whether somebody chose that here. */
    @tracked reminds = false;
    @tracked hasChosenReminds = false;
    /** What is wrong with it, once somebody tried to send it. */
    @tracked isChecked = false;
    @tracked error = null;

    constructor(invoice, { intl, company }) {
        const t = (key, options) => intl.t(`invoice.email.${key}`, options);
        this.invoice = invoice;
        this.isReminder = invoice.status !== 'draft';
        this.hadAddress = Boolean(invoice.customerEmail);
        this.to = invoice.customerEmail ?? '';

        const number = invoice.number;
        const amount = formatCurrency(invoice.balance, invoice.currency);
        const due = dayOf(invoice.due_date);
        const isLate = invoice.due_date && new Date(invoice.due_date) < new Date();
        const kind = this.isReminder ? (due ? (isLate ? 'reminder-late' : 'reminder-due') : 'reminder') : due ? 'about-due' : 'about';
        this.subject = t(this.isReminder ? 'reminder-subject' : 'subject', { number, company });
        this.message = [t('hello'), t(kind, { number, amount, due }), `${t('thanks')}\n${company}`].join('\n\n');
    }

    get canRemind() {
        return !this.isReminder && Boolean(this.invoice.due_date);
    }

    get isBadTo() {
        return this.isChecked && !isAddress(this.to);
    }

    get isBadCc() {
        return this.isChecked && !this.isCcFine;
    }

    get isCcFine() {
        return !this.hasCc || addressesIn(this.cc).every(isAddress);
    }

    /** Whether it can go; from now on what is wrong is shown. A test goes to whoever writes it, so it needs no address. */
    check({ isTest = false } = {}) {
        this.isChecked = !isTest;
        return isTest || (isAddress(this.to) && this.isCcFine);
    }

    get payload() {
        return {
            to: this.to.trim() || null,
            cc: this.hasCc ? addressesIn(this.cc) : [],
            subject: this.subject.trim() || null,
            message: this.message.trim() || null,
            attach_pdf: this.attachPdf,
            // Left alone it follows the settings
            ...(this.canRemind && this.hasChosenReminds ? { remind: this.reminds } : {}),
            ...(!this.hadAddress && this.invoice.customer_uuid && this.savesAddress ? { save_email: true } : {}),
        };
    }
}
