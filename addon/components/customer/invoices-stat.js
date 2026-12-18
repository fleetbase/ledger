import LedgerCustomerComponent from '../../utils/customer-component';
import { format, isValid, parseISO } from 'date-fns';

/** How many of a customer's invoices are unpaid, among the figures of their details. */
export default class CustomerInvoicesStatComponent extends LedgerCustomerComponent {
    get firstDue() {
        const due = this.summary?.next?.[0]?.due_date;
        const date = due ? parseISO(due) : null;

        return date && isValid(date) ? format(date, 'd MMM') : null;
    }
}
