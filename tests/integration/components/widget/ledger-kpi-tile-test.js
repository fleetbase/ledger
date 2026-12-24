import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const SUMMARY = {
    data: {
        currency: 'USD',
        metrics: {
            invoices_paid: { label: 'Invoices paid', value: 12, delta_percent: 20 },
            collection_rate: { label: 'Collection rate', value: 85, format: 'percent', delta_percent: -5 },
        },
    },
};

module('Integration | Component | widget/ledger-kpi-tile', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const requests = (this.requests = []);
        this.owner.register(
            'service:fetch',
            class extends Service {
                get(url, params) {
                    requests.push({ url, params });
                    return Promise.resolve(SUMMARY);
                }
            }
        );
    });

    test('tiles rendered together share one summary request', async function (assert) {
        await render(hbs`
            <Widget::LedgerKpiTile data-test-tile="paid" @metric="invoices_paid" @icon="file-invoice" />
            <Widget::LedgerKpiTile data-test-tile="rate" @metric="collection_rate" @icon="percent" />
        `);

        assert.strictEqual(this.requests.length, 1, 'one request for both tiles');
        assert.strictEqual(this.requests[0].url, 'reports/dashboard/summary');
        assert.dom('[data-test-tile="paid"] .ledger-kpi-value').hasText('12');
        assert.dom('[data-test-tile="paid"] .ledger-kpi-delta').hasText('+20%');
        assert.dom('[data-test-tile="rate"] .ledger-kpi-value').hasText('85%');
        assert.dom('[data-test-tile="rate"]').hasClass('ledger-kpi-trend-bad');
    });

    test('a period change reloads every tile with one new request', async function (assert) {
        await render(hbs`
            <Widget::LedgerKpiTile @metric="invoices_paid" @icon="file-invoice" />
            <Widget::LedgerKpiTile @metric="collection_rate" @icon="percent" />
        `);

        this.owner.lookup('service:ledger-dashboard').setPeriod('2026-04-01', '2026-04-30');
        await settled();

        assert.strictEqual(this.requests.length, 2);
        assert.deepEqual(this.requests[1].params, { start_date: '2026-04-01', end_date: '2026-04-30' });
    });

    test('a failed summary shows the error on the tile', async function (assert) {
        this.owner.register(
            'service:fetch',
            class extends Service {
                get() {
                    return Promise.reject(new Error('Summary unavailable'));
                }
            }
        );

        await render(hbs`<Widget::LedgerKpiTile @metric="invoices_paid" @icon="file-invoice" />`);

        assert.dom('.ledger-critical').hasText('Summary unavailable');
    });
});
