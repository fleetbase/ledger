import Component from '@glimmer/component';
import { action } from '@ember/object';

/** Emails a customer a receipt or a statement (`@options.notice`, an `InvoiceNotice`). */
export default class ModalsSendNoticeComponent extends Component {
    @action write(field, event) {
        this.args.options.notice[field] = event.target.value;
    }
}
