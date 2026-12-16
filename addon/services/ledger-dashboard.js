import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';

function formatDate(date) {
    const year = date.getFullYear();
    const month = `${date.getMonth() + 1}`.padStart(2, '0');
    const day = `${date.getDate()}`.padStart(2, '0');

    return `${year}-${month}-${day}`;
}

export default class LedgerDashboardService extends Service {
    @service fetch;

    @tracked startDate = null;
    @tracked endDate = null;
    @tracked dateRange = null;
    @tracked version = 0;

    subscribers = new Set();

    /** In-flight `reports/dashboard/summary` requests, by their query. */
    summaryRequests = new Map();

    constructor() {
        super(...arguments);
        this.resetPeriod({ notify: false });
    }

    get periodParams() {
        return {
            start_date: this.startDate,
            end_date: this.endDate,
        };
    }

    get walletPeriodParams() {
        return {
            date_from: this.startDate,
            date_to: this.endDate,
        };
    }

    get asOfParams() {
        return {
            as_of_date: this.endDate,
        };
    }

    get periodLabel() {
        return this.startDate && this.endDate ? `${this.startDate} - ${this.endDate}` : 'Month to date';
    }

    get dateRangeValue() {
        return this.startDate && this.endDate ? `${this.startDate},${this.endDate}` : null;
    }

    setDateRange({ formattedDate } = {}) {
        if (Array.isArray(formattedDate) && formattedDate.length === 2) {
            this.setPeriod(formattedDate[0], formattedDate[1]);
            return;
        }

        this.resetPeriod();
    }

    setPeriod(startDate, endDate) {
        this.startDate = startDate;
        this.endDate = endDate;
        this.dateRange = [startDate, endDate];
        this.notify();
    }

    resetPeriod({ notify = true } = {}) {
        const today = new Date();
        const start = new Date(today.getFullYear(), today.getMonth(), 1);

        this.startDate = formatDate(start);
        this.endDate = formatDate(today);
        this.dateRange = [this.startDate, this.endDate];

        if (notify) {
            this.notify();
        }
    }

    /**
     * The dashboard summary for the current period. Every KPI tile reads its metric from
     * this one response, so tiles that load together (the dashboard's first render, a
     * period change) share a single request. Only an in-flight request is shared: a tile
     * that loads after it settled asks again, so it never shows older figures.
     *
     * @return {Promise<Object>}
     */
    loadSummary() {
        const params = this.periodParams;
        const key = JSON.stringify(params);

        if (!this.summaryRequests.has(key)) {
            const request = this.fetch.get('reports/dashboard/summary', params, { namespace: 'ledger/int/v1' }).finally(() => {
                if (this.summaryRequests.get(key) === request) {
                    this.summaryRequests.delete(key);
                }
            });

            this.summaryRequests.set(key, request);
        }

        return this.summaryRequests.get(key);
    }

    subscribe(callback) {
        this.subscribers.add(callback);

        return () => {
            this.subscribers.delete(callback);
        };
    }

    notify() {
        this.version++;
        // A refresh asks for current figures, not a request started before it.
        this.summaryRequests.clear();
        this.subscribers.forEach((callback) => callback(this));
    }
}
