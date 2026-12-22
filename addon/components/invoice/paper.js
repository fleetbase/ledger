import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { isVoid, itemsOf, longDate, taxLabel } from '../../utils/invoice-state';

/**
 * `Invoice::Paper`: the invoice as its customer gets it when it has no template of its own.
 *
 * - `@invoice` the invoice.
 * - `@company` who it is from, where nobody is signed in.
 * - `@items` its lines, when they are still being written: the figures are then added up here
 *   instead of read from the invoice.
 */
export default class InvoicePaperComponent extends Component {
    @service currentUser;

    get companyName() {
        return this.args.company ?? this.currentUser.companyName ?? null;
    }

    get companyInitials() {
        return (this.companyName ?? '')
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((word) => word.charAt(0).toUpperCase())
            .join('');
    }

    get isLive() {
        return Array.isArray(this.args.items);
    }

    get items() {
        const isLive = this.isLive;
        return (isLive ? this.args.items : itemsOf(this.args.invoice)).map((item) => ({
            item,
            description: item.description,
            quantity: item.quantity,
            unitPrice: isLive ? Math.round(item.computedAmount / Math.max(1, Number(item.quantity) || 1)) : item.unit_price,
            taxRate: Number(item.tax_rate) || 0,
            amount: isLive ? item.computedAmount : item.amount,
            tax: isLive ? item.computedTaxAmount : item.tax_amount,
        }));
    }

    get figures() {
        const invoice = this.args.invoice;
        if (this.isLive) {
            const subtotal = this.items.reduce((sum, item) => sum + item.amount, 0);
            const tax = this.items.reduce((sum, item) => sum + item.tax, 0);
            return { subtotal, tax, total: subtotal + tax, paid: 0, credit: 0, due: subtotal + tax };
        }
        const total = Number(invoice?.total_amount ?? 0);
        const paid = Number(invoice?.amount_paid ?? 0);
        const due = isVoid(invoice) ? 0 : Number(invoice?.balance ?? 0);
        return { subtotal: invoice?.subtotal, tax: invoice?.tax, total, paid, credit: isVoid(invoice) ? 0 : Math.max(0, total - paid - due), due };
    }

    get taxLabel() {
        return taxLabel(this.isLive ? this.args.items : itemsOf(this.args.invoice));
    }

    get issued() {
        return longDate(this.args.invoice?.date);
    }

    get due() {
        return longDate(this.args.invoice?.due_date);
    }

    get stamp() {
        const status = this.args.invoice?.status;
        if (isVoid(this.args.invoice)) {
            return 'Void';
        }
        return { paid: 'Paid', refunded: 'Refunded' }[status] ?? null;
    }
}
