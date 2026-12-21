import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import { daysLate, daysLeft, lateWords, shortDate } from '../../utils/invoice-state';

/** More than this and the group says how many it leaves out. */
const MOST = 100;

const sumOf = (invoices) => invoices.reduce((sum, invoice) => sum + (Number(invoice.balance) || 0), 0);

/**
 * `Invoice::Todo`: the invoices that need something from you, by what they need. Late ones are
 * chased, drafts are sent, the rest wait for their due date.
 *
 * - `@reloadOn` anything that changes when the invoices may have.
 */
export default class InvoiceTodoComponent extends Component {
    @service store;
    @service intl;
    @service invoiceActions;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task({ restartable: true }) *load() {
        const [open, drafts] = yield Promise.all([
            this.store.query('ledger-invoice', { status: 'sent,viewed,partial,overdue', sort: 'due_date', limit: MOST }),
            this.store.query('ledger-invoice', { status: 'draft', sort: '-created_at', limit: MOST }),
        ]);
        const list = (found) => found.toArray?.() ?? Array.from(found);
        return { open: list(open), drafts: list(drafts), left: Math.max(0, (open.meta?.total ?? 0) - open.length) + Math.max(0, (drafts.meta?.total ?? 0) - drafts.length) };
    }

    get found() {
        return this.load.lastSuccessful?.value ?? null;
    }

    get hasFailed() {
        return !this.found && this.load.last?.isError === true;
    }

    /** "S$414.30 late"; several currencies are not added up. */
    #total(invoices, key) {
        const currencies = new Set(invoices.map((invoice) => invoice.currency));
        return currencies.size === 1 ? this.intl.t(`invoice.todo.${key}-total`, { amount: formatCurrency(sumOf(invoices), [...currencies][0]) }) : this.intl.t(`invoice.todo.${key}-note`);
    }

    get groups() {
        const { open = [], drafts = [] } = this.found ?? {};
        const live = open.filter((invoice) => !['paid', 'void'].includes(invoice.status) && Number(invoice.balance) > 0);
        const late = live.filter((invoice) => daysLate(invoice) > 0);
        const waiting = live.filter((invoice) => daysLate(invoice) === 0);
        const actions = this.invoiceActions;
        const t = (key, options) => this.intl.t(`invoice.todo.${key}`, options);
        const pay = { id: 'pay', label: t('record-payment'), run: actions.recordPayment };

        return [
            {
                id: 'chase',
                title: t('chase'),
                note: this.#total(late, 'chase'),
                rows: late.map((invoice) => ({ invoice, line: lateWords(daysLate(invoice)), actions: [pay, { id: 'remind', label: t('remind'), run: actions.confirmSend }] })),
            },
            {
                id: 'send',
                title: t('send'),
                note: t('send-note'),
                rows: drafts
                    .filter((invoice) => invoice.status === 'draft')
                    .map((invoice) => ({
                        invoice,
                        line: t('draft-since', { date: shortDate(invoice.created_at) }),
                        actions: [
                            { id: 'edit', label: t('edit'), run: actions.transition.edit },
                            { id: 'send', label: t('send'), run: actions.confirmSend },
                        ],
                    })),
            },
            { id: 'wait', title: t('wait'), note: this.#total(waiting, 'wait'), rows: waiting.map((invoice) => ({ invoice, line: this.waitingLine(invoice), actions: [pay] })) },
        ].filter((group) => group.rows.length > 0);
    }

    /** "Due 17 Jan, not opened yet". */
    waitingLine(invoice) {
        const t = (key, options) => this.intl.t(`invoice.todo.${key}`, options);
        const left = daysLeft(invoice);
        const due = left === null ? t('no-due-date') : left === 0 ? t('due-today') : t('due', { date: shortDate(invoice.due_date) });
        if (Number(invoice.amount_paid) > 0) {
            return `${due}, ${t('part-paid', { amount: formatCurrency(invoice.amount_paid, invoice.currency) })}`;
        }
        return `${due}, ${invoice.viewed_at ? t('opened', { date: shortDate(invoice.viewed_at) }) : t('not-opened')}`;
    }

    @action reload() {
        this.load.perform();
    }
}
