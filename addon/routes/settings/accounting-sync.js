import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { VIEW_PERMISSION } from '../../utils/accounting-sync';

export default class SettingsAccountingSyncRoute extends Route {
    @service abilities;
    @service notifications;
    @service hostRouter;
    @service intl;

    /**
     * What the public OAuth callback sends the browser back with. Read once by
     * the controller, then removed without adding a history entry.
     */
    queryParams = {
        provider: { replace: true },
        status: { replace: true },
        message: { replace: true },
    };

    beforeModel() {
        if (this.abilities.cannot(VIEW_PERMISSION)) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));

            return this.hostRouter.transitionTo('console.ledger');
        }
    }

    setupController(controller) {
        super.setupController(...arguments);
        controller.arrive();
    }
}
