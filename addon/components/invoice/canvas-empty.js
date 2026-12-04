import Component from '@glimmer/component';
import { shellState } from '@fleetbase/ember-ui/services/shell';

/** `Invoice::CanvasEmpty` — on the canvas, the document pane before an invoice is open (S4). */
export default class InvoiceCanvasEmptyComponent extends Component {
    get isCanvas() {
        return shellState.isCanvas;
    }
}
