import { module, test } from 'qunit';
import Service from '@ember/service';
import { setupTest } from 'dummy/tests/helpers';
import { shellState } from '@fleetbase/ember-ui/services/shell';

module('Unit | Controller | billing/invoices/index/details | canvas', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        const self = this;
        this.corrected = [];
        this.went = [];
        this.owner.register(
            'service:invoice-actions',
            class extends Service {
                correct(invoice, ways) {
                    self.corrected.push([invoice, ways]);
                }
            }
        );
        this.owner.register(
            'service:host-router',
            class extends Service {
                transitionTo(...args) {
                    self.went.push(args);
                }
            }
        );
        this.controller = this.owner.lookup('controller:billing/invoices/index/details');
    });

    hooks.afterEach(function () {
        shellState.reset();
    });

    test('it follows the shell', function (assert) {
        assert.false(this.controller.isCanvas);
        shellState.explicitLayout = 'canvas';
        assert.true(this.controller.isCanvas);
    });

    test('Edit opens the form', function (assert) {
        this.controller.model = { id: 'inv_1', status: 'sent' };
        this.controller.editInvoice();
        assert.deepEqual(this.went, [['console.ledger.billing.invoices.index.edit', 'inv_1']]);
    });

    test('correcting offers the form until a payment arrives', function (assert) {
        const open = { id: 'inv_1', status: 'sent', total_amount: 100, balance: 100 };
        this.controller.model = open;
        this.controller.correctInvoice();
        assert.strictEqual(this.corrected[0][0], open);
        assert.strictEqual(this.corrected[0][1].edit, this.controller.editInvoice);

        this.controller.model = { id: 'inv_2', status: 'partial', total_amount: 100, amount_paid: 40, balance: 60 };
        this.controller.correctInvoice();
        assert.strictEqual(this.corrected[1][1].edit, null);
    });
});
