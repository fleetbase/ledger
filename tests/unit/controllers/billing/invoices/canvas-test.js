import { module, test } from 'qunit';
import Service from '@ember/service';
import { setupTest } from 'dummy/tests/helpers';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import { monthPeriod } from '@fleetbase/ledger-engine/controllers/billing/invoices/index';

class IntlStub extends Service {
    t(key, params) {
        return params ? `${key} ${JSON.stringify(params)}` : key;
    }
}

module('Unit | Controller | billing/invoices/index | canvas (S4)', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.created = 0;
        this.went = [];
        const self = this;
        this.owner.register('service:intl', IntlStub);
        this.owner.register(
            'service:invoice-actions',
            class extends Service {
                queryParamsFor(params) {
                    return params;
                }
                transition = { create: () => self.created++ };
            }
        );
        this.owner.register(
            'service:host-router',
            class extends Service {
                transitionTo(route) {
                    self.went.push(route);
                }
            }
        );
    });

    hooks.afterEach(function () {
        shellState.reset();
    });

    test('a month is its created_at range, its summary dates and its labels', function (assert) {
        const now = new Date(2026, 10, 20);

        assert.deepEqual(monthPeriod(0, now), { id: '2026-11', start: '2026-11-01', end: '2026-11-30', filter: '2026-11-01,2026-11-30 23:59:59', label: 'Nov 2026', month: 'Nov' });
        assert.deepEqual(monthPeriod(11, now).id, '2025-12', 'months back cross the year');
        assert.strictEqual(monthPeriod(9, new Date(2026, 10, 20)).end, '2026-02-28');
        assert.strictEqual(monthPeriod().id.length, 7, 'now by default');
    });

    test('it follows the shell; the pill has List, To do and Aging, and Aging opens the report', function (assert) {
        const controller = this.owner.lookup('controller:billing/invoices/index');
        assert.false(controller.isCanvas);
        shellState.explicitLayout = 'canvas';
        assert.true(controller.isCanvas);

        assert.deepEqual(
            controller.canvasViews.map((view) => view.id),
            ['list', 'todo', 'aging']
        );
        controller.switchView('todo');
        assert.strictEqual(controller.view, 'todo');
        controller.switchView('list');
        assert.strictEqual(controller.view, 'list');
        controller.switchView('aging');
        assert.deepEqual(this.went, ['console.ledger.reports.ar-aging']);

        controller.createInvoice();
        assert.strictEqual(this.created, 1);
    });

    test('the period menu offers six months and all time, and filters the list', function (assert) {
        const controller = this.owner.lookup('controller:billing/invoices/index');
        const thisMonth = monthPeriod(0);

        assert.strictEqual(controller.period, null, 'all time to start');
        assert.strictEqual(controller.periodLabel, 'invoice.canvas.any-date');

        const items = controller.periodItems;
        assert.strictEqual(items.length, 8, 'six months, a separator and all time');
        assert.true(items[6].separator);
        assert.true(items[7].checked);

        controller.page = 4;
        items[0].action();
        assert.strictEqual(controller.created_at, thisMonth.filter);
        assert.strictEqual(controller.page, 1);
        assert.strictEqual(controller.period.id, thisMonth.id);
        assert.strictEqual(controller.periodLabel, thisMonth.label);
        assert.true(controller.periodItems[0].checked);
        assert.false(controller.periodItems[7].checked);

        controller.periodItems[7].action();
        assert.strictEqual(controller.created_at, null);

        controller.created_at = '2020-01-01,2020-02-01';
        assert.strictEqual(controller.period, null, 'a range that is no offered month reads as none');
    });

    test('a figure filters the list, and pressed again shows everything', function (assert) {
        const controller = this.owner.lookup('controller:billing/invoices/index');
        assert.strictEqual(controller.tile, null);

        controller.page = 3;
        controller.selectTile('overdue');
        assert.strictEqual(controller.status, 'overdue');
        assert.strictEqual(controller.tile, 'overdue');
        assert.strictEqual(controller.page, 1);

        controller.selectTile('paid');
        assert.strictEqual(controller.status, null);
        assert.strictEqual(controller.paid_at, monthPeriod(0).filter);
        assert.strictEqual(controller.tile, 'paid');

        controller.selectTile('paid');
        assert.strictEqual(controller.paid_at, null);
        assert.strictEqual(controller.tile, null);
    });
});
