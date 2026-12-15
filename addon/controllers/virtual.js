import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { shellState } from '@fleetbase/ember-ui/services/shell';

export default class VirtualController extends Controller {
    @tracked view;
    queryParams = ['view'];

    /** On the canvas an extension's page opens in its own window. */
    get isCanvas() {
        return shellState.isCanvas;
    }
}
