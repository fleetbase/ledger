import Component from '@glimmer/component';
import { action } from '@ember/object';
import { isVoid } from '../../utils/invoice-state';
import nameCrumb from '../../utils/name-crumb';

/**
 * `Invoice::SheetHeader`: the invoice's number and status, and what is still owed on it
 * (`@resource`). While shown it also names the invoice's window by its number, not its id.
 */
export default class InvoiceSheetHeaderComponent extends Component {
    get owed() {
        return isVoid(this.args.resource) ? 0 : Number(this.args.resource?.balance ?? 0);
    }

    @action nameCrumb() {
        nameCrumb(this, this.args.resource?.number);
    }
}
