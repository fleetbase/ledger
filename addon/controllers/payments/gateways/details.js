import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { registeredTabs } from '../../../utils/extension-registry';

export default class PaymentsGatewaysDetailsController extends Controller {
    @service('universe/menu-service') menuService;
    @service notifications;
    @service modalsManager;
    @service hostRouter;
    @service events;

    @tracked overlay = null;

    get tabs() {
        const currentRouteName = this.hostRouter.currentRouteName;
        const isCurrentRoute = (route) => currentRouteName === route || currentRouteName?.endsWith(`.${route}`);

        return [
            { label: 'Overview', route: 'payments.gateways.details.index' },
            { label: 'Setup', route: 'payments.gateways.details.setup' },
            { label: 'Diagnostics', route: 'payments.gateways.details.diagnostics' },
            { label: 'Transactions', route: 'payments.gateways.details.webhooks' },
            ...this.registeredTabs,
        ].map((tab) => ({
            models: [],
            query: {},
            ...tab,
            active: isCurrentRoute(tab.route) && (!tab.models?.length || this.hostRouter.currentRoute?.params?.slug === tab.slug),
        }));
    }

    /**
     * Tabs other extensions registered in `ledger:component:gateway:details`.
     * They share the `virtual` route, which takes the tab's slug (and its view, if it has one).
     */
    get registeredTabs() {
        return registeredTabs(this.menuService, 'ledger:component:gateway:details', 'payments.gateways.details.virtual').map((tab) => ({
            ...tab,
            label: tab.label ?? tab.title,
            models: tab.route === 'payments.gateways.details.virtual' ? [tab.slug] : [],
            query: tab.view ? { view: tab.view } : {},
        }));
    }

    get isTransactionsTab() {
        const currentRouteName = this.hostRouter.currentRouteName;

        return currentRouteName === 'payments.gateways.details.webhooks' || currentRouteName?.endsWith('.payments.gateways.details.webhooks');
    }

    get actionButtons() {
        return [
            { id: 'edit-gateway', label: 'Edit', icon: 'pencil', helpText: 'Edit this payment gateway configuration.', onClick: this.editGateway },
            {
                id: 'delete-gateway',
                label: 'Delete',
                icon: 'trash',
                type: 'danger',
                helpText: 'Permanently remove this payment gateway. This cannot be undone.',
                onClick: this.deleteGateway,
            },
        ];
    }

    get driverIcon() {
        return (
            {
                taler: 'wallet',
                stripe: 'credit-card',
                cash: 'money-bill-wave',
                qpay: 'qrcode',
            }[this.model?.driver] ?? 'plug'
        );
    }

    get statusLabel() {
        return this.model?.status === 'active' ? 'Active' : 'Inactive';
    }

    @action editGateway() {
        const gateway = this.model;
        this.hostRouter.transitionTo('console.ledger.payments.gateways.edit', gateway);
    }

    @action async deleteGateway() {
        const gateway = this.model;
        this.modalsManager.confirm({
            title: `Delete Gateway ${gateway.name}?`,
            body: 'This action cannot be undone.',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await gateway.destroyRecord();
                    this.events.trackResourceDeleted(gateway);
                    this.notifications.success('Gateway deleted.');
                    this.hostRouter.transitionTo('console.ledger.payments.gateways.index');
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }
}
