import Component from '@glimmer/component';
import { statusPill } from '../../utils/invoice-state';

/** `Invoice::Status`: the invoice's status pill (`@invoice`). A sent one past its due date reads Overdue. */
export default class InvoiceStatusComponent extends Component {
    get pill() {
        return statusPill(this.args.invoice);
    }
}
