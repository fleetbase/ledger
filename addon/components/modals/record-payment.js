import Component from '@glimmer/component';
import { action } from '@ember/object';

/** Writes down a payment (`@options.payment`, an `InvoicePayment`) that arrived some other way. */
export default class ModalsRecordPaymentComponent extends Component {
    get payment() {
        return this.args.options.payment;
    }

    @action toggleReceipt(isOn) {
        this.payment.emailsReceipt = isOn;
    }
}
