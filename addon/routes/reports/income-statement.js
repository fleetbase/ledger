import Route from '@ember/routing/route';
import { shellState } from '@fleetbase/ember-ui/services/shell';
export default class ReportsIncomeStatementRoute extends Route {
    setupController(controller, model) {
        super.setupController(controller, model);
        // On the canvas `Report::Statement` loads its own periods.
        if (!shellState.isCanvas) {
            controller.loadReport.perform();
        }
    }
}
