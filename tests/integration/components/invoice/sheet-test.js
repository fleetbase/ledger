import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const invoice = (overrides = {}) => ({
    id: 'inv_1',
    number: 'INV-2026-0412',
    status: 'sent',
    currency: 'SGD',
    customer_uuid: 'cus_1',
    customerName: 'Alice Tan',
    customerEmail: 'alice@example.test',
    orderTrackingLabel: 'FLE9883231951SG',
    created_at: new Date(2020, 0, 1, 9),
    due_date: new Date(2099, 0, 17),
    total_amount: 3161,
    subtotal: 2900,
    tax: 261,
    amount_paid: 0,
    balance: 3161,
    items: [{ description: 'Last-mile delivery', quantity: 1, unit_price: '2900', amount: '2900', tax_rate: 9, tax_amount: '261' }],
    ...overrides,
});

module('Integration | Component | invoice on the canvas', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const self = this;
        // Made here: it sets its locale when it is made, which is not allowed halfway a render
        this.owner.lookup('service:intl');
        this.transactions = [];
        this.history = [];
        this.summary = { currency: 'SGD', outstanding: 23201, outstanding_count: 4, overdue: 13610, overdue_count: 2, other_currencies: { overdue: 1 } };
        this.sent = [];
        this.owner.register(
            'service:fetch',
            class extends Service {
                async get(url) {
                    if (url === 'invoices/summary') {
                        return self.summary;
                    }
                    if (url.endsWith('/activity')) {
                        return { activity: self.history };
                    }
                    return url.endsWith('/transactions') ? { transactions: self.transactions } : { credit_notes: [] };
                }
            }
        );
        this.owner.register(
            'service:invoice-actions',
            class extends Service {
                pending = null;
                confirmSend = (value) => self.sent.push(value.id);
            }
        );
        this.controller = { extensionPages: [], editInvoice() {}, correctInvoice() {}, canIssueRefund: false, hasRefunds: false };
    });

    test('the sheet shows its lines, what is owed and what can be done', async function (assert) {
        this.invoice = invoice();
        await render(hbs`<Invoice::Sheet @invoice={{this.invoice}} @controller={{this.controller}} />`);

        assert.dom('[data-test-invoice-lines]').includesText('Last-mile delivery');
        assert.dom('.ledger-iv-totals').includesText('31.61');
        assert.dom('.ledger-iv').includesText('Alice Tan');
        assert.dom('.ledger-iv').includesText('FLE9883231951SG', 'the order goes by its tracking number');
        assert.dom('[data-test-invoice-alert]').doesNotExist();
    });

    test('what stands in its way is said, all of it', async function (assert) {
        this.invoice = invoice({ due_date: new Date(2020, 0, 17), customer_uuid: null, customerName: null, customerEmail: null });
        await render(hbs`<Invoice::Sheet @invoice={{this.invoice}} @controller={{this.controller}} />`);

        assert.dom('[data-test-invoice-alert]').exists({ count: 2 }, 'late, and without a customer to remind');
        assert.dom('.ledger-iv-alert.is-critical').exists();
        assert.dom('.ledger-iv-alert.is-warn').exists();
    });

    test('who it was emailed to is kept, and a late one says when it was last reminded', async function (assert) {
        this.history = [
            { id: 'a2', event: 'reminded', to: 'books@example.test', cc: ['boss@example.test'], by: null, created_at: new Date(2020, 0, 20, 9) },
            { id: 'a1', event: 'sent', to: 'alice@example.test', cc: [], by: 'Ada', created_at: new Date(2020, 0, 2, 9) },
        ];
        this.invoice = invoice({ status: 'overdue', sent_at: new Date(2020, 0, 2, 9), due_date: new Date(2020, 0, 17) });
        await render(hbs`<Invoice::Sheet @invoice={{this.invoice}} @controller={{this.controller}} />`);

        assert.dom('.ledger-iv-alert.is-critical').includesText('20 Jan 2020');
        await click('[data-test-invoice-launch="activity"]');
        assert.dom('.ledger-iv-flyout', document).includesText('books@example.test').includesText('boss@example.test').includesText('Ada');
    });

    test('its payments open beside it and close again', async function (assert) {
        this.transactions = [{ uuid: 't1', type: 'invoice_payment', payment_method: 'bank_transfer', amount: 1000, status: 'success', created_at: '2026-12-01T10:00:00Z' }];
        this.invoice = invoice({ status: 'partial', amount_paid: 1000, balance: 2161 });
        await render(hbs`<Invoice::Sheet @invoice={{this.invoice}} @controller={{this.controller}} />`);
        assert.dom('.ledger-iv').includesText('Bank transfer');

        await click('[data-test-invoice-launch="payments"]');
        assert.dom('.ledger-iv-flyout', document).exists();
        await click('[data-test-invoice-launch="payments"]');
        assert.dom('.ledger-iv-flyout', document).doesNotExist();
    });

    test('the figures over the list filter it, and say when a currency is left out', async function (assert) {
        this.picked = [];
        this.pick = (id) => this.picked.push(id);
        await render(hbs`<Invoice::Tiles @selected="overdue" @onSelect={{this.pick}} />`);

        assert.strictEqual(findAll('[data-test-invoice-tile]').length, 5);
        assert.dom('[data-test-invoice-tile="overdue"]').hasAttribute('aria-pressed', 'true').includesText('136.10').includesText('+');
        assert.dom('[data-test-invoice-tile="outstanding"] .ledger-iv-tile-more').doesNotExist();
        await click('[data-test-invoice-tile="drafts"]');
        assert.deepEqual(this.picked, ['drafts']);
    });
});
