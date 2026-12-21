import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { getOwner } from '@ember/application';
import { schedule } from '@ember/runloop';
import { task } from 'ember-concurrency';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import lookupResourceView, { mergeHeaderButtons } from '@fleetbase/ember-ui/utils/resource-view';
import {
    canCorrect,
    canEdit,
    canRecordPayment,
    canRemind,
    canSend,
    canVoid,
    daysLate,
    invoiceSteps,
    isOpen,
    isVoid,
    itemsOf,
    longDate,
    methodLabel,
    shortDate,
    shortTime,
    shownStatus,
    taxLabel,
} from '../../utils/invoice-state';

const time = (value) => (value ? new Date(value).getTime() : 0);

/**
 * `Invoice::Sheet`: an invoice on the canvas, on one page: what can be done with it, how far it
 * has come, its lines and what they come to, what was paid and credited, its customer, its order
 * and its facts. The document, the payments and the activity open beside it, one at a time, as do
 * the pages extensions add.
 *
 * - `@invoice` the invoice, `@controller` the details controller (its refunds and corrections).
 */
export default class InvoiceSheetComponent extends Component {
    @service fetch;
    @service store;
    @service intl;
    @service hostRouter;
    @service invoiceActions;
    @service transactionActions;

    /** `document`, `payments`, `activity` or `page:<key>`: what is open beside it. */
    @tracked flyout = null;

    constructor() {
        super(...arguments);
        this.load.perform();

        const pending = this.invoiceActions.pending;
        this.invoiceActions.pending = null;
        if (pending?.id === this.invoice.id && pending.kind === 'correct') {
            schedule('afterRender', this, this.correct);
        }
    }

    get invoice() {
        return this.args.invoice;
    }

    money = (cents) => formatCurrency(cents, this.invoice.currency);

    // ── What the server knows beside the invoice itself ─────────────────────

    @task({ restartable: true }) *load() {
        const options = { namespace: 'ledger/int/v1' };
        const quiet = (request, fallback) => request.catch(() => fallback);
        const [transactions, credits, history, kept] = yield Promise.all([
            quiet(this.fetch.get(`invoices/${this.invoice.id}/transactions`, { limit: 50 }, options), null),
            quiet(this.fetch.get(`invoices/${this.invoice.id}/credit-notes`, {}, options), null),
            quiet(this.fetch.get(`invoices/${this.invoice.id}/activity`, {}, options), null),
            this.invoice.customer_uuid ? quiet(this.fetch.get(`invoices/${this.invoice.id}/kept-credit`, {}, options), null) : null,
        ]);
        return { transactions: transactions?.transactions ?? [], notes: credits?.credit_notes ?? [], history: history?.activity ?? [], kept, hasFailed: transactions === null };
    }

    get found() {
        return this.load.lastSuccessful?.value ?? { transactions: [], notes: [], history: [], kept: null, hasFailed: false };
    }

    @action reload() {
        this.load.perform();
    }

    // ── What can be done ────────────────────────────────────────────────────

    /** The one action this invoice is waiting for goes first; the rest follow. */
    get actionButtons() {
        const invoice = this.invoice;
        const actions = this.invoiceActions;
        const t = (key) => this.intl.t(`invoice.sheet.${key}`);
        const isLate = daysLate(invoice) > 0;
        const send = {
            id: 'send',
            text: t('send'),
            icon: 'paper-plane',
            type: 'primary',
            onClick: () => actions.confirmSend(invoice),
            permission: 'ledger update invoice',
        };
        const remind = { id: 'remind', text: t('remind'), icon: 'bell', onClick: () => actions.confirmSend(invoice), permission: 'ledger update invoice' };
        const pay = { id: 'pay', text: t('record-payment'), icon: 'credit-card', onClick: () => actions.recordPayment(invoice), permission: 'ledger update invoice' };
        const again = {
            id: 'duplicate',
            text: t(isVoid(invoice) || invoice.status === 'refunded' ? 'bill-again' : 'duplicate'),
            icon: 'copy',
            onClick: () => actions.duplicate(invoice),
            permission: 'ledger create invoice',
        };

        const waiting = [];
        if (canSend(invoice)) {
            waiting.push(send);
        }
        if (canRemind(invoice) && isLate) {
            waiting.push(remind);
        }
        if (canRecordPayment(invoice)) {
            waiting.push(pay);
        }
        if (canRemind(invoice) && !isLate) {
            waiting.push(remind);
        }
        if (invoice.status === 'paid' && Number(invoice.amount_paid) > 0) {
            waiting.push({ id: 'receipt', text: t('send-receipt'), icon: 'receipt', onClick: () => actions.sendReceipt(invoice), permission: 'ledger update invoice' });
        }
        if (!isOpen(invoice) && !canSend(invoice)) {
            waiting.push(again);
        }

        const buttons = waiting.map((button, index) => ({ ...button, type: index === 0 ? 'primary' : 'default' }));
        if (canEdit(invoice)) {
            buttons.push({ id: 'edit', text: t('edit'), onClick: this.args.controller.editInvoice, permission: 'ledger update invoice' });
        }
        buttons.push({ id: 'copy-link', icon: 'link', type: 'link', class: 'ledger-iv-icon', helpText: t('copy-link'), onClick: () => actions.copyInvoiceUrl(invoice) });
        buttons.push({ id: 'download', icon: 'download', type: 'link', class: 'ledger-iv-icon', helpText: t('download'), onClick: () => actions.downloadPdf(invoice) });
        buttons.push({ id: 'more', icon: 'ellipsis', type: 'link', helpText: t('more'), items: this.moreItems });

        return mergeHeaderButtons(lookupResourceView(getOwner(this)), 'ledger:invoice:details', buttons, { resource: invoice }, { withMenu: true });
    }

    get moreItems() {
        const invoice = this.invoice;
        const actions = this.invoiceActions;
        const controller = this.args.controller;
        const t = (key) => this.intl.t(`invoice.sheet.${key}`);
        const items = [];

        if (canCorrect(invoice)) {
            items.push({ id: 'correct', text: t('correct'), icon: 'file-circle-minus', fn: this.correct });
        }
        if (controller.canIssueRefund) {
            items.push({ id: 'refund', text: t('refund'), icon: 'undo', fn: controller.issueRefund });
        }
        if (controller.hasRefunds) {
            items.push({ id: 'refunds', text: t('refunds'), icon: 'receipt', fn: controller.viewRefunds });
        }
        if (canSend(invoice)) {
            items.push({ id: 'mark-sent', text: t('mark-sent'), icon: 'check', fn: () => actions.markAsSent(invoice) });
        }
        // On an invoice with nothing left to ask for it is a button already.
        if (isOpen(invoice) || canSend(invoice)) {
            items.push({ id: 'duplicate', text: t('duplicate'), icon: 'copy', fn: () => actions.duplicate(invoice) });
        }
        if (invoice.status === 'partial') {
            items.push({ id: 'receipt', text: t('send-receipt'), icon: 'receipt', fn: () => actions.sendReceipt(invoice) });
        }
        items.push({ id: 'customer-page', text: t('customer-page'), icon: 'arrow-up-right-from-square', fn: () => actions.openCustomerPage(invoice) });
        if (canVoid(invoice)) {
            items.push({ separator: true }, { id: 'void', text: t('void'), icon: 'ban', class: 'ledger-iv-danger', fn: () => actions.voidInvoice(invoice) });
        }
        return items;
    }

    @action correct() {
        return this.args.controller.correctInvoice();
    }

    // ── How far it has come, and what stands in its way ─────────────────────

    get steps() {
        return invoiceSteps(this.invoice, { money: this.money });
    }

    get alerts() {
        return [this.stateAlert, this.creditAlert, this.sendAlert].filter(Boolean);
    }

    get stateAlert() {
        const invoice = this.invoice;
        const t = (key, options) => this.intl.t(`invoice.sheet.${key}`, options);

        if (isVoid(invoice)) {
            const why = invoice.meta?.void_reason;
            const on = shortDate(invoice.meta?.voided_at);
            return { tone: 'muted', icon: 'ban', title: t('void-title'), text: [on ? t('void-on', { date: on }) : null, why && why !== 'user' ? why : null].filter(Boolean).join('. ') };
        }
        if (shownStatus(invoice) === 'overdue' || (daysLate(invoice) > 0 && invoice.status === 'partial')) {
            const reminder = this.found.history.find((entry) => entry.event === 'reminded');
            return {
                tone: 'critical',
                icon: 'triangle-exclamation',
                title: t('late-title', { date: longDate(invoice.due_date), days: daysLate(invoice) }),
                text: reminder ? t('last-reminder', { date: shortDate(reminder.created_at) }) : null,
            };
        }
        return null;
    }

    /** The customer kept credit from another invoice, and this one can use it. */
    get creditAlert() {
        const { kept } = this.found;
        if (!(kept?.usable > 0) || !canRecordPayment(this.invoice)) {
            return null;
        }
        const t = (key, options) => this.intl.t(`invoice.credit.${key}`, options);
        return {
            tone: 'info',
            icon: 'wallet',
            title: t('has', { customer: this.invoice.customerName ?? this.intl.t('invoice.canvas.the-customer'), amount: this.money(kept.available) }),
            text: t('has-note'),
            link: { label: t('use-here', { amount: this.money(kept.usable) }), run: () => this.invoiceActions.useCredit(this.invoice, kept) },
        };
    }

    /** Why it cannot be sent. */
    get sendAlert() {
        const invoice = this.invoice;
        const t = (key, options) => this.intl.t(`invoice.sheet.${key}`, options);
        const customer = invoice.customerName ?? this.intl.t('invoice.canvas.the-customer');

        if (!invoice.customerEmail && (canSend(invoice) || isOpen(invoice))) {
            const hasCustomer = Boolean(invoice.customer_uuid);
            return {
                tone: 'warn',
                icon: 'triangle-exclamation',
                title: hasCustomer ? t('no-email-title', { customer }) : t('no-customer-title'),
                text: hasCustomer ? t('no-email-text') : t('no-customer-text'),
                link: hasCustomer ? { label: t('open-customer'), run: this.openCustomer } : null,
            };
        }
        return null;
    }

    // ── Its lines and figures ───────────────────────────────────────────────

    get items() {
        return itemsOf(this.invoice);
    }

    get figures() {
        const invoice = this.invoice;
        const total = Number(invoice.total_amount ?? 0);
        const paid = Number(invoice.amount_paid ?? 0);
        const owed = isVoid(invoice) ? 0 : Number(invoice.balance ?? 0);
        const back = Number(invoice.meta?.refunded_amount ?? 0);
        const credited = this.found.notes.reduce((sum, note) => sum + (Number(note.applied_amount) || 0), 0);
        const fromCredit = Number(this.found.kept?.used ?? 0);
        return { total, paid, owed, back, credited, fromCredit, hasMore: paid > 0 || credited > 0 || back > 0 };
    }

    get taxLabel() {
        return taxLabel(this.items);
    }

    /** Everything recorded against it, newest first; the money in and out of it is marked. */
    get entries() {
        const transactions = this.found.transactions.map((transaction) => {
            const type = String(transaction.type ?? '');
            const isRefund = type.includes('refund');
            const isPayment = !isRefund && type.includes('payment');
            const how = [
                transaction.gateway && transaction.gateway !== 'manual' ? methodLabel(transaction.gateway) : methodLabel(transaction.payment_method),
                transaction.payment_method_last4,
            ]
                .filter(Boolean)
                .join(' ');
            return {
                key: transaction.uuid ?? transaction.id,
                at: transaction.settled_at ?? transaction.created_at,
                date: shortDate(transaction.settled_at ?? transaction.created_at),
                what: isRefund
                    ? this.intl.t('invoice.sheet.a-refund')
                    : isPayment
                      ? this.intl.t('invoice.sheet.a-payment')
                      : (methodLabel(type) ?? this.intl.t('invoice.sheet.a-transaction')),
                how: [how, isPayment || isRefund ? transaction.reference : transaction.description].filter(Boolean).join(', ') || '—',
                amount: (isRefund ? -1 : 1) * Math.abs(Number(transaction.amount) || 0),
                isMoney: isPayment || isRefund,
                isRefund,
                transaction,
            };
        });
        const notes = this.found.notes.map((note) => ({
            key: note.uuid,
            at: note.created_at ?? note.date,
            date: shortDate(note.created_at ?? note.date) ?? note.date,
            what: note.number,
            how: note.reason || this.intl.t('invoice.sheet.a-credit'),
            amount: -Math.abs(Number(note.total_amount) || 0),
            isMoney: true,
            note,
        }));
        return [...transactions, ...notes].sort((a, b) => time(b.at) - time(a.at));
    }

    get moneyEntries() {
        return this.entries.filter((entry) => entry.isMoney);
    }

    /** The payments' own facts, for the fly-out. */
    get transactionCards() {
        return this.entries
            .filter((entry) => entry.transaction)
            .map((entry) => {
                const { transaction } = entry;
                const t = (key) => this.intl.t(`invoice.sheet.${key}`);
                return {
                    ...entry,
                    facts: [
                        [t('date'), shortTime(entry.at)],
                        [t('method'), methodLabel(transaction.payment_method ?? transaction.gateway)],
                        [t('reference'), transaction.reference ?? transaction.gateway_transaction_id],
                        [t('payer'), transaction.payer_name],
                        [t('status'), methodLabel(transaction.status)],
                        [t('id'), transaction.public_id],
                    ]
                        .filter(([, value]) => value)
                        .map(([label, value]) => ({ label, value })),
                };
            });
    }

    // ── What happened to it ─────────────────────────────────────────────────

    get activity() {
        const invoice = this.invoice;
        const t = (key, options) => this.intl.t(`invoice.activity.${key}`, options);
        const order = invoice.orderTrackingLabel;
        const icons = { reminded: 'bell', sent: 'paper-plane', receipt: 'receipt', statement: 'file-lines', credit_used: 'wallet' };
        const words = { reminded: 'reminded', sent: 'sent-to', receipt: 'receipt', statement: 'statement', marked_sent: 'marked-sent', credit_used: 'credit-used' };
        const emails = this.found.history.map(({ event, to, cc, by, amount, number, created_at: at }) => ({
            id: event,
            icon: icons[event] ?? 'check',
            text: words[event] ? t(words[event], { email: to, number, amount: this.money(amount ?? 0) }) : methodLabel(event),
            at,
            note: [cc?.length ? t('copied', { emails: cc.join(', ') }) : null, by ? t('by', { name: by }) : t('automatic')].filter(Boolean).join(' · '),
        }));
        const happened = [
            { icon: 'plus', text: order ? t('created-from', { order }) : t('created'), at: invoice.created_at },
            // One sent before its emails were kept only has the day it went
            ...(emails.some((entry) => ['sent', 'marked_sent'].includes(entry.id)) ? [] : [{ icon: 'paper-plane', text: t('sent'), at: invoice.sent_at }]),
            ...emails,
            { icon: 'eye', text: t('viewed'), at: invoice.viewed_at },
            { icon: 'ban', text: t('voided'), at: invoice.meta?.voided_at, note: invoice.meta?.void_reason === 'user' ? null : invoice.meta?.void_reason },
            ...this.moneyEntries.map((entry) => ({
                icon: entry.note ? 'file-circle-minus' : entry.isRefund ? 'undo' : 'credit-card',
                text: t(entry.note ? 'credited' : entry.isRefund ? 'refunded' : 'paid', { amount: this.money(Math.abs(entry.amount)), number: entry.what }),
                at: entry.at,
                note: entry.how === '—' ? null : entry.how,
            })),
        ];
        return happened
            .filter((entry) => entry.at)
            .sort((a, b) => time(b.at) - time(a.at))
            .map((entry) => ({ ...entry, when: shortTime(entry.at) }));
    }

    // ── Beside the lines ────────────────────────────────────────────────────

    get facts() {
        const invoice = this.invoice;
        const t = (key) => this.intl.t(`invoice.sheet.${key}`);
        return [
            { label: t('issued'), value: longDate(invoice.date) ?? '—' },
            { label: t('due'), value: longDate(invoice.due_date) ?? t('no-due-date') },
            { label: t('currency'), value: invoice.currency },
            { label: t('template'), value: invoice.templateName ?? t('built-in') },
            { label: t('changed'), value: shortTime(invoice.updated_at) ?? '—' },
        ];
    }

    get isVendor() {
        return String(this.invoice.customer_type ?? this.invoice.customer?.get?.('customer_type') ?? '').endsWith('vendor');
    }

    get customerAddress() {
        return this.invoice.customer?.get?.('address') ?? null;
    }

    @action openCustomer() {
        const id = this.invoice.customer?.get?.('id') ?? this.invoice.customer_uuid;
        return id ? this.hostRouter.transitionTo(`console.fleet-ops.management.${this.isVendor ? 'vendors' : 'customers'}.index.details`, id) : null;
    }

    /** The orders it bills: usually one. */
    get orders() {
        const { orders, orderTrackingLabel, orderRouteIdentifier } = this.invoice;
        return orders?.length > 1 ? orders : orderTrackingLabel ? [{ id: orderRouteIdentifier, label: orderTrackingLabel }] : [];
    }

    @action openOrder(order) {
        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', order.id);
    }

    @action openTransaction(transaction) {
        return this.transactionActions.transition.view(this.store.push(this.store.normalize('ledger-transaction', transaction)));
    }

    // ── What opens beside it ────────────────────────────────────────────────

    get pages() {
        return this.args.controller.extensionPages.map((page) => ({ ...page, id: `page:${page.key}` }));
    }

    get launchers() {
        const own = [
            { id: 'document', icon: 'file-lines' },
            { id: 'payments', icon: 'credit-card' },
            { id: 'activity', icon: 'clock' },
        ].map((entry) => ({ ...entry, label: this.intl.t(`invoice.sheet.${entry.id}`) }));
        return [...own, ...this.pages.map((page) => ({ id: page.id, icon: page.icon ?? 'puzzle-piece', label: page.label }))].map((entry) => ({ ...entry, isOn: entry.id === this.flyout }));
    }

    get openPage() {
        return this.pages.find((page) => page.id === this.flyout) ?? null;
    }

    get canPay() {
        return canRecordPayment(this.invoice);
    }

    @action open(id) {
        this.flyout = this.flyout === id ? null : id;
    }

    @action closeFlyout() {
        this.flyout = null;
    }

    @action recordPayment() {
        return this.invoiceActions.recordPayment(this.invoice);
    }
}
