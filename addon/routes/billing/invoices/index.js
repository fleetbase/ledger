import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class BillingInvoicesIndexRoute extends Route {
    @service store;
    @service accountingSync;

    queryParams = {
        page: { refreshModel: true },
        limit: { refreshModel: true },
        sort: { refreshModel: true },
        query: { refreshModel: true },
        status: { refreshModel: true },
        currency: { refreshModel: true },
        order: { refreshModel: true },
        customer: { refreshModel: true },
        created_at: { refreshModel: true },
        due_date: { refreshModel: true },
        amount: { refreshModel: true },
    };

    /**
     * When an accounting provider is connected, the list and the details under
     * it show each invoice's sync status. Finding out costs one request per
     * session, and none when no provider is installed.
     */
    beforeModel() {
        return this.accountingSync.ready();
    }

    model(params) {
        return this.store.query('ledger-invoice', params);
    }
}
