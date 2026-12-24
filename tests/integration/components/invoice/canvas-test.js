import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, findAll, settled, triggerKeyEvent } from '@ember/test-helpers';
import { setComponentTemplate } from '@ember/component';
import templateOnly from '@ember/component/template-only';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import { taskbarState } from '@fleetbase/ember-ui/utils/taskbar';
import { statusTone } from '@fleetbase/ledger-engine/components/invoice/canvas-list';

class StubFetch extends Service {
    calls = [];
    summary = { currency: 'SGD', outstanding: 23201, overdue: 13610, overdue_count: 2, paid: 147325 };
    html = null;
    failure = null;

    async get(url, params) {
        this.calls.push(['get', url, params]);
        if (this.failure) {
            throw this.failure;
        }
        return this.summary;
    }

    async post(url) {
        this.calls.push(['post', url]);
        if (this.failure) {
            throw this.failure;
        }
        return { html: this.html };
    }
}

const invoice = (overrides = {}) => ({
    id: 'inv_1',
    number: 'INV-2026-0412',
    status: 'sent',
    currency: 'SGD',
    customerName: 'Alice Tan',
    order_tracking_number: 'FLE9883231951SG',
    dueDateShort: '15 Dec',
    total_amount: 3161,
    subtotal: 2900,
    tax: 261,
    balance: 3161,
    items: [{ description: 'Last-mile delivery', quantity: 1, unit_price: '1800', amount: '1800' }],
    ...overrides,
});

module('Integration | Component | invoice canvas (S4)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', StubFetch);
        this.fetch = this.owner.lookup('service:fetch');
    });

    hooks.afterEach(function () {
        shellState.reset();
    });

    test('statuses map to tones', function (assert) {
        assert.strictEqual(statusTone('viewed'), 'info');
        assert.strictEqual(statusTone('paid'), 'success');
        assert.strictEqual(statusTone('overdue'), 'danger');
        assert.strictEqual(statusTone('draft'), 'muted');
        assert.strictEqual(statusTone('anything'), 'muted');
    });

    module('the list card', function () {
        test('tiles for the period over rows that open an invoice; the taskbar pages them', async function (assert) {
            const invoices = [invoice(), invoice({ id: 'inv_2', number: 'INV-2026-0410', status: 'overdue', order_tracking_number: null, dueDateShort: null })];
            invoices.meta = { current_page: 1, last_page: 6, total: 41 };
            this.invoices = invoices;
            this.period = { start: '2026-11-01', end: '2026-11-30', month: 'Nov' };
            this.pages = [];
            this.onPage = (page) => this.pages.push(page);
            await render(hbs`<Invoice::CanvasList @invoices={{this.invoices}} @period={{this.period}} @onPageChange={{this.onPage}} />`);

            assert.deepEqual(this.fetch.calls[0], ['get', 'invoices/summary', { start: '2026-11-01', end: '2026-11-30' }]);
            assert.dom('[data-test-invoice-outstanding]').includesText('232.01');
            assert.dom('[data-test-invoice-tiles]').includesText('Overdue · 2');
            assert.dom('[data-test-invoice-paid]').includesText('1,473.25');
            assert.dom('[data-test-invoice-tiles]').includesText('Paid in Nov');

            const rows = findAll('[data-test-invoice-row]');
            assert.strictEqual(rows.length, 2);
            assert.dom(rows[0]).includesText('INV-2026-0412');
            assert.dom(rows[0]).includesText('Alice Tan');
            assert.dom(rows[0]).includesText('FLE9883231951SG');
            assert.dom(rows[0]).includesText('15 Dec');
            assert.dom(rows[0].querySelector('[data-test-invoice-status]')).hasClass('is-info');
            assert.dom(rows[1]).includesText('—', 'no due date');
            assert.dom(rows[1].querySelector('[data-test-invoice-status]')).hasClass('is-danger');

            assert.strictEqual(taskbarState.pager?.meta?.total, 41);
            taskbarState.pager.onPageChange(3);
            assert.deepEqual(this.pages, [3]);

            this.set('period', null);
            await settled();
            assert.deepEqual(this.fetch.calls.at(-1), ['get', 'invoices/summary', {}], 'all time asks without dates');
            assert.dom('[data-test-invoice-tiles]').includesText('Paid');
        });

        test('it searches by number and filters by status', async function (assert) {
            this.ran = [];
            this.search = (event) => this.ran.push(event.target.value);
            this.statuses = [{ label: 'Paid', checked: false, action: () => this.ran.push('paid') }];
            await render(hbs`<Invoice::CanvasList @onSearch={{this.search}} @statusLabel="Any status" @statusItems={{this.statuses}} />`);
            await fillIn('[data-test-invoice-search]', '0412');
            await click('[data-test-invoice-status-filter] .fb-chrome-menu-trigger');
            await click('.fb-chrome-menu-item');
            assert.deepEqual(this.ran, ['0412', 'paid']);
        });

        test('no invoices says so; a failed summary reads as zeros', async function (assert) {
            this.fetch.failure = new Error('offline');
            await render(hbs`<Invoice::CanvasList />`);

            assert.dom('[data-test-invoice-empty]').hasText('No invoices in this period.');
            assert.dom('[data-test-invoice-tiles]').includesText('Overdue · 0');
        });
    });

    module('the document', function (hooks) {
        hooks.beforeEach(function () {
            this.ran = [];
            this.download = () => this.ran.push('download');
            this.send = () => this.ran.push('send');
            this.pay = () => this.ran.push('pay');
            this.edit = () => this.ran.push('edit');
            this.more = [{ label: 'Void', action: () => this.ran.push('void') }];
        });

        test('an invoice without a template is drawn on the page, with its toolbar', async function (assert) {
            this.invoice = invoice({ sentAt: 'Nov 20', viewedAt: 'Nov 21', customerEmail: 'alice@example.com', issuedAt: 'Nov 20, 2026', dueDate: 'Dec 15, 2026' });
            await render(hbs`<Invoice::DocumentPane
                @invoice={{this.invoice}}
                @onDownload={{this.download}}
                @sendLabel="Send reminder"
                @onSend={{this.send}}
                @canRecordPayment={{true}}
                @onRecordPayment={{this.pay}}
                @onEdit={{this.edit}}
                @moreItems={{this.more}}
            />`);

            assert.dom('[data-test-document-number]').hasText('INV-2026-0412');
            assert.dom('[data-test-document-balance]').includesText('31.61');
            assert.dom('[data-test-document-status]').hasText('Sent');
            assert.dom('[data-test-document-sent]').hasText('Sent Nov 20');
            assert.dom('[data-test-document-status]').hasClass('is-info');
            assert.dom('[data-test-document-viewed]').hasText('Viewed Nov 21');
            assert.dom('[data-test-document-download]').doesNotExist('no template, no PDF');
            assert.dom('[data-test-document-paper]').includesText('INV-2026-0412');
            assert.dom('[data-test-document-paper]').includesText('Alice Tan');
            assert.dom('[data-test-document-paper]').includesText('alice@example.com');
            assert.dom('[data-test-document-paper]').includesText('Nov 20, 2026');
            assert.dom('[data-test-document-paper]').includesText('Dec 15, 2026');
            assert.dom('[data-test-document-paid]').doesNotExist('nothing paid');
            assert.dom('[data-test-document-paper]').includesText('FLE9883231951SG');
            assert.dom('[data-test-document-line]').includesText('Last-mile delivery');
            assert.dom('[data-test-document-total]').includesText('31.61');
            assert.strictEqual(this.fetch.calls.length, 0, 'nothing to preview');

            await click('[data-test-document-edit]');
            await click('[data-test-document-send]');
            await click('[data-test-document-record-payment]');
            await click('[data-test-document-more] .fb-chrome-menu-trigger');
            await click('.fb-chrome-menu-item');
            assert.deepEqual(this.ran, ['edit', 'send', 'pay', 'void']);
        });

        test('tabs hold the document, its details, its transactions and what extensions add; arrows move along them', async function (assert) {
            this.invoice = invoice({ notes: 'Leave at reception' });
            this.owner.register('component:test-invoice-tab', setComponentTemplate(hbs`<p data-test-added>{{@invoice.number}}</p>`, templateOnly()));
            this.tabs = [{ key: 'claims', label: 'Claims', component: 'test-invoice-tab' }];
            await render(hbs`<Invoice::DocumentPane @invoice={{this.invoice}} @tabs={{this.tabs}} />`);

            assert.deepEqual(
                findAll('[role="tab"]').map((tab) => tab.textContent.trim()),
                ['Document', 'Details', 'Transactions', 'Claims']
            );
            assert.dom('[data-test-document-edit]').doesNotExist('nothing to edit');

            await click('[data-test-document-tab="details"]');
            assert.dom('[data-test-document-paper]').doesNotExist();
            assert.dom('[role="tabpanel"]').includesText('Leave at reception');

            await triggerKeyEvent('[data-test-document-tab="details"]', 'keydown', 'ArrowRight');
            assert.dom('[data-test-document-tab="transactions"]').isFocused().hasAttribute('aria-selected', 'true');

            await click('[data-test-document-tab="extension-claims"]');
            this.set('invoice', invoice({ id: 'inv_2', number: 'INV-2' }));
            await settled();
            assert.dom('[data-test-document-tab="extension-claims"]').hasAttribute('aria-selected', 'true', 'the tab stays for the next invoice');

            this.set('tabs', []);
            await settled();
            assert.dom('[data-test-document-paper]').exists('its extension gone, back to the document');
        });

        test('an invoice with a template shows its rendering and can be downloaded', async function (assert) {
            this.fetch.html = '<p>Rendered</p>';
            this.invoice = invoice({ template_uuid: 'tpl_1' });
            await render(hbs`<Invoice::DocumentPane @invoice={{this.invoice}} @onDownload={{this.download}} />`);

            assert.deepEqual(this.fetch.calls, [['post', 'invoices/inv_1/preview']]);
            assert.dom('[data-test-document-rendered]').hasAttribute('srcdoc', '<p>Rendered</p>');
            assert.dom('[data-test-document-send]').doesNotExist();
            assert.dom('[data-test-document-record-payment]').doesNotExist();
            assert.dom('[data-test-document-more]').doesNotExist();
            await click('[data-test-document-download]');
            assert.deepEqual(this.ran, ['download']);
        });

        test('a failed or empty rendering falls back to the drawn page', async function (assert) {
            this.fetch.failure = new Error('no template');
            this.invoice = invoice({ template_uuid: 'tpl_1', items: undefined, viewedAt: null });
            await render(hbs`<Invoice::DocumentPane @invoice={{this.invoice}} />`);
            assert.dom('[data-test-document-paper]').exists();
            assert.dom('[data-test-document-line]').doesNotExist();
            assert.dom('[data-test-document-viewed]').doesNotExist();

            this.fetch.failure = null;
            this.fetch.html = null;
            this.set('invoice', invoice({ id: 'inv_9', template_uuid: 'tpl_1', status: 'paid' }));
            await settled();
            assert.dom('[data-test-document-paper]').exists();
            assert.dom('[data-test-document-status]').hasClass('is-success');
        });
    });

    test('the empty pane shows only on the canvas', async function (assert) {
        await render(hbs`<Invoice::CanvasEmpty />`);
        assert.dom('[data-test-invoice-pane-empty]').doesNotExist();

        shellState.explicitLayout = 'canvas';
        await render(hbs`<Invoice::CanvasEmpty />`);
        assert.dom('[data-test-invoice-pane-empty]').hasText('Pick an invoice to see it here.');
    });
});
