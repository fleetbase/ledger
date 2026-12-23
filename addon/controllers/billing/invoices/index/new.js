import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { itemsOf } from '../../../../utils/invoice-state';
import { shellState } from '@fleetbase/ember-ui/services/shell';

export default class BillingInvoicesIndexNewController extends Controller {
    @service store;
    @service fetch;
    @service hostRouter;
    @service notifications;
    @service intl;
    @service events;
    @service universe;
    @service currentUser;
    @service invoiceActions;
    @service modalsManager;

    @tracked overlay;
    @tracked invoice = null;

    formRef = null;

    get actionButtons() {
        return [];
    }

    /** On the canvas the form is written beside the page its customer gets. */
    get isCanvas() {
        return shellState.isCanvas;
    }

    /**
     * Load invoice settings from the backend and create a new invoice record
     * pre-populated with the company's configured defaults (currency, notes,
     * terms, due date offset). Falls back to sensible hard-coded values when
     * settings have not yet been saved.
     */
    @task *loadDefaults() {
        let defaults = {
            status: 'draft',
            currency: this._companyCurrency(),
        };

        try {
            const { invoiceSettings } = yield this.fetch.get('settings/invoice-settings', {}, { namespace: 'ledger/int/v1' });
            if (invoiceSettings) {
                // Currency — use the explicitly saved setting, otherwise fall
                // back to the organisation's currency.
                if (invoiceSettings.default_currency) {
                    defaults.currency = invoiceSettings.default_currency;
                }

                // Notes and terms — pre-fill the form fields.
                if (invoiceSettings.default_notes) {
                    defaults.notes = invoiceSettings.default_notes;
                }
                if (invoiceSettings.default_terms) {
                    defaults.terms = invoiceSettings.default_terms;
                }

                // Due date — payment_terms_days is canonical; due_date_offset_days
                // remains a legacy alias for settings saved by older clients.
                const terms = invoiceSettings.payment_terms_days ?? invoiceSettings.due_date_offset_days;
                if (terms != null && Number(terms) > 0) {
                    const due = new Date();
                    due.setDate(due.getDate() + Number(terms));
                    defaults.due_date = due;
                }
            }
        } catch {
            // Settings endpoint not yet reachable — silently use defaults.
        }

        // A copy of another invoice keeps what it says, with dates of its own.
        const source = this.invoiceActions.copying;
        this.invoiceActions.copying = null;
        this.invoice = source ? this.#copyOf(source, defaults) : this.store.createRecord('ledger-invoice', this.isCanvas ? { date: new Date(), ...defaults } : defaults);
    }

    @action registerFormRef(ref) {
        this.formRef = ref;
    }

    #copyOf(source, defaults) {
        const customer = source.customer?.content ?? source.customer ?? null;
        const copy = this.store.createRecord('ledger-invoice', {
            ...defaults,
            date: new Date(),
            currency: source.currency,
            notes: source.notes,
            terms: source.terms,
            template_uuid: source.template_uuid,
            order_uuid: source.order_uuid,
            order_public_id: source.order_public_id,
            order_tracking_number: source.order_tracking_number,
            customer_uuid: source.customer_uuid,
            customer_type: source.customer_type,
            customer,
        });
        itemsOf(source).forEach(({ description, quantity, unit_price, tax_rate }) => {
            this.store.createRecord('ledger-invoice-item', { invoice: copy, description, quantity, unit_price: String(unit_price ?? 0), tax_rate });
        });
        return copy;
    }

    @action saveDraft() {
        return this.save.perform(this.invoice);
    }

    @action saveAndSend() {
        return this.save.perform(this.invoice, { isSending: true });
    }

    /** Leave the form: what was written is thrown away, kept as a draft, or written on. */
    @action cancel() {
        const leave = () => this.hostRouter.transitionTo('console.ledger.billing.invoices.index');
        if (!this.formRef?.isDirty) {
            return leave();
        }

        return this.modalsManager.confirm({
            title: this.intl.t('invoice.form.keep-title'),
            body: this.intl.t('invoice.form.keep-body'),
            declineButtonText: this.intl.t('invoice.form.keep-writing'),
            acceptButtonText: this.intl.t('invoice.form.save-draft'),
            actionButtons: [
                {
                    text: this.intl.t('invoice.form.discard'),
                    type: 'danger',
                    onClick: async () => {
                        await this.modalsManager.done();
                        const form = this.formRef;
                        this.formRef = null;
                        this.invoice = null;
                        await leave();
                        form?.rollback();
                    },
                },
            ],
            confirm: async (modal) => {
                await modal.done();
                this.saveDraft();
            },
        });
    }

    @task *save(invoice, { isSending = false } = {}) {
        try {
            if (this.formRef) {
                this.formRef.syncItemsToInvoice(invoice);
            }
            yield invoice.save();
            if (this.formRef) {
                this.formRef.resetItems(invoice);
            }
            this.events.trackResourceCreated(invoice);
            this.universe.trigger('ledger.invoice.created', invoice);
            this.overlay?.close();
            yield this.hostRouter.refresh();
            yield this.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', invoice);
            this.notifications.success(
                this.intl.t('common.resource-created-success-name', {
                    resource: 'Invoice',
                    resourceName: invoice.number,
                })
            );
            if (isSending && invoice.status === 'draft') {
                yield this.invoiceActions.send(invoice);
            }
            this.resetForm();
        } catch (err) {
            this.notifications.serverError(err);
        }
    }

    @action resetForm() {
        this.loadDefaults.perform();
        this.formRef = null;
    }

    /**
     * Safely read the organisation's currency from the already-loaded
     * organisations list. Does not call getCompany() to avoid the
     * store.peekRecord crash that occurs before the user session is fully loaded.
     */
    _companyCurrency() {
        const companyId = this.currentUser.companyId;
        if (!companyId) return 'USD';
        const org = (this.currentUser.organizations || []).find((o) => o.uuid === companyId || o.id === companyId);
        return org?.currency ?? 'USD';
    }
}
