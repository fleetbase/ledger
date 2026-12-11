import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { registeredTabs } from '../../../../utils/extension-registry';

export default class PaymentsTransactionsIndexDetailsController extends Controller {
    @service('universe/menu-service') menuService;

    @tracked overlay = null;

    get tabs() {
        return [
            { label: 'Overview', route: 'payments.transactions.index.details.index' },
            ...registeredTabs(this.menuService, 'ledger:component:transaction:details', 'payments.transactions.index.details.virtual'),
        ];
    }

    get actionButtons() {
        return [];
    }
}
