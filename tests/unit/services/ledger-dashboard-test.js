import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

/** A fetch service whose requests the test settles by hand. */
class FetchStub extends Service {
    requests = [];
    get(url, params, options) {
        let resolve, reject;
        const promise = new Promise((res, rej) => {
            resolve = res;
            reject = rej;
        });
        this.requests.push({ url, params, options, resolve, reject });
        return promise;
    }
}

function formatDate(date) {
    const year = date.getFullYear();
    const month = `${date.getMonth() + 1}`.padStart(2, '0');
    const day = `${date.getDate()}`.padStart(2, '0');

    return `${year}-${month}-${day}`;
}

module('Unit | Service | ledger-dashboard', function (hooks) {
    setupTest(hooks);

    test('it defaults to month-to-date params', function (assert) {
        const service = this.owner.lookup('service:ledger-dashboard');
        const today = new Date();
        const start = new Date(today.getFullYear(), today.getMonth(), 1);

        assert.deepEqual(service.dateRange, [formatDate(start), formatDate(today)]);
        assert.deepEqual(service.periodParams, {
            start_date: formatDate(start),
            end_date: formatDate(today),
        });
        assert.deepEqual(service.walletPeriodParams, {
            date_from: formatDate(start),
            date_to: formatDate(today),
        });
        assert.deepEqual(service.asOfParams, {
            as_of_date: formatDate(today),
        });
    });

    test('it updates subscribers when the period changes', function (assert) {
        assert.expect(4);

        const service = this.owner.lookup('service:ledger-dashboard');
        const unsubscribe = service.subscribe((dashboard) => {
            assert.strictEqual(dashboard.startDate, '2026-05-01');
            assert.strictEqual(dashboard.endDate, '2026-05-31');
        });

        service.setDateRange({ formattedDate: ['2026-05-01', '2026-05-31'] });

        assert.deepEqual(service.periodParams, {
            start_date: '2026-05-01',
            end_date: '2026-05-31',
        });

        unsubscribe();
        service.setDateRange({ formattedDate: ['2026-04-01', '2026-04-30'] });
        assert.deepEqual(service.periodParams, {
            start_date: '2026-04-01',
            end_date: '2026-04-30',
        });
    });

    module('loadSummary', function (hooks) {
        hooks.beforeEach(function () {
            this.owner.register('service:fetch', FetchStub);
            this.fetch = this.owner.lookup('service:fetch');
            this.service = this.owner.lookup('service:ledger-dashboard');
            this.service.setPeriod('2026-05-01', '2026-05-31');
        });

        test('tiles loading together share one summary request', async function (assert) {
            const first = this.service.loadSummary();
            const second = this.service.loadSummary();

            assert.strictEqual(first, second, 'the in-flight request is shared');
            assert.strictEqual(this.fetch.requests.length, 1);
            assert.deepEqual(this.fetch.requests[0].url, 'reports/dashboard/summary');
            assert.deepEqual(this.fetch.requests[0].params, { start_date: '2026-05-01', end_date: '2026-05-31' });
            assert.deepEqual(this.fetch.requests[0].options, { namespace: 'ledger/int/v1' });

            this.fetch.requests[0].resolve({ data: { metrics: {} } });
            assert.deepEqual(await second, { data: { metrics: {} } });
        });

        test('a tile loading after the request settled asks again', async function (assert) {
            const first = this.service.loadSummary();
            this.fetch.requests[0].resolve({ data: 1 });
            await first;

            const later = this.service.loadSummary();
            assert.notStrictEqual(later, first);
            assert.strictEqual(this.fetch.requests.length, 2, 'settled figures are not reused');
            this.fetch.requests[1].resolve({ data: 2 });
            assert.deepEqual(await later, { data: 2 });
        });

        test('a failed request is not reused', async function (assert) {
            const failing = this.service.loadSummary();
            this.fetch.requests[0].reject(new Error('offline'));
            await assert.rejects(failing, /offline/);

            this.service.loadSummary();
            assert.strictEqual(this.fetch.requests.length, 2);
        });

        test('a period change or refresh starts a new request', async function (assert) {
            const may = this.service.loadSummary();

            this.service.setPeriod('2026-04-01', '2026-04-30');
            const april = this.service.loadSummary();
            assert.notStrictEqual(april, may);
            assert.deepEqual(this.fetch.requests[1].params, { start_date: '2026-04-01', end_date: '2026-04-30' });

            this.service.notify();
            const refreshed = this.service.loadSummary();
            assert.notStrictEqual(refreshed, april, 'a refresh does not reuse a request started before it');
            assert.strictEqual(this.fetch.requests.length, 3);

            // The superseded request settling does not drop the current one.
            this.fetch.requests[1].resolve({ data: 'april' });
            await april;
            assert.strictEqual(this.service.loadSummary(), refreshed);
            assert.strictEqual(this.fetch.requests.length, 3);

            this.fetch.requests.forEach(({ resolve }) => resolve({}));
            await refreshed;
            await may;
        });
    });

    module('the dashboard toggle', function (hooks) {
        hooks.beforeEach(function () {
            const test = this;
            this.shownPeriod = null;
            this.owner.register(
                'service:dashboard',
                class extends Service {
                    get shownPeriod() {
                        return test.shownPeriod;
                    }
                    followPeriod(callback) {
                        test.toggle = callback;
                    }
                }
            );
        });

        test('the widgets follow its period, once per change', function (assert) {
            const today = new Date();
            const daysAgo = (days) => formatDate(new Date(today.getFullYear(), today.getMonth(), today.getDate() - days));
            const service = this.owner.lookup('service:ledger-dashboard');
            let reloads = 0;
            service.subscribe(() => reloads++);

            this.toggle('week');
            assert.deepEqual(service.dateRange, [daysAgo(6), daysAgo(0)]);
            this.toggle('week');
            assert.strictEqual(reloads, 1, 'the same period again does not reload');

            this.toggle('today');
            assert.deepEqual(service.periodParams, { start_date: daysAgo(0), end_date: daysAgo(0) });
            this.toggle('year');
            assert.strictEqual(reloads, 2, 'an unknown period is ignored');
        });

        test('it starts on the period the toggle shows', function (assert) {
            const today = new Date();
            this.shownPeriod = 'month';
            const service = this.owner.lookup('service:ledger-dashboard');

            assert.deepEqual(service.dateRange, [formatDate(new Date(today.getFullYear(), today.getMonth(), today.getDate() - 29)), formatDate(today)]);
        });
    });
});
