import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { task } from 'ember-concurrency';
import { statusTone } from './canvas-list';

/**
 * `Invoice::DocumentPane` — the open invoice on the canvas (S4): a header (its number,
 * status, customer, what is due, and its actions) over tabs: the document itself on a
 * page, everything recorded about it, its transactions, and what extensions add. An
 * invoice with a template shows the template's rendering; one without shows the
 * built-in layout. The tab stays as another invoice is opened.
 *
 * - `@invoice` the invoice. `@controller` is passed on to extensions' sections.
 * - `@tabs` extensions' tabs: `{ key, label, component, componentParams }`.
 * - `@onEdit()` opens its form, or nothing when it can no longer change.
 * - `@onDownload()`, `@onSend()`, `@onRecordPayment()`, `@moreItems` (ChromeMenu items).
 * - `@sendLabel` the send action's label, or nothing to leave it out.
 * - `@canRecordPayment` whether the invoice takes payments.
 */
export default class InvoiceDocumentPaneComponent extends Component {
    @service fetch;
    @service currentUser;
    @service intl;

    @tracked selected = 'document';

    constructor() {
        super(...arguments);
        this.loadPreview.perform();
    }

    get tone() {
        return statusTone(this.args.invoice?.status);
    }

    get tabs() {
        const own = ['document', 'details', 'transactions'].map((id) => ({ id, label: this.intl.t(`invoice.canvas.tab-${id}`) }));
        const added = (this.args.tabs ?? []).map((tab) => ({ ...tab, id: `extension-${tab.key}` }));

        return [...own, ...added].map((tab) => ({ ...tab, isSelected: tab.id === this.tab }));
    }

    /** The open tab; one its extension took away falls back to the document. */
    get tab() {
        const isAdded = (this.args.tabs ?? []).some((tab) => `extension-${tab.key}` === this.selected);
        return ['document', 'details', 'transactions'].includes(this.selected) || isAdded ? this.selected : 'document';
    }

    get addedTab() {
        return this.tabs.find((tab) => tab.isSelected && tab.component) ?? null;
    }

    @action selectTab(id) {
        this.selected = id;
    }

    /** Arrow keys move along the tabs, as in every tab list. */
    @action onTabKeydown(event) {
        const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
        if (!step) {
            return;
        }
        event.preventDefault();
        const ids = this.tabs.map((tab) => tab.id);
        const next = (ids.indexOf(this.tab) + step + ids.length) % ids.length;
        this.selected = ids[next];
        event.currentTarget.querySelectorAll('[role="tab"]')[next]?.focus();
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
