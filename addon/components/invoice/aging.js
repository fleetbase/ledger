import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { format } from 'date-fns';
import getCurrency from '@fleetbase/ember-ui/utils/get-currency';

/** Minor units as a plain amount for a spreadsheet: whole units for a currency without decimals. */
function majorUnits(value, currency) {
    const data = currency ? getCurrency(String(currency).toUpperCase()) : null;
    return data && !data.decimalSeparator ? String(Math.round(Number(value) || 0)) : ((Number(value) || 0) / 100).toFixed(2);
}

const COLUMNS = ['not_due', 'late_30', 'late_60', 'late_over', 'total'];
const cell = (value) => (/^[=+\-@]/.test(String(value)) ? `"'${value}"` : `"${String(value ?? '').replaceAll('"', '""')}"`);

/**
 * `Invoice::Aging`: what each customer owes, by how late it is, with a statement a press away.
 *
 * - `@reloadOn` anything that changes when the invoices may have.
 */
export default class InvoiceAgingComponent extends Component {
    @service fetch;
    @service intl;
    @service invoiceActions;

    @tracked query = '';
    @tracked found = null;
    @tracked isBroken = false;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task({ restartable: true }) *load() {
        this.isBroken = false;
        try {
            const { customers } = yield this.fetch.get('invoices/aging', {}, { namespace: 'ledger/int/v1' });
            this.found = customers ?? [];
        } catch {
            this.isBroken = true;
        }
    }

    /** An empty list counts as nothing in a template, and nobody owing is an answer. */
    get hasLoaded() {
        return this.found !== null;
    }

    get hasFailed() {
        return !this.found && this.isBroken;
    }

    get heads() {
        return COLUMNS.map((id) => ({ id, label: this.intl.t(`invoice.aging.${id}`) }));
    }

    #cells(row) {
        return COLUMNS.map((id) => ({ id, amount: row[id], isLate: row[id] > 0 && !['not_due', 'total'].includes(id), isTotal: id === 'total' }));
    }

    get rows() {
        const wanted = this.query.trim().toLowerCase();
        return (this.found ?? [])
            .filter((row) => !wanted || (row.customer_name ?? '').toLowerCase().includes(wanted))
            .map((row) => ({ ...row, key: `${row.customer_uuid}|${row.currency}`, cells: this.#cells(row) }));
    }

    /** One line for each currency: they are not added up. */
    get totals() {
        const sums = new Map();
        this.rows.forEach((row) => {
            const sum = sums.get(row.currency) ?? { currency: row.currency, not_due: 0, late_30: 0, late_60: 0, late_over: 0, total: 0 };
            COLUMNS.forEach((id) => (sum[id] += row[id]));
            sums.set(row.currency, sum);
        });
        return [...sums.values()].map((sum) => ({ ...sum, cells: this.#cells(sum) }));
    }

    get hasSeveralCurrencies() {
        return this.totals.length > 1;
    }

    @action search(event) {
        this.query = event.target.value;
    }

    @action reload() {
        this.load.perform();
    }

    /** What is on screen, as a file for a spreadsheet. */
    @action export() {
        const head = [this.intl.t('invoice.canvas.customer'), this.intl.t('invoice.sheet.currency'), ...this.heads.map((column) => column.label)];
        const lines = this.rows.map((row) => [row.customer_name ?? this.intl.t('invoice.todo.no-customer'), row.currency, ...COLUMNS.map((id) => majorUnits(row[id], row.currency))]);
        const url = URL.createObjectURL(new Blob([[head, ...lines].map((line) => line.map(cell).join(',')).join('\n')], { type: 'text/csv' }));
        const link = Object.assign(document.createElement('a'), { href: url, download: `aging-${format(new Date(), 'yyyy-MM-dd')}.csv` });
        link.click();
        URL.revokeObjectURL(url);
    }
}
