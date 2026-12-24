import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task, timeout } from 'ember-concurrency';
import { shortDate } from '../../utils/invoice-state';

/**
 * Delivered orders nobody has billed yet, to pick one or several from. One invoice has one
 * customer and one currency, so the first pick decides which others can join it.
 *
 * - `@options.customer` only this customer's, `@options.currency` only in this currency.
 * - `@options.leaveOut` ids already on the invoice.
 * - `@options.onPick(orders)` told of every change.
 */
export default class ModalsPickOrdersComponent extends Component {
    @service fetch;
    @service intl;
    @service modalsManager;

    @tracked picked = [];
    @tracked found = null;
    @tracked hasFailed = false;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task({ restartable: true }) *load(query = '') {
        if (query) {
            yield timeout(250);
        }
        const { customer } = this.args.options;
        this.hasFailed = false;
        try {
            this.found = yield this.fetch.get('invoices/orders-to-bill', { query, limit: 100, ...(customer ? { customer } : {}) }, { namespace: 'ledger/int/v1' });
        } catch {
            this.found = null;
            this.hasFailed = true;
        }
    }

    get rows() {
        const { leaveOut = [], currency } = this.args.options;
        const first = this.picked[0];
        const picked = new Set(this.picked.map((order) => order.id));
        return (this.found?.orders ?? [])
            .filter((order) => !leaveOut.includes(order.id))
            .map((order) => {
                const isOther = Boolean(first) && (first.customer_uuid !== order.customer_uuid || first.currency !== order.currency);
                return { order, date: shortDate(order.delivered_at), isPicked: picked.has(order.id), isBlocked: isOther || Boolean(currency && currency !== order.currency) };
            });
    }

    @action search(event) {
        this.load.perform(event.target.value.trim());
    }

    @action retry() {
        this.load.perform();
    }

    @action toggle(order) {
        this.picked = this.picked.some((entry) => entry.id === order.id) ? this.picked.filter((entry) => entry.id !== order.id) : [...this.picked, order];
        this.args.options.onPick(this.picked);
        this.modalsManager.setOptions({ acceptButtonText: this.intl.t('invoice.bill.accept', { count: this.picked.length }), acceptButtonDisabled: this.picked.length === 0 });
    }
}
