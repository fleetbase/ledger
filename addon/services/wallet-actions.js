import ResourceActionService from '@fleetbase/ember-core/services/resource-action';
import { inject as service } from '@ember/service';
import { registeredPanelTabs } from '../utils/extension-registry';

export default class WalletActionsService extends ResourceActionService {
    @service('universe/menu-service') menuService;

    constructor() {
        super(...arguments);
        this.initialize('ledger-wallet', {
            permissionPrefix: 'ledger',
            mountPrefix: 'console.ledger',
        });
    }

    transition = {
        view: (wallet) => this.transitionTo('payments.wallets.index.details', wallet),
    };

    panel = {
        view: (wallet, options = {}) => {
            return this.resourceContextPanel.open({
                wallet,
                tabs: [
                    { label: this.intl.t('common.overview'), component: 'wallet/details' },
                    { label: this.intl.t('common.transactions'), component: 'wallet/transactions' },
                    ...registeredPanelTabs(this.menuService, 'ledger:component:wallet:details'),
                ],
                ...options,
            });
        },
    };
}
