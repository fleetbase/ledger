import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { shellState } from '@fleetbase/ember-ui/services/shell';

export default class ReportsIndexRoute extends Route {
    @service hostRouter;

    /** On the canvas the reports are one window with a tab per report (H6): it opens on the profit and loss. */
    beforeModel() {
        if (shellState.isCanvas) {
            return this.hostRouter.transitionTo('console.ledger.reports.income-statement');
        }
    }
}
