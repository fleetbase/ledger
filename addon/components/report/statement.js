import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';
import { PRESETS, presetRange, comparisonRange, percentChange, formatChange, rangeLabel } from '../../utils/statement-period';

export const COMPARE_MODES = ['previous', 'last-year', 'none'];

const PRESET_LABELS = {
    'this-month': 'This month',
    'last-month': 'Last month',
    'this-quarter': 'This quarter',
    'last-quarter': 'Last quarter',
    'year-to-date': 'Year to date',
    'last-year': 'Last year',
};

const COMPARE_LABELS = { previous: 'Previous period', 'last-year': 'Same period last year', none: 'None' };

const amountOf = (item) => Number(item?.amount ?? item?.balance ?? 0);
const keyOf = (item) => item?.code || item?.id || item?.name;

/**
 * The rows of a profit and loss statement for `current`, with the amounts of
 * `previous` beside them: income lines, total income, expense lines, total
 * expenses and net income. An account in only one of the two periods still
 * gets its row. Expenses that fall are good news, so `isGood` follows that.
 */
export function profitAndLossRows(current, previous = null) {
    const rows = [];
    const section = (title, currentItems = [], previousItems = [], total, previousTotal, kind) => {
        rows.push({ kind: 'section', name: title });

        const previousByKey = new Map((previousItems ?? []).map((item) => [keyOf(item), item]));
        const seen = new Set();
        for (const item of currentItems ?? []) {
            seen.add(keyOf(item));
            rows.push(line(item.name, item.code, amountOf(item), previous ? amountOf(previousByKey.get(keyOf(item))) : null, kind));
        }
        for (const item of previousItems ?? []) {
            if (!seen.has(keyOf(item))) {
                rows.push(line(item.name, item.code, 0, amountOf(item), kind));
            }
        }

        rows.push({ ...line(`Total ${title.toLowerCase()}`, null, Number(total ?? 0), previous ? Number(previousTotal ?? 0) : null, kind), kind: 'subtotal' });
    };

    section('Income', current?.revenues ?? current?.revenue, previous?.revenues ?? previous?.revenue, current?.total_revenue, previous?.total_revenue, 'income');
    section('Expenses', current?.expenses, previous?.expenses, current?.total_expenses, previous?.total_expenses, 'expense');
    rows.push({ ...line('Net income', null, Number(current?.net_income ?? 0), previous ? Number(previous?.net_income ?? 0) : null, 'income'), kind: 'total' });

    return rows;
}

function line(name, code, amount, previousAmount, kind) {
    const change = previousAmount === null ? null : percentChange(amount, previousAmount);
    const up = change !== null && change > 0;
    const down = change !== null && change < 0;
    return {
        kind: 'line',
        name,
        code,
        amount,
        previousAmount,
        change: previousAmount === null ? '' : formatChange(change),
        tone: !up && !down ? 'neutral' : (kind === 'expense' ? down : up) ? 'good' : 'bad',
    };
}

/**
 * `Report::Statement` — the statements on the canvas (H6): one card with the
 * statement tabs, a period picker with presets and what to compare with, and
 * the profit and loss as a table of the period, the comparison period and the
 * change between them.
 */
export default class ReportStatementComponent extends Component {
    @service fetch;
    @service currentUser;

    @tracked preset = 'this-month';
    @tracked compare = 'previous';
    @tracked current = null;
    @tracked previous = null;
    @tracked error = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get today() {
        return this.args.today ?? new Date();
    }

    get period() {
        return presetRange(this.preset, this.today);
    }

    get comparison() {
        return comparisonRange(this.period, this.compare);
    }

    get periodLabel() {
        return rangeLabel(this.period);
    }

    get comparisonLabel() {
        return this.comparison ? rangeLabel(this.comparison) : null;
    }

    get presets() {
        return PRESETS.map((id) => ({ id, label: PRESET_LABELS[id], selected: id === this.preset }));
    }

    get compareModes() {
        return COMPARE_MODES.map((id) => ({ id, label: COMPARE_LABELS[id], selected: id === this.compare }));
    }

    get currency() {
        return this.current?.currency ?? this.currentUser.getCompany?.()?.currency ?? 'USD';
    }

    get rows() {
        return this.current ? profitAndLossRows(this.current, this.comparison ? this.previous : null) : [];
    }

    #get(range) {
        return this.fetch.get('reports/income-statement', { start_date: range.start, end_date: range.end }, { namespace: 'ledger/int/v1' }).then((result) => result?.data ?? null);
    }

    @task({ restartable: true }) *load() {
        this.error = null;
        try {
            const comparison = this.comparison;
            const [current, previous] = yield Promise.all([this.#get(this.period), comparison ? this.#get(comparison) : Promise.resolve(null)]);
            this.current = current;
            this.previous = previous;
        } catch (error) {
            this.current = null;
            this.previous = null;
            this.error = error;
        }
    }

    @action choosePreset(preset, dd) {
        this.preset = preset;
        dd?.actions?.close();
        this.load.perform();
    }

    @action chooseCompare(mode) {
        this.compare = mode;
        this.load.perform();
    }
}
