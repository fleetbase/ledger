import Route from '@ember/routing/route';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import { presetRange } from '../../utils/statement-period';

export default class ReportsWalletSummaryRoute extends Route {
    setupController(controller, model) {
        super.setupController(controller, model);
        // On the canvas the report window opens on this month, as the profit and loss does.
        if (shellState.isCanvas && !controller.range) {
            controller.choosePeriod('this-month', presetRange('this-month'));
            return;
        }
        controller.loadReport.perform();
    }
}
