import { module, test } from 'qunit';
import Service from '@ember/service';
import { setupTest } from 'dummy/tests/helpers';
import { shellState } from '@fleetbase/ember-ui/services/shell';

class IntlStub extends Service {
    t(key) {
        return key;
    }
}

module('Unit | Controller | billing/invoices/index/details | canvas (S4)', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        const self = this;
        this.downloads = [];
        this.errors = [];
        this.owner.register('service:intl', IntlStub);
        this.owner.register('service:invoice-actions', class extends Service {});
        this.owner.register('service:host-router', class extends Service {});
        this.owner.register(
            'service:notifications',
            class extends Service {
                serverError(error) {
                    self.errors.push(error.message);
                }
            }
        );
        this.owner.register(
            'service:fetch',
            class extends Service {
                async download(url, params, options) {
                    if (self.failDownload) {
                        throw new Error('no pdf');
                    }
                    self.downloads.push([url, options.fileName, options.namespace]);
                }
            }
        );
    });

    hooks.afterEach(function () {
        shellState.reset();
    });

    test('it follows the shell', function (assert) {
        const controller = this.owner.lookup('controller:billing/invoices/index/details');
        assert.false(controller.isCanvas);
        shellState.explicitLayout = 'canvas';
        assert.true(controller.isCanvas);
    });

    test('drafts are sent, open invoices get a reminder and take payments, settled ones neither', function (assert) {
        const controller = this.owner.lookup('controller:billing/invoices/index/details');

        controller.model = { status: 'draft' };
        assert.strictEqual(controller.sendLabel, 'invoice.canvas.send');
        assert.false(controller.canRecordPayment);

        for (const status of ['sent', 'viewed', 'overdue', 'partial']) {
            controller.model = { status };
            assert.strictEqual(controller.sendLabel, 'invoice.canvas.send-reminder', status);
            assert.true(controller.canRecordPayment, status);
        }

        controller.model = { status: 'paid' };
        assert.strictEqual(controller.sendLabel, null);
        assert.false(controller.canRecordPayment);
    });

    test('Edit is a button of its own; More holds the panel menu, less what the header already has', function (assert) {
        const controller = this.owner.lookup('controller:billing/invoices/index/details');

        controller.model = { id: 'inv_1', number: 'INV-1', status: 'sent', template_uuid: 'tpl' };
        const labels = controller.canvasMoreItems.map((item) => item.label ?? (item.separator ? '—' : null));
        assert.deepEqual(labels, ['invoice.actions.void', '—', 'invoice.actions.copy-invoice-url']);

        assert.strictEqual(typeof controller.editInvoice, 'function');

        controller.model = { id: 'inv_2', number: 'INV-2', status: 'void' };
        assert.strictEqual(controller.editInvoice, null);
        assert.deepEqual(
            controller.canvasMoreItems.map((item) => item.label),
            ['invoice.actions.copy-invoice-url'],
            'nothing to void'
        );
    });

    test('sending says who it goes to first, and does not try without an email', async function (assert) {
        const controller = this.owner.lookup('controller:billing/invoices/index/details');
        const asked = [];
        const warned = [];
        let sent = 0;
        Object.defineProperty(controller, 'modalsManager', { value: { confirm: (options) => asked.push(options) } });
        controller.notifications.warning = (message) => warned.push(message);
        controller.sendInvoice = () => sent++;

        controller.model = { number: 'INV-1', status: 'draft', customerName: 'Web Test', customerEmail: null };
        controller.confirmSend();
        assert.deepEqual(warned, ['invoice.canvas.no-email']);
        assert.strictEqual(asked.length, 0);

        controller.model = { number: 'INV-1', status: 'draft', customerEmail: 'a@example.test', balance: 863, currency: 'SGD' };
        controller.confirmSend();
        assert.strictEqual(sent, 0, 'not before it is confirmed');
        await asked[0].confirm({ startLoading() {}, done() {} });
        assert.strictEqual(sent, 1);
    });

    test('Download PDF renders the invoice; a failure says why', async function (assert) {
        const controller = this.owner.lookup('controller:billing/invoices/index/details');

        controller.model = { id: 'inv_1', number: 'INV-1' };
        await controller.downloadPdf();
        controller.model = { id: 'inv_2' };
        await controller.downloadPdf();
        assert.deepEqual(this.downloads, [
            ['invoices/inv_1/render-pdf', 'invoice-INV-1.pdf', 'ledger/int/v1'],
            ['invoices/inv_2/render-pdf', 'invoice-inv_2.pdf', 'ledger/int/v1'],
        ]);

        this.failDownload = true;
        await controller.downloadPdf();
        assert.deepEqual(this.errors, ['no pdf']);
    });
});
