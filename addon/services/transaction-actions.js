import ResourceActionService from '@fleetbase/ember-core/services/resource-action';
import { inject as service } from '@ember/service';
import { registeredPanelTabs } from '../utils/extension-registry';

export default class TransactionActionsService extends ResourceActionService {
    @service('universe/menu-service') menuService;

    constructor() {
        super(...arguments);
        this.initialize('ledger-transaction', {
            permissionPrefix: 'ledger',
            mountPrefix: 'console.ledger',
        });
    }

    transition = {
        view: (transaction) => this.transitionTo('payments.transactions.index.details', transaction),
    };

    panel = {
        view: (transaction, options = {}) => {
            return this.resourceContextPanel.open({
                transaction,
                tabs: [{ label: this.intl.t('common.overview'), component: 'transaction/details' }, ...registeredPanelTabs(this.menuService, 'ledger:component:transaction:details')],
                ...options,
            });
        },
    };
}
