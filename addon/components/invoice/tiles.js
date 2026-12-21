import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * `Invoice::Tiles`: what is owed across every invoice, in five figures over the list. Pressing one
 * filters the list to it; pressing it again shows everything.
 *
 * - `@period` `{ start, end, month }` or null: the Paid figure follows it.
 * - `@selected` the pressed tile's id, `@onSelect(id)`.
 * - `@reloadOn` anything that changes when the figures may have.
 */
export default class InvoiceTilesComponent extends Component {
    @service fetch;
    @service intl;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task({ restartable: true }) *load() {
        const period = this.args.period;
        try {
            return yield this.fetch.get('invoices/summary', period ? { start: period.start, end: period.end } : {}, { namespace: 'ledger/int/v1' });
        } catch {
            return null;
        }
    }

    get summary() {
        return this.load.lastSuccessful?.value ?? null;
    }

    get tiles() {
        const found = this.summary;
        const t = (key, options) => this.intl.t(`invoice.canvas.${key}`, options);
        // The figure adds up one currency; it says so when it leaves some out.
        const others = (id) => found?.other_currencies?.[id.replace('-', '_')] ?? 0;
        const tile = (id, label, amount, count) => ({
            id,
            label,
            amount: amount ?? 0,
            count: count ?? 0,
            note: others(id) ? t('and-others', { count: others(id) }) : null,
            isOn: this.args.selected === id,
            isLate: id === 'overdue' && amount > 0,
        });

        return [
            tile('outstanding', t('outstanding'), found?.outstanding, found?.outstanding_count),
            tile('overdue', t('overdue'), found?.overdue, found?.overdue_count),
            tile('due-soon', t('due-soon'), found?.due_soon, found?.due_soon_count),
            tile('drafts', t('drafts'), found?.drafts, found?.drafts_count),
            tile('paid', this.args.period ? t('paid-in', { month: this.args.period.label }) : t('paid-this-month'), found?.paid, found?.paid_count),
        ];
    }

    @action reload() {
        this.load.perform();
    }
}
