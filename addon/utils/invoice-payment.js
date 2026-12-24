import { tracked } from '@glimmer/tracking';

/** A payment as it is being written down, against what the invoice still asks for. */
export default class InvoicePayment {
    @tracked amount;
    /** Whether the customer is emailed a receipt for it. */
    @tracked emailsReceipt;
    /** What stopped it from being recorded. */
    @tracked error = null;

    constructor(invoice) {
        this.invoice = invoice;
        this.amount = Number(invoice.balance ?? 0);
        this.canEmail = Boolean(invoice.customerEmail);
        this.emailsReceipt = this.canEmail;
    }

    get owed() {
        return Number(this.invoice.balance ?? 0);
    }

    get left() {
        return this.owed - (Number(this.amount) || 0);
    }

    get isTooMuch() {
        return this.left < 0;
    }

    get over() {
        return Math.abs(this.left);
    }

    get isReady() {
        return Number(this.amount) > 0 && !this.isTooMuch;
    }
}
