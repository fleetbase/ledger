import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

/** Status pills: sent and viewed are blue, paid green, overdue red, the rest grey. */
export const STATUS_TONES = {
    sent: 'info',
    viewed: 'info',
    partial: 'info',
    paid: 'success',
    overdue: 'danger',
    refunded: 'muted',
    credited: 'muted',
    void: 'muted',
    cancelled: 'muted',
    draft: 'muted',
};

export function statusTone(status) {
    return STATUS_TONES[status] ?? 'muted';
}

/**
 * `Invoice::CanvasList` — the invoices page's list card on the canvas (S4): the
 * period's tiles (outstanding, overdue, paid) over a compact list whose rows open
 * an invoice beside it. The taskbar pages it.
 *
 * - `@invoices` the page of invoices (with `meta` for the pager), `@onPageChange(page)`.
 * - `@query`, `@onSearch(event)`, `@statusLabel`, `@statusItems` search the list and filter it by status.
 * - `@period` `{ start, end, month }` or null for all time: the tiles' Paid follows it.
 */
export default class InvoiceCanvasListComponent extends Component {
    @service fetch;

    constructor() {
        super(...arguments);
        this.loadSummary.perform();
    }

    get rows() {
        return (this.args.invoices ?? []).map((invoice) => ({ invoice, tone: statusTone(invoice.status) }));
    }

    @task({ restartable: true }) *loadSummary() {
        const period = this.args.period;
        const params = period ? { start: period.start, end: period.end } : {};

        try {
            return yield this.fetch.get('invoices/summary', params, { namespace: 'ledger/int/v1' });
        } catch {
            return null;
        }
    }

    get summary() {
        return this.loadSummary.last?.value ?? null;
    }
}
