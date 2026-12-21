import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const row = (name, currency, amounts) => ({
    customer_uuid: name,
    customer_name: name,
    customer_email: `${name}@example.com`,
    currency,
    count: 1,
    not_due: 0,
    late_30: 0,
    late_60: 0,
    late_over: 0,
    ...amounts,
});

module('Integration | Component | invoice/aging', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const test = this;
        // Made here: it sets its locale when it is made, which is not allowed halfway a render
        this.owner.lookup('service:intl');
        this.customers = [row('Acme', 'USD', { not_due: 1000, total: 1000 }), row('Birch', 'USD', { late_30: 500, total: 500 }), row('Cedar', 'SGD', { late_over: 700, total: 700 })];
        this.owner.register(
            'service:fetch',
            class extends Service {
                async get() {
                    if (test.fails) {
                        throw new Error('no');
                    }
                    return { customers: test.customers };
                }
            }
        );
        this.owner.register(
            'service:invoice-actions',
            class extends Service {
                sendStatement = (customer) => (test.stated = customer.customer_name);
            }
        );
    });

    test('it lists what each customer owes and adds up each currency by itself', async function (assert) {
        await render(hbs`<Invoice::Aging />`);
        assert.dom('[data-test-aging-row]').exists({ count: 3 });
        assert.dom('tfoot tr').exists({ count: 2 });
        assert.dom('tfoot tr:first-child td:last-of-type').exists();
        assert.true(findAll('tfoot tr')[0].textContent.includes('15.00'), 'USD 10 and 5');
        assert.dom('[data-test-aging-row="Birch"] .ledger-iv-late').exists({ count: 1 }, 'only what is late is red');

        await fillIn('input[type="search"]', 'bir');
        assert.dom('[data-test-aging-row]').exists({ count: 1 });
        await click('[data-test-send-statement]');
        assert.strictEqual(this.stated, 'Birch');

        await fillIn('input[type="search"]', 'nobody');
        assert.dom('[data-test-aging-empty]').exists();
    });

    test('nobody owing and a failure are said', async function (assert) {
        this.customers = [];
        await render(hbs`<Invoice::Aging />`);
        assert.dom('[data-test-aging-empty]').exists();

        this.fails = true;
        await render(hbs`<Invoice::Aging class="again" />`);
        assert.dom('.again button').exists('it can be tried again');
    });
});
