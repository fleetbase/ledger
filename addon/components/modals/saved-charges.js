import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const options = { namespace: 'ledger/int/v1' };

/**
 * Charges kept to be put on invoices again.
 *
 * - `@options.lines` the invoice's lines (`{ description, unit_price, tax_rate }`), any of which can be kept.
 * - `@options.currency` the invoice's, `@options.onAdd(charge)` puts one on it.
 */
export default class ModalsSavedChargesComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;

    @tracked charges = [];
    @tracked added = null;
    @tracked hasFailed = false;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task *load() {
        try {
            const { charges } = yield this.fetch.get('invoices/saved-charges', {}, options);
            this.charges = charges ?? [];
        } catch {
            this.hasFailed = true;
        }
    }

    @task({ drop: true }) *save(charges) {
        try {
            const saved = yield this.fetch.post('invoices/saved-charges', { charges }, options);
            this.charges = saved.charges ?? charges;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** One in another currency is another price. */
    get usable() {
        return this.charges.filter((charge) => !charge.currency || charge.currency === this.args.options.currency);
    }

    /** What is on the invoice and not kept yet. */
    get unsaved() {
        const kept = new Set(this.charges.map((charge) => charge.description.toLowerCase()));
        return this.args.options.lines.filter((line) => line.description && line.unit_price > 0 && !kept.has(line.description.toLowerCase()));
    }

    @action add(charge) {
        this.args.options.onAdd(charge);
        this.added = this.intl.t('invoice.charge.added', { name: charge.description });
    }

    @action keep(line) {
        this.save.perform([...this.charges, { ...line, currency: this.args.options.currency }]);
    }

    @action remove(charge) {
        this.save.perform(this.charges.filter((entry) => entry !== charge));
    }
}
