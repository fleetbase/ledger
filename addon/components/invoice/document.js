import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * `Invoice::Document`: the page an invoice's customer gets, on a desk: its template's rendering,
 * or the built-in page (`Invoice::Paper`) without one, or when the template does not render.
 *
 * - `@invoice` the invoice.
 */
export default class InvoiceDocumentComponent extends Component {
    @service fetch;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get html() {
        return this.load.last?.value ?? null;
    }

    @action reload() {
        this.load.perform();
    }

    @task({ restartable: true }) *load() {
        const invoice = this.args.invoice;
        if (!invoice?.template_uuid) {
            return null;
        }
        try {
            const response = yield this.fetch.post(`invoices/${invoice.id}/preview`, {}, { namespace: 'ledger/int/v1' });
            return response?.html ?? null;
        } catch {
            return null;
        }
    }
}
