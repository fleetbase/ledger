import Component from '@glimmer/component';
import { shortDate } from '../../../utils/invoice-state';

/** One of an invoice's dates (`@column.valuePath`): "18 Dec". */
export default class TableCellInvoiceDateComponent extends Component {
    get date() {
        return shortDate(this.args.row?.[this.args.column?.valuePath]);
    }
}
