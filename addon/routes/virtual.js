import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { lookupVirtualMenuItem } from '../utils/extension-registry';

export default class VirtualRoute extends Route {
    @service universe;
    @service('universe/menu-service') menuService;
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    queryParams = {
        view: {
            refreshModel: true,
        },
    };

    model({ section = null, slug }, transition) {
        const view = this.universe.getViewFromTransition(transition);
        return lookupVirtualMenuItem(this.menuService, slug, view, section);
    }

    afterModel(menuItem) {
        // Nothing is registered for this URL.
        if (!menuItem) {
            return this.hostRouter.transitionTo('console.ledger');
        }

        if (menuItem.permission && this.abilities.cannot(menuItem.permission)) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.ledger');
        }
    }
}
