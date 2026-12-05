import { module, test } from 'qunit';
import { profitAndLossRows } from '@fleetbase/ledger-engine/components/report/statement';

const current = {
    revenues: [{ code: 'SALES', name: 'Sales', amount: 120 }],
    expenses: [
        { code: 'FUEL', name: 'Fuel', amount: 40 },
        { code: 'NEW', name: 'New cost', amount: 5 },
    ],
    total_revenue: 120,
    total_expenses: 45,
    net_income: 75,
};

const previous = {
    revenues: [
        { code: 'SALES', name: 'Sales', amount: 100 },
        { code: 'OLD', name: 'Old income', amount: 10 },
    ],
    expenses: [{ code: 'FUEL', name: 'Fuel', amount: 50 }],
    total_revenue: 110,
    total_expenses: 50,
    net_income: 60,
};

module('Unit | Component | report/statement (H6)', function () {
    test('profit and loss rows: sections, lines, totals and net income', function (assert) {
        const rows = profitAndLossRows(current, previous);
        assert.deepEqual(
            rows.map((row) => `${row.kind}:${row.name}`),
            ['section:Income', 'line:Sales', 'line:Old income', 'subtotal:Total income', 'section:Expenses', 'line:Fuel', 'line:New cost', 'subtotal:Total expenses', 'total:Net income']
        );

        const byName = Object.fromEntries(rows.map((row) => [row.name, row]));
        assert.strictEqual(byName.Sales.change, '+20.0%');
        assert.strictEqual(byName.Sales.tone, 'good', 'income up is good');
        assert.strictEqual(byName['Old income'].amount, 0, 'an account only in the comparison still gets its row');
        assert.strictEqual(byName.Fuel.change, '−20.0%');
        assert.strictEqual(byName.Fuel.tone, 'good', 'expenses down are good');
        assert.strictEqual(byName['New cost'].change, '—', 'nothing to compare with');
        assert.strictEqual(byName['Net income'].previousAmount, 60);
    });

    test('without a comparison, no previous amounts or change', function (assert) {
        const rows = profitAndLossRows(current);
        const sales = rows.find((row) => row.name === 'Sales');
        assert.strictEqual(sales.previousAmount, null);
        assert.strictEqual(sales.change, '');
        assert.strictEqual(sales.tone, 'neutral');
    });
});
