import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';
import { statusTone } from './canvas-list';

/**
 * `Invoice::DocumentPane` — the open invoice on the canvas (S4): a toolbar (its
 * status and when it was sent and viewed, Download PDF, the send or reminder action,
 * Record payment and More) over the invoice itself on a page. An invoice with a
 * template shows the template's rendering; one without shows the built-in layout.
 *
 * - `@invoice` the invoice.
 * - `@onDownload()`, `@onSend()`, `@onRecordPayment()`, `@moreItems` (ChromeMenu items).
 * - `@sendLabel` the send action's label, or nothing to leave it out.
 * - `@canRecordPayment` whether the invoice takes payments.
 */
export default class InvoiceDocumentPaneComponent extends Component {
    @service fetch;
    @service currentUser;

    constructor() {
        super(...arguments);
        this.loadPreview.perform();
    }

    get tone() {
        return statusTone(this.args.invoice?.status);
    }

    get companyName() {
        return this.currentUser.companyName ?? null;
    }

    get companyInitial() {
        return (this.companyName ?? '').trim().charAt(0).toUpperCase();
    }

    get items() {
        return this.args.invoice?.items?.toArray?.() ?? Array.from(this.args.invoice?.items ?? []);
    }

    /** The template's rendering, when the invoice has a template and it renders. */
    get previewHtml() {
        return this.loadPreview.last?.value ?? null;
    }

    @task({ restartable: true }) *loadPreview() {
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
