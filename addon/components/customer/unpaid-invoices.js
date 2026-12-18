import LedgerCustomerComponent from '../../utils/customer-component';
import { action } from '@ember/object';
import { format, isValid, parseISO } from 'date-fns';

/** The overview's block of a customer's unpaid invoices, the first due on top. */
export default class CustomerUnpaidInvoicesComponent extends LedgerCustomerComponent {
    get invoices() {
        return (this.summary?.next ?? []).map((invoice) => {
            const date = invoice.due_date ? parseISO(invoice.due_date) : null;
            return { ...invoice, due: date && isValid(date) ? format(date, 'd MMM') : null };
        });
    }

    @action openInvoice(invoice) {
        this.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', invoice.id);
    }

    @action openAll() {
        this.hostRouter.transitionTo('console.fleet-ops.management.customers.index.details.virtual', this.customer.public_id, 'invoices');
    }
}
