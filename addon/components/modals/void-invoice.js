import Component from '@glimmer/component';
import { action } from '@ember/object';

/** Void an invoice: what it means, and why (`@options.reason`). */
export default class ModalsVoidInvoiceComponent extends Component {
    @action setReason(event) {
        this.args.options.reason = event.target.value;
    }
}
