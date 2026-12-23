import LedgerCustomerComponent from '../../utils/customer-component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { format, isValid } from 'date-fns';

const PAGE_SIZE = 25;
export const UNPAID_STATUSES = ['sent', 'viewed', 'partial', 'overdue'];
const FILTERS = { unpaid: UNPAID_STATUSES.join(','), paid: 'paid', draft: 'draft', all: null };

function shortDate(value) {
    const date = value ? new Date(value) : null;
    return date && isValid(date) ? format(date, 'd MMM yyyy') : null;
}

/** The Invoices tab Ledger adds to a customer in Fleet-Ops: every invoice, or those of one state. */
export default class CustomerInvoicesComponent extends LedgerCustomerComponent {
    @service store;
    @tracked filter = 'all';
    @tracked invoices = [];
    @tracked page = 1;
    @tracked lastPage = 1;

    constructor() {
        super(...arguments);
        this.loadInvoices.perform(1);
    }

    get customer() {
        return this.args.customer ?? this.args.resource;
    }

    get filters() {
        return Object.keys(FILTERS).map((id) => ({ id, isActive: id === this.filter }));
    }

    get rows() {
        return this.invoices.map((invoice) => ({ invoice, issued: shortDate(invoice.date ?? invoice.created_at), due: shortDate(invoice.due_date) }));
    }

    get hasMore() {
        return this.page < this.lastPage;
    }

    @action show(filter) {
        this.filter = filter;
        this.invoices = [];
        this.loadInvoices.perform(1);
    }

    @action reload() {
        this.show(this.filter);
    }

    @action loadMore() {
        this.loadInvoices.perform(this.page + 1);
    }

    @action openInvoice(invoice) {
        this.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', invoice.id);
    }

    @task({ restartable: true }) *loadInvoices(page) {
        const customer = this.customer?.id;
        if (!customer || !this.canList) {
            return;
        }

        const status = FILTERS[this.filter];
        const invoices = yield this.store.query('ledger-invoice', { customer, ...(status ? { status } : {}), limit: PAGE_SIZE, page, sort: '-created_at' });
        this.invoices = page === 1 ? invoices.slice() : [...this.invoices, ...invoices.slice()];
        this.page = page;
        this.lastPage = invoices.meta?.last_page ?? page;
    }
}
