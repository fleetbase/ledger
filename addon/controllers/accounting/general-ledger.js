import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';
import { task } from 'ember-concurrency';
import { shellState } from '@fleetbase/ember-ui/services/shell';

const ACCOUNT_TYPES = [
    { label: 'All Types', value: null },
    { label: 'Asset', value: 'asset' },
    { label: 'Liability', value: 'liability' },
    { label: 'Equity', value: 'equity' },
    { label: 'Revenue', value: 'revenue' },
    { label: 'Expense', value: 'expense' },
];

export default class AccountingGeneralLedgerController extends Controller {
    @service fetch;

    @tracked accounts = [];
    @tracked dateRange = null;
    @tracked date_from = null;
    @tracked date_to = null;
    @tracked type = null;

    /**
     * Plain object map of accountId → boolean for expanded state.
     * Tracked so HBS re-renders when it changes.
     */
    @tracked expandedMap = {};

    /** On the canvas: the period preset the period button shows selected (`custom` for typed dates). */
    @tracked preset = null;

    /** On the canvas the report renders in the report window (`Report::Frame`, H6). */
    get isCanvas() {
        return shellState.isCanvas;
    }

    get range() {
        return this.date_from && this.date_to ? { start: this.date_from, end: this.date_to } : null;
    }

    /** Sets the period, `{ start, end }`, and loads the report for it. */
    @action choosePeriod(preset, range) {
        this.preset = preset;
        this.date_from = range?.start ?? null;
        this.date_to = range?.end ?? null;
        this.loadGeneralLedger.perform();
    }

    get accountTypes() {
        return ACCOUNT_TYPES;
    }

    get selectedType() {
        return ACCOUNT_TYPES.find((t) => t.value === this.type) ?? ACCOUNT_TYPES[0];
    }

    get allExpanded() {
        return this.accounts.length > 0 && this.accounts.every((a) => this.expandedMap[a.account.id]);
    }

    @task *loadGeneralLedger() {
        try {
            const params = {};
            if (this.date_from) params.date_from = this.date_from;
            if (this.date_to) params.date_to = this.date_to;
            if (this.type) params.type = this.type;

            const result = yield this.fetch.get('reports/general-ledger', params, { namespace: 'ledger/int/v1' });
            this.accounts = result?.data?.accounts ?? [];
        } catch {
            this.accounts = [];
        }
    }

    @action reload() {
        this.loadGeneralLedger.perform();
    }

    /** The account type `<select>` of the report window (canvas). */
    @action chooseType(event) {
        this.setType(ACCOUNT_TYPES.find((t) => (t.value ?? '') === event.target.value));
    }

    @action setType(option) {
        this.type = option?.value ?? null;
        this.loadGeneralLedger.perform();
    }

    @action onDateRangeChanged({ formattedDate }) {
        if (isArray(formattedDate) && formattedDate.length === 2) {
            this.date_from = formattedDate[0];
            this.date_to = formattedDate[1];
            this.loadGeneralLedger.perform();
        } else if (!formattedDate || formattedDate.length === 0) {
            this.date_from = null;
            this.date_to = null;
            this.loadGeneralLedger.perform();
        }
    }

    @action toggleAccount(accountId) {
        this.expandedMap = {
            ...this.expandedMap,
            [accountId]: !this.expandedMap[accountId],
        };
    }

    @action toggleExpandAll() {
        if (this.allExpanded) {
            this.expandedMap = {};
        } else {
            const map = {};
            this.accounts.forEach((a) => {
                map[a.account.id] = true;
            });
            this.expandedMap = map;
        }
    }
}
