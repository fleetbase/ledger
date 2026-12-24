import { tracked } from '@glimmer/tracking';
import { isAddress } from './invoice-email';

/** A receipt or a statement as it is being written: who it goes to and, for a statement, what it says. */
export default class InvoiceNotice {
    @tracked to;
    @tracked message;
    @tracked isChecked = false;
    @tracked error = null;

    constructor({ to = '', message = null } = {}) {
        this.to = to ?? '';
        this.message = message;
    }

    get hasMessage() {
        return this.message !== null;
    }

    get isBadTo() {
        return this.isChecked && !isAddress(this.to);
    }

    /** Whether it can go; from now on what is wrong is shown. */
    check() {
        this.isChecked = true;
        return isAddress(this.to);
    }

    get payload() {
        return { to: this.to.trim(), ...(this.hasMessage ? { message: this.message.trim() || null } : {}) };
    }
}
