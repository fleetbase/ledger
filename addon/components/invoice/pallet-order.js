import Component from '@glimmer/component';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';

const NAMESPACE = 'ledger/int/v1';
const INVOICE_ROUTE = 'console.ledger.billing.invoices.index.details';
const TONES = { paid: 'pk-ok', credited: 'pk-neu', part: 'pk-warn', open: 'pk-info' };
const STATUS_TONES = { paid: 'pk-ok', partial: 'pk-warn', overdue: 'pk-crit', sent: 'pk-info', viewed: 'pk-info' };

/**
 * `Invoice::PalletOrder` — Ledger's part of a Pallet sales order, drawn by Pallet in the order's
 * `invoice` slot: the order's invoices and credit notes, and the way to invoice what is not billed yet.
 *
 * Pallet hands over `@subject` (the order, with what Ledger's server added under `ext.ledger`),
 * `@doc` (the order's document), `@host` (Pallet's server, formats and router) and `@kit` (its
 * components). Nothing here needs Pallet to be installed.
 */
export default class InvoicePalletOrderComponent extends Component {
    @tracked busy = false;
    @tracked error = null;
    @tracked made = null;

    get host() {
        return this.args.host;
    }

    get f() {
        return this.host.f;
    }

    get intl() {
        return this.host.intl;
    }

    /** What Ledger knows of the order: from the order itself, or newer from an invoice just made. */
    get ledger() {
        const from = this.args.subject?.ext?.ledger;
        return this.made?.for === this.args.subject?.uuid && this.made.at === from ? this.made.ledger : from;
    }

    get currency() {
        return this.ledger?.currency;
    }

    get badge() {
        const state = this.ledger?.state;
        return TONES[state] ? { text: this.intl.t(`ledger-pallet.state.${state}`), tone: TONES[state] } : null;
    }

    get invoices() {
        const money = (amount, invoice) => this.f.money(amount, invoice.currency ?? this.currency);
        return (this.ledger?.invoices ?? []).map((invoice) => ({
            ...invoice,
            tone: invoice.is_void ? 'pk-neu' : (STATUS_TONES[invoice.status] ?? 'pk-neu'),
            statusText: this.intl.exists(`ledger-pallet.status.${invoice.status}`) ? this.intl.t(`ledger-pallet.status.${invoice.status}`) : String(invoice.status ?? '').replace(/_/g, ' '),
            totalText: money(invoice.total, invoice),
            sums: this.intl.t('ledger-pallet.paid-and-balance', { paid: money(invoice.paid, invoice), balance: money(invoice.balance, invoice) }),
            payUrl: invoice.can_pay ? `${window.location.origin}/~/invoice?id=${invoice.id}` : null,
        }));
    }

    get creditNotes() {
        const money = (amount) => this.f.money(amount, this.currency);
        return (this.ledger?.credit_notes ?? []).map((note) => {
            const parts = [];
            if (note.applied > 0) {
                parts.push(this.intl.t('ledger-pallet.off-invoice', { amount: money(note.applied), invoice: note.invoice }));
            }
            if (note.refund > 0) {
                const key = { refunded: note.refund_method === 'manual' ? 'refunded-by-hand' : 'refunded', failed: 'refund-failed' }[note.refund_status] ?? 'refund-pending';
                parts.push(this.intl.t(`ledger-pallet.${key}`, { amount: money(note.refund) }));
            }
            if (note.kept > 0) {
                parts.push(this.intl.t('ledger-pallet.kept-as-credit', { amount: money(note.kept) }));
            }
            return { ...note, totalText: money(note.total), sums: parts.join(' · '), isFailed: note.refund_status === 'failed' };
        });
    }

    /**
     * What to say while there is no invoice. An order that shipped with none (before Ledger was
     * connected, or while invoicing on shipment was off) is not promised one "when it ships".
     */
    get emptyText() {
        const ledger = this.ledger;
        if (ledger.can_create || !ledger.refusal) {
            if (ledger.has_shipped) {
                return this.intl.t('ledger-pallet.shipped-not-invoiced');
            }
            return this.intl.t(ledger.is_automatic ? 'ledger-pallet.invoiced-when-it-ships' : 'ledger-pallet.not-invoiced');
        }
        return ledger.refusal;
    }

    /** Units that shipped or were ordered and are on no invoice yet, when some of the order is invoiced. */
    get leftText() {
        const left = this.ledger?.uninvoiced;
        return this.invoices.length && left?.total > 0 ? this.intl.t('ledger-pallet.not-invoiced-yet', { amount: this.f.money(left.total, this.currency) }) : null;
    }

    @action async create() {
        if (this.busy) {
            return;
        }
        this.busy = true;
        this.error = null;
        const order = this.args.subject;
        try {
            const response = await this.host.api.within(NAMESPACE).post(`pallet/sales-orders/${order.uuid}/invoice`, {});
            if (!this.isDestroying) {
                this.made = { for: order.uuid, at: order.ext?.ledger, ledger: response.ledger };
            }
            // the order's badges and history follow from its document
            await this.args.doc?.load?.();
        } catch (error) {
            if (!this.isDestroying) {
                this.error = this.host.api.message(error);
            }
        } finally {
            if (!this.isDestroying) {
                this.busy = false;
            }
        }
    }

    @action open(invoiceId) {
        if (invoiceId) {
            this.host.hostRouter.transitionTo(INVOICE_ROUTE, invoiceId);
        }
    }
}
