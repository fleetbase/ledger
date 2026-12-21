import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import { canCorrect } from '../../../../utils/invoice-state';

export default class BillingInvoicesIndexEditController extends Controller {
    @service hostRouter;
    @service notifications;
    @service modalsManager;
    @service intl;
    @service events;
    @service universe;
    @service invoiceActions;

    @tracked overlay;

    formRef = null;

    @tracked actionButtons = [
        {
            icon: 'eye',
            fn: this.view,
        },
    ];

    /** On the canvas the form is written beside the page its customer gets. */
    get isCanvas() {
        return shellState.isCanvas;
    }

    /** An issued invoice's amount is better lowered with a credit note than by changing it. */
    get creditInstead() {
        return canCorrect(this.model) ? this.useCreditNote : null;
    }

    @action async useCreditNote() {
        const invoice = this.model;
        this.formRef?.rollback();
        await this.#show(invoice);
        return this.invoiceActions.issueCreditNote(invoice);
    }

    @action saveChanges() {
        return this.save.perform(this.model);
    }

    @action saveAndSend() {
        return this.save.perform(this.model, { isSending: true });
    }

    #show(invoice) {
        return this.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', invoice);
    }

    /** Back to the invoice; asks first when something was changed. */
    @action leave() {
        const invoice = this.model;
        if (!this.formRef?.isDirty) {
            return this.#show(invoice);
        }

        return this.modalsManager.confirm({
            title: this.intl.t('invoice.form.leave-title'),
            body: this.intl.t('invoice.form.keep-body'),
            acceptButtonText: this.intl.t('invoice.form.discard'),
            acceptButtonScheme: 'danger',
            declineButtonText: this.intl.t('invoice.form.keep-writing'),
            confirm: async (modal) => {
                await modal.done();
                this.formRef?.rollback();
                await this.invoiceActions.reload(invoice);
                return this.#show(invoice);
            },
        });
    }

    @action registerFormRef(ref) {
        this.formRef = ref;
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
            this.events.trackResourceUpdated(invoice);
            this.universe.trigger('ledger.invoice.updated', invoice);
            this.overlay?.close();
            yield this.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', invoice);
            this.notifications.success(
                this.intl.t('common.resource-updated-success', {
                    resource: 'Invoice',
                    resourceName: invoice.number,
                })
            );
            if (isSending) {
                yield this.invoiceActions.send(invoice);
            }
        } catch (err) {
            this.notifications.serverError(err);
        }
    }

    @action cancel() {
        if (this.model.hasDirtyAttributes) {
            return this.#confirmContinueWithUnsavedChanges(this.model);
        }
        return this.hostRouter.transitionTo('console.ledger.billing.invoices.index');
    }

    @action view() {
        if (this.model.hasDirtyAttributes) {
            return this.#confirmContinueWithUnsavedChanges(this.model, {
                confirm: async () => {
                    this.model.rollbackAttributes();
                    await this.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', this.model);
                },
            });
        }
        return this.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', this.model);
    }

    #confirmContinueWithUnsavedChanges(invoice, options = {}) {
        return this.modalsManager.confirm({
            title: this.intl.t('common.continue-without-saving'),
            body: this.intl.t('common.continue-without-saving-prompt', { resource: 'Invoice' }),
            acceptButtonText: this.intl.t('common.continue'),
            confirm: async () => {
                invoice.rollbackAttributes();
                await this.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', invoice);
            },
            ...options,
        });
    }
}
