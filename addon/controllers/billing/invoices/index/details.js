import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { registeredPanelTabs, registeredTabs } from '../../../../utils/extension-registry';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import { issueCreditNote } from '../../../../utils/credit-notes';

const OPEN_STATUSES = ['sent', 'viewed', 'overdue', 'partial'];

export default class BillingInvoicesIndexDetailsController extends Controller {
    @service('universe/menu-service') menuService;
    @service universe;
    @service notifications;
    @service modalsManager;
    @service fetch;
    @service hostRouter;
    @service invoiceActions;
    @service intl;

    @tracked overlay = null;
    @tracked refundRows = [];

    /**
     * Tab navigation for the details panel.
     *
     * "Line Items" has been removed — they are now displayed inline inside
     * the Invoice::Details component.  "Transactions" remains as its own tab
     * because it loads asynchronously from a separate endpoint.
     *
     * Tabs other extensions registered in `ledger:component:invoice:details`
     * follow Ledger's own.
     */
    get tabs() {
        return [
            { label: 'Details', route: 'billing.invoices.index.details.index' },
            { label: 'Transactions', route: 'billing.invoices.index.details.transactions' },
            ...registeredTabs(this.menuService, 'ledger:component:invoice:details', 'billing.invoices.index.details.virtual'),
        ];
    }

    /** S4: on the canvas the invoice is a document with a toolbar instead of a panel. */
    get isCanvas() {
        return shellState.isCanvas;
    }

    /** A draft is sent; an open invoice gets a reminder (sending it again); others neither. */
    get sendLabel() {
        const status = this.model?.status;

        if (status === 'draft') {
            return this.intl.t('invoice.canvas.send');
        }

        return OPEN_STATUSES.includes(status) ? this.intl.t('invoice.canvas.send-reminder') : null;
    }

    get canRecordPayment() {
        return OPEN_STATUSES.includes(this.model?.status);
    }

    /** The tabs other extensions add to an invoice, drawn in the canvas pane itself. */
    get canvasTabs() {
        return registeredPanelTabs(this.menuService, 'ledger:component:invoice:details');
    }

    /** Opens the invoice's form; nothing for an invoice that can no longer change. */
    get editInvoice() {
        return this.actionButtons.find((button) => button.id === 'edit')?.onClick ?? null;
    }

    /** The panel's dropdown items for the toolbar's More menu. */
    get canvasMoreItems() {
        const items = [];
        const more = this.actionButtons.find((button) => button.id === 'more');

        for (const item of more?.items ?? []) {
            if (item.separator) {
                items.push({ separator: true });
            } else if (!['send-invoice', 'record-payment'].includes(item.id)) {
                items.push({ label: item.text, action: item.fn });
            }
        }

        return items;
    }

    @action async downloadPdf() {
        const invoice = this.model;

        try {
            await this.fetch.download(
                `invoices/${invoice.id}/render-pdf`,
                {},
                { method: 'POST', fileName: `invoice-${invoice.number ?? invoice.id}.pdf`, mimeType: 'application/pdf', namespace: 'ledger/int/v1' }
            );
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    get actionButtons() {
        const invoice = this.model;
        const buttons = [];

        // Preview — individual button, only when an invoice template is assigned.
        if (invoice?.template_uuid) {
            buttons.push({
                id: 'preview-invoice',
                label: 'Preview',
                icon: 'eye',
                type: 'default',
                helpText: this.intl.t('invoice.actions.preview-invoice', { number: invoice.number }),
                onClick: () => this.invoiceActions.previewInvoice(invoice),
            });
        }

        // Edit — individual button, available for open invoice statuses.
        if (!['paid', 'refunded', 'refund_pending', 'partial_refund_pending', 'void', 'cancelled'].includes(invoice?.status)) {
            buttons.push({
                id: 'edit',
                label: 'Edit',
                icon: 'pencil',
                type: 'default',
                helpText: this.intl.t('invoice.actions.edit'),
                onClick: () => this.hostRouter.transitionTo('console.ledger.billing.invoices.index.edit', invoice.id),
            });
        }

        // Dropdown — groups Send, Record Payment, Void, and Copy Invoice URL.
        const dropdownItems = [];

        // Send — draft invoices only.
        if (invoice?.status === 'draft') {
            dropdownItems.push({
                id: 'send-invoice',
                text: 'Send Invoice',
                icon: 'paper-plane',
                fn: () => this.sendInvoice(),
            });
        }

        // Record Payment — for open / overdue / partially-paid invoices.
        if (['sent', 'viewed', 'overdue', 'partial'].includes(invoice?.status)) {
            dropdownItems.push({
                id: 'record-payment',
                text: this.intl.t('invoice.actions.record-payment'),
                icon: 'check-circle',
                fn: () => this.recordPayment(),
            });
        }

        if (this.hasRefunds) {
            dropdownItems.push({
                id: 'view-refunds',
                text: 'View Refunds',
                icon: 'receipt',
                fn: () => this.viewRefunds(),
            });
        }

        // Refund - paid or partially refunded invoices with remaining paid funds.
        if (this.canIssueRefund) {
            dropdownItems.push({
                id: 'issue-refund',
                text: 'Issue Refund',
                icon: 'undo',
                class: 'text-red-500 hover:text-red-700',
                fn: () => this.issueRefund(),
            });
        }

        // Credit note — takes part or all of an issued invoice back; the server says how much is left.
        if (this.canIssueCreditNote) {
            dropdownItems.push({
                id: 'issue-credit-note',
                text: this.intl.t('credit-note.issue'),
                icon: 'file-circle-minus',
                fn: () => this.issueCreditNote(),
            });
        }

        // Void — for any non-terminal status.
        if (!['paid', 'credited', 'refunded', 'refund_pending', 'partial_refund_pending', 'void', 'cancelled'].includes(invoice?.status)) {
            dropdownItems.push({
                id: 'void-invoice',
                text: this.intl.t('invoice.actions.void'),
                icon: 'ban',
                class: 'text-red-500 hover:text-red-700',
                fn: () => this.voidInvoice(),
            });
        }

        // Separator before copy URL.
        if (dropdownItems.length > 0) {
            dropdownItems.push({ separator: true });
        }

        // Copy Invoice URL — always available.
        dropdownItems.push({
            id: 'copy-invoice-url',
            text: this.intl.t('invoice.actions.copy-invoice-url'),
            icon: 'link',
            fn: () => this.invoiceActions.copyInvoiceUrl(invoice),
        });

        if (dropdownItems.length > 0) {
            buttons.push({
                id: 'more',
                icon: 'ellipsis-h',
                iconPrefix: 'fas',
                renderInPlace: true,
                items: dropdownItems,
            });
        }

        return buttons;
    }

    get refundedAmount() {
        return Number(this.model?.meta?.refunded_amount ?? 0);
    }

    get remainingRefundableAmount() {
        return Math.max(0, Number(this.model?.amount_paid ?? 0) - this.refundedAmount);
    }

    get canIssueRefund() {
        const status = this.model?.status;

        return ['paid', 'partial', 'partial_refund_pending', 'refund_pending'].includes(status) && this.remainingRefundableAmount > 0;
    }

    /** Anything issued and not void can be credited; a draft is edited instead. */
    get canIssueCreditNote() {
        return !['draft', 'credited', 'void', 'voided', 'cancelled', 'canceled'].includes(this.model?.status);
    }

    @action issueCreditNote() {
        return issueCreditNote(this, this.model, async () => {
            await this.model.reload();
            this.hostRouter.refresh();
        });
    }

    get hasRefunds() {
        return Boolean(this.refundRows.length > 0 || this.model?.meta?.last_taler_refund_uri || this.refundedAmount > 0);
    }

    /** On the canvas: say who the email goes to before it goes. */
    @action confirmSend() {
        const invoice = this.model;
        const email = invoice.customerEmail;

        if (!email) {
            this.notifications.warning(this.intl.t('invoice.canvas.no-email', { customer: invoice.customerName ?? this.intl.t('invoice.canvas.the-customer') }));
            return;
        }

        this.modalsManager.confirm({
            title: this.intl.t('invoice.canvas.send-title', { number: invoice.number }),
            body: this.intl.t('invoice.canvas.send-body', { email, amount: formatCurrency(invoice.balance, invoice.currency) }),
            acceptButtonText: this.sendLabel,
            acceptButtonIcon: 'paper-plane',
            confirm: async (modal) => {
                modal.startLoading();
                await this.sendInvoice();
                modal.done();
            },
        });
    }

    @action async sendInvoice() {
        const invoice = this.model;
        try {
            await this.fetch.post(`invoices/${invoice.id}/send`, {}, { namespace: 'ledger/int/v1' });
            this.notifications.success('Invoice sent successfully.');
            await this.reloadInvoice(invoice);
            this.universe.trigger('ledger.invoice.sent', invoice);
            this.hostRouter.refresh();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action recordPayment() {
        return this.invoiceActions.recordPayment(this.model);
    }

    @action async issueRefund() {
        const invoice = this.model;

        try {
            const result = await this.loadRefundOptions(invoice);
            this.refundRows = result.refunds ?? [];
            const refundOptions = (result.options ?? []).map((option) => {
                const gatewayName = option.gateway?.name ?? option.gateway?.driver ?? 'Gateway';
                const driver = option.gateway?.driver ? ` (${option.gateway.driver})` : '';

                return {
                    ...option,
                    label: `${gatewayName}${driver} - ${option.gateway_transaction_id}`,
                };
            });

            if (refundOptions.length === 0) {
                this.notifications.warning('This invoice has no refundable gateway payments.');
                return;
            }

            const selectedOption = refundOptions[0];
            const options = {
                title: `Issue Refund ${invoice.number}`,
                acceptButtonText: 'Issue Refund',
                acceptButtonIcon: 'undo',
                acceptButtonScheme: 'danger',
                invoice,
                summary: result.invoice,
                refundOptions,
                selectedGatewayTransactionId: selectedOption.gateway_transaction_id,
                refundMode: 'full',
                amount: selectedOption.refundable_amount,
                reason: '',
                confirm: async (modal) => {
                    const selected = refundOptions.find((option) => option.gateway_transaction_id === options.selectedGatewayTransactionId);

                    if (!selected) {
                        this.notifications.warning('Select a refundable payment.');
                        return;
                    }

                    if (!options.amount || options.amount <= 0) {
                        this.notifications.warning('Enter a refund amount greater than zero.');
                        return;
                    }

                    if (options.amount > selected.refundable_amount) {
                        this.notifications.warning('Refund amount exceeds the selected payment remaining amount.');
                        return;
                    }

                    this.confirmRefund(invoice, options, selected, modal);
                },
            };

            this.modalsManager.show('modals/issue-refund', options);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    confirmRefund(invoice, options, selected, refundModal) {
        const amountLabel = `${options.amount} ${selected.currency ?? options.summary?.currency ?? invoice.currency}`;
        const gatewayLabel = selected.gateway?.name ?? selected.gateway?.driver ?? 'the selected gateway';
        const talerNote = selected.requires_customer_action ? ' GNU Taler may return a refund URI that must be shared with the customer wallet.' : '';

        this.modalsManager.confirm({
            title: `Confirm Refund ${invoice.number}`,
            body: `Issue a ${amountLabel} refund through ${gatewayLabel}? This will create a gateway refund and Ledger reversal.${talerNote}`,
            confirm: async (confirmationModal) => {
                confirmationModal.startLoading();

                try {
                    const response = await this.refundInvoice(invoice, options);
                    const responseData = response.data ?? {};
                    const refundUrl = response.refund?.refund_url ?? responseData.refund_url ?? responseData.taler_refund_uri;

                    this.notifications.success('Refund issued successfully.');
                    await invoice.reload();
                    this.hostRouter.refresh();
                    confirmationModal.done();
                    refundModal.done();

                    if (response.refund) {
                        this.refundRows = [response.refund, ...this.refundRows.filter((refund) => refund.id !== response.refund.id)];
                    }

                    if (refundUrl) {
                        this.showRefundResult(response, refundUrl);
                    }
                } catch (error) {
                    this.notifications.serverError(error);
                    confirmationModal.stopLoading();
                }
            },
        });
    }

    refundInvoice(invoice, options) {
        return this.fetch.post(
            `invoices/${invoice.id}/refund`,
            {
                gateway_transaction_id: options.selectedGatewayTransactionId,
                amount: options.amount,
                reason: options.reason || null,
            },
            { namespace: 'ledger/int/v1' }
        );
    }

    loadRefundOptions(invoice) {
        return this.fetch.get(`invoices/${invoice.id}/refund-options`, {}, { namespace: 'ledger/int/v1' });
    }

    @action async viewRefunds() {
        const invoice = this.model;

        try {
            const result = await this.loadRefundOptions(invoice);
            this.refundRows = result.refunds ?? [];

            this.modalsManager.show('modals/refund-history', {
                title: `Refunds ${invoice.number}`,
                acceptButtonText: 'Done',
                acceptButtonIcon: 'check',
                refunds: this.refundRows,
                customerEmail: invoice.customerEmail,
                sendRefundUri: (refund, email) => this.sendRefundUri(invoice, refund, email),
                verifyRefundStatus: (refund) => this.verifyRefundStatus(invoice, refund),
                confirm: (modal) => modal.done(),
            });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    showRefundResult(response, refundUrl) {
        this.modalsManager.show('modals/refund-result', {
            title: 'Refund Issued',
            acceptButtonText: 'Done',
            acceptButtonIcon: 'check',
            refundUrl,
            talerRefundUri: response.refund?.taler_refund_uri ?? response.data?.taler_refund_uri,
            refundStatus: response.data?.refund_status ?? response.status,
            walletStatus: response.data?.wallet_status,
            gatewayTransactionId: response.gateway_transaction_id,
            refund: response.refund ?? { id: response.gateway_transaction_id },
            customerEmail: this.model?.customerEmail,
            sendRefundUri: (refund, email) => this.sendRefundUri(this.model, refund, email),
            confirm: (modal) => modal.done(),
        });
    }

    async sendRefundUri(invoice, refund, email) {
        const refundId = refund?.id ?? refund?.uuid ?? refund?.gateway_transaction_id;

        if (!refundId) {
            this.notifications.warning('Unable to resolve the refund transaction.');
            return;
        }

        try {
            const response = await this.fetch.post(
                `invoices/${invoice.id}/refunds/${refundId}/send-refund-uri`,
                {
                    email: email || null,
                },
                { namespace: 'ledger/int/v1' }
            );

            this.notifications.success(response?.message ?? 'Refund URI sent to customer.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    async verifyRefundStatus(invoice, refund) {
        const refundId = refund?.id ?? refund?.uuid ?? refund?.gateway_transaction_id;

        if (!refundId) {
            this.notifications.warning('Unable to resolve the refund transaction.');
            return;
        }

        try {
            const response = await this.fetch.post(`invoices/${invoice.id}/refunds/${refundId}/verify-status`, {}, { namespace: 'ledger/int/v1' });

            if (response?.refund) {
                this.refundRows = [response.refund, ...this.refundRows.filter((row) => row.id !== response.refund.id)];
            }

            if (response?.invoice) {
                await invoice.reload();
                this.hostRouter.refresh();
            }

            this.notifications.success(response?.result?.message ?? 'Refund status verified.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Bring the record up to date before other extensions are told about a
     * change, so listeners read the new status. The request it follows has
     * already succeeded, so a failed reload is not an error to show.
     */
    async reloadInvoice(invoice) {
        try {
            await invoice.reload();
        } catch {
            // The route refresh that follows loads the invoice again.
        }
    }

    @action async voidInvoice() {
        const invoice = this.model;
        this.modalsManager.confirm({
            title: `Void Invoice ${invoice.number}?`,
            body: 'This will mark the invoice as void and cannot be undone.',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.fetch.post(`invoices/${invoice.id}/void`, {}, { namespace: 'ledger/int/v1' });
                    this.notifications.success('Invoice voided.');
                    await this.reloadInvoice(invoice);
                    this.universe.trigger('ledger.invoice.voided', invoice);
                    this.hostRouter.refresh();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }
}
