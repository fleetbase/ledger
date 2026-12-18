import Component from '@glimmer/component';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { creditFigures, creditOfLine } from '../../utils/credit-notes';

/** The form of a credit note: how many of which invoice line, an amount of its own, why, and whether what was paid goes back. */
export default class ModalsIssueCreditNoteComponent extends Component {
    @tracked quantities = { ...(this.args.options.quantities ?? {}) };
    @tracked other = this.args.options.other ?? 0;
    @tracked otherDescription = this.args.options.otherDescription ?? '';
    @tracked reason = this.args.options.reason ?? '';
    @tracked isRefunding = this.args.options.isRefunding ?? true;

    get creditable() {
        return this.args.options.creditable;
    }

    get lines() {
        return (this.creditable?.lines ?? [])
            .filter((line) => line.remaining_quantity > 0)
            .map((line) => {
                const credit = creditOfLine(line, this.quantities[line.uuid]);
                return { ...line, chosen: this.quantities[line.uuid] ?? '', credit: credit.amount + credit.tax };
            });
    }

    get figures() {
        return creditFigures(this.creditable, this.quantities, this.other, this.isRefunding);
    }

    /** Something was paid past the balance, so the credit has somewhere to go back to. */
    get canRefund() {
        return (this.creditable?.refundable ?? 0) > 0;
    }

    @action setQuantity(line, event) {
        const units = Math.max(0, Math.min(parseInt(event.target.value, 10) || 0, line.remaining_quantity));
        this.quantities = { ...this.quantities, [line.uuid]: units };
        this.args.options.quantities = this.quantities;
    }

    @action creditAll() {
        this.quantities = Object.fromEntries((this.creditable?.lines ?? []).map((line) => [line.uuid, line.remaining_quantity]));
        this.args.options.quantities = this.quantities;
    }

    @action setOther(amount) {
        this.other = amount;
        this.args.options.other = amount;
    }

    @action setOtherDescription(event) {
        this.otherDescription = event.target.value;
        this.args.options.otherDescription = this.otherDescription;
    }

    @action setReason(event) {
        this.reason = event.target.value;
        this.args.options.reason = this.reason;
    }

    @action setRefunding(isRefunding) {
        this.isRefunding = isRefunding;
        this.args.options.isRefunding = isRefunding;
    }
}
