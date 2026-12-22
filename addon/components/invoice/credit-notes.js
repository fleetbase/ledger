import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { task } from 'ember-concurrency';
import { issueCreditNote } from '../../utils/credit-notes';

/**
 * `Invoice::CreditNotes` — the credit notes of an invoice: the list, one opened to its lines, and the
 * way to issue one. Draws nothing for an invoice that has none and cannot get one.
 *
 * - `@invoice` the invoice model. `@onChange()` runs after a credit note was issued or its refund retried.
 */
export default class InvoiceCreditNotesComponent extends Component {
    @service fetch;
    @service modalsManager;
    @service notifications;
    @service intl;

    @tracked open = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task({ restartable: true }) *load() {
        const invoice = this.args.invoice;
        if (!invoice?.id) {
            return null;
        }
        try {
            return yield this.fetch.get(`invoices/${invoice.id}/credit-notes`, {}, { namespace: 'ledger/int/v1' });
        } catch {
            return null;
        }
    }

    get found() {
        return this.load.last?.value ?? this.load.lastSuccessful?.value ?? null;
    }

    get creditable() {
        return this.found?.creditable;
    }

    get canIssue() {
        // A draft is edited, not credited: nobody has been asked for the money yet.
        return this.args.invoice?.status !== 'draft' && this.found?.can_issue === true && this.creditable && !this.creditable.refusal;
    }

    get notes() {
        const t = (key, options) => this.intl.t(`credit-note.${key}`, options);
        return (this.found?.credit_notes ?? []).map((note) => {
            let state = { text: t('applied'), tone: 'ok' };
            if (note.refund_status === 'failed') {
                state = { text: t('refund-failed'), tone: 'critical' };
            } else if (note.refund_status === 'pending') {
                state = { text: t('refund-pending'), tone: 'info' };
            } else if (note.refund_status === 'refunded') {
                state = { text: t(note.refund_method === 'manual' ? 'refunded-by-hand' : 'refunded'), tone: 'ok' };
            } else if (note.unapplied_amount > 0) {
                state = { text: t('kept-as-credit'), tone: 'info' };
            }
            return { ...note, state, isOpen: this.open === note.uuid, canRetry: note.refund_status === 'failed' && this.found?.can_issue === true };
        });
    }

    get isVisible() {
        return Boolean(this.found?.is_ready) && (this.notes.length > 0 || this.canIssue);
    }

    @action reload() {
        this.load.perform();
    }

    @action toggle(note) {
        this.open = this.open === note.uuid ? null : note.uuid;
    }

    @action issue() {
        return issueCreditNote(this, this.args.invoice, () => this.changed());
    }

    @action async download(note) {
        try {
            await this.fetch.download(`credit-notes/${note.id}/pdf`, {}, { fileName: `credit-note-${note.number}.pdf`, mimeType: 'application/pdf', namespace: 'ledger/int/v1' });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action async retry(note) {
        try {
            const { credit_note: after } = await this.fetch.post(`credit-notes/${note.id}/refund`, {}, { namespace: 'ledger/int/v1' });
            if (after?.refund_status === 'failed') {
                this.notifications.warning(this.intl.t('credit-note.refund-failed-again'));
            } else {
                this.notifications.success(this.intl.t('credit-note.refund-sent'));
            }
            await this.changed();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    async changed() {
        this.load.perform();
        await this.args.invoice?.reload?.();
        await this.args.onChange?.();
    }
}
