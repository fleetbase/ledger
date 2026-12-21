import Component from '@glimmer/component';
import { action } from '@ember/object';

/** The email an invoice goes out with (`@options.email`, an `InvoiceEmail`). */
export default class ModalsSendInvoiceComponent extends Component {
    get email() {
        return this.args.options.email;
    }

    @action write(field, event) {
        this.email[field] = event.target.value;
    }

    @action turn(field, isOn) {
        this.email[field] = isOn;
    }

    @action turnReminds(isOn) {
        this.email.reminds = isOn;
        this.email.hasChosenReminds = true;
    }

    @action toggleSavesAddress(event) {
        this.email.savesAddress = event.target.checked;
    }

    @action addCc() {
        this.email.hasCc = true;
    }

    /** The address is what is missing when there is none, and Cc what was asked for. */
    @action focus(isWanted, element) {
        if (isWanted) {
            element.focus();
        }
    }
}
