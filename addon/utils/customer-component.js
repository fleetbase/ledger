import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';
import { customerInvoiceSummary } from './customer-invoices';

/**
 * Base of what Ledger adds to a customer's details in Fleet-Ops (see `registerLedgerInCustomers`).
 *
 * These render inside Fleet-Ops: they use its `fleetops-*` classes and ember-ui's components, and
 * inject only services the host shares with every engine. Nothing is drawn without the permission
 * to list invoices.
 */
export default class LedgerCustomerComponent extends Component {
    @service abilities;
    @service fetch;
    @service hostRouter;

    constructor() {
        super(...arguments);
        this.loadSummary.perform();
    }

    get customer() {
        return this.args.resource;
    }

    get canList() {
        return this.abilities.can('ledger list invoice');
    }

    get summary() {
        return this.loadSummary.lastSuccessful?.value ?? null;
    }

    @task({ restartable: true }) *loadSummary() {
        if (!this.customer?.id || !this.canList) {
            return null;
        }

        return yield customerInvoiceSummary(this.fetch, this.customer.id);
    }
}
