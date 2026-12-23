import Component from '@glimmer/component';
import { dueLine } from '../../../utils/invoice-state';

/** When an invoice is due, and how late it is, on one line. */
export default class TableCellInvoiceDueComponent extends Component {
    get due() {
        return dueLine(this.args.row);
    }
}
