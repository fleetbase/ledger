import ResourceActionService from '@fleetbase/ember-core/services/resource-action';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { isArray } from '@ember/array';
import { registeredPanelTabs } from '../utils/extension-registry';

/**
 * What the Record Payment form offers when `GET ledger/int/v1/payment-methods`
 * cannot be reached. The same list the API returns when no extension has
 * registered a payment method of its own.
 */
export const DEFAULT_PAYMENT_METHODS = [
    { label: 'Bank Transfer', value: 'bank_transfer' },
    { label: 'Cash', value: 'cash' },
    { label: 'Cheque', value: 'cheque' },
    { label: 'Credit Card', value: 'credit_card' },
    { label: 'Debit Card', value: 'debit_card' },
    { label: 'PayPal', value: 'paypal' },
    { label: 'Stripe', value: 'stripe' },
    { label: 'Other', value: 'other' },
];

export default class InvoiceActionsService extends ResourceActionService {
    @service('universe/menu-service') menuService;

    /** The payment methods the API returned, kept for the session. */
    paymentMethods = null;

    constructor() {
        super(...arguments);
        this.initialize('ledger-invoice', {
            permissionPrefix: 'ledger',
            mountPrefix: 'console.ledger',
        });
    }

    transition = {
        view: (invoice) => this.transitionTo('billing.invoices.index.details', invoice),
        edit: (invoice) => this.transitionTo('billing.invoices.index.edit', invoice.id),
        create: () => this.transitionTo('billing.invoices.index.new'),
    };

    panel = {
        create: (attributes = {}, options = {}) => {
            const invoice = this.createNewInstance(attributes);
            return this.resourceContextPanel.open({
                content: 'invoice/form',
                title: this.intl.t('common.create-a-new-resource', { resource: this.intl.t('resource.invoice')?.toLowerCase() }),
                saveOptions: {
                    callback: (saved) => {
                        this.universe.trigger('ledger.invoice.created', saved ?? invoice);
                        this.refresh();
                    },
                },
                resource: invoice,
                ...options,
            });
        },

        edit: (invoice, options = {}) => {
            return this.resourceContextPanel.open({
                content: 'invoice/form',
                title: this.intl.t('common.edit-resource-name', { resourceName: invoice.public_id }),
                saveOptions: {
                    callback: (saved) => {
                        this.universe.trigger('ledger.invoice.updated', saved ?? invoice);
                        this.refresh();
                    },
                },
                resource: invoice,
                ...options,
            });
        },

        view: (invoice, options = {}) => {
            return this.resourceContextPanel.open({
                resource: invoice,
                tabs: [{ label: this.intl.t('common.overview'), component: 'invoice/details' }, ...registeredPanelTabs(this.menuService, 'ledger:component:invoice:details')],
                ...options,
            });
        },
    };

    /**
     * Delete an invoice after a confirmation, then tell other extensions with
     * the `ledger.invoice.deleted` universe event.
     */
    @action delete(invoice, options = {}, deleteOptions = {}) {
        const taskOptions = { ...deleteOptions, ...(options?.taskOptions ?? {}) };
        const callback = taskOptions.callback;

        return super.delete(invoice, {
            ...options,
            taskOptions: {
                ...taskOptions,
                callback: (deleted) => {
                    this.universe.trigger('ledger.invoice.deleted', deleted ?? invoice);

                    if (typeof callback === 'function') {
                        callback(deleted);
                    }
                },
            },
        });
    }

    /**
     * Delete the selected invoices, then fire `ledger.invoice.deleted` for each.
     */
    @action bulkDelete(selected = [], options = {}) {
        return super.bulkDelete(selected, {
            ...options,
            onSuccess: async (deleted = []) => {
                if (typeof options?.onSuccess === 'function') {
                    await options.onSuccess(deleted);
                } else {
                    await this.router.refresh();
                    this.tableContext.untoggleSelectAll();
                }

                deleted.forEach((invoice) => this.universe.trigger('ledger.invoice.deleted', invoice));
            },
        });
    }

    /**
     * The ways a payment recorded by hand can have been made, as options for
     * the Record Payment form: Ledger's own first, then the ones extensions
     * registered on the API. Loaded once and kept for the session; when the
     * request fails the built-in list is used and the next call tries again.
     *
     * @returns {Promise<Array<{label: string, value: string, icon: ?string, description: ?string}>>}
     */
    async loadPaymentMethods() {
        if (this.paymentMethods) {
            return this.paymentMethods;
        }

        try {
            const { payment_methods: paymentMethods } = await this.fetch.get('payment-methods', {}, { namespace: 'ledger/int/v1' });

            if (isArray(paymentMethods) && paymentMethods.length > 0) {
                this.paymentMethods = paymentMethods.map(({ key, label, icon, description }) => ({ label: label ?? key, value: key, icon, description }));

                return this.paymentMethods;
            }
        } catch {
            // Not reachable: fall through to the built-in list.
        }

        return DEFAULT_PAYMENT_METHODS;
    }

    /**
     * Open the Record Payment modal for an invoice. After the payment is
     * recorded the `ledger.invoice.payment_recorded` universe event is fired
     * with the invoice and the payment payload.
     *
     * Components registered in `ledger:component:record-payment:form` render
     * inside the form and receive these options as `@options`; what they put
     * in `options.extra` is sent with the payment and passed to the event.
     *
     * @param {Model} invoice - A persisted ledger-invoice Ember Data record.
     * @param {Object} [options={}] - Optional overrides forwarded to modalsManager.show.
     */
    @action async recordPayment(invoice, options = {}) {
        const paymentMethodOptions = await this.loadPaymentMethods();
        const modalOptions = {
            title: this.intl.t('invoice.actions.record-payment-title', { number: invoice.number }),
            acceptButtonText: this.intl.t('invoice.actions.record-payment'),
            acceptButtonIcon: 'check-circle',
            invoice,
            amount: invoice.balance ?? 0,
            paymentMethod: (paymentMethodOptions.find((method) => method.value === 'bank_transfer') ?? paymentMethodOptions[0])?.value,
            reference: '',
            extra: {},
            paymentMethodOptions,
            setAmount: (centsValue) => {
                modalOptions.amount = centsValue;
            },
            setPaymentMethod: (value) => {
                modalOptions.paymentMethod = value;
            },
            setReference: (event) => {
                modalOptions.reference = event.target.value;
            },
            confirm: async (modal) => {
                if (!modalOptions.amount || modalOptions.amount <= 0) {
                    this.notifications.warning('Please enter a valid payment amount greater than zero.');
                    return;
                }
                modal.startLoading();
                try {
                    const payment = {
                        ...modalOptions.extra,
                        amount: modalOptions.amount,
                        payment_method: modalOptions.paymentMethod,
                        reference: modalOptions.reference || null,
                    };

                    await this.fetch.post(`invoices/${invoice.id}/record-payment`, payment, { namespace: 'ledger/int/v1' });
                    this.notifications.success('Payment recorded successfully.');
                    await invoice.reload();
                    this.universe.trigger('ledger.invoice.payment_recorded', invoice, payment);
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
            ...options,
        };
        this.modalsManager.show('modals/record-payment', modalOptions);
    }

    /**
     * Render the invoice using its assigned template and display the HTML
     * in a modal, with Print and Download PDF actions in the footer.
     *
     * @param {Model} invoice - A persisted ledger-invoice Ember Data record.
     * @param {Object} [options={}] - Optional overrides forwarded to modalsManager.show.
     */
    @action async previewInvoice(invoice, options = {}) {
        const title = invoice.number ? this.intl.t('invoice.actions.preview-invoice', { number: invoice.number }) : this.intl.t('invoice.actions.preview-invoice-fallback');

        // Reset cached HTML each time a new preview is opened.
        this._previewHtml = null;

        // Open immediately with a loading spinner for instant feedback.
        this.modalsManager.show('modals/invoice-preview', {
            title,
            modalClass: 'modal-xl',
            footerComponent: 'modals/invoice-preview/footer',
            hideFooterActions: true,
            isLoading: true,
            isPdfLoading: false,
            html: null,
            onPrint: () => this._printInvoicePreview(),
            onDownloadPdf: () => this._downloadInvoicePdf(invoice),
            ...options,
        });

        try {
            const { html } = await this.fetch.post(`invoices/${invoice.id}/preview`, {}, { namespace: 'ledger/int/v1' });
            // Cache the HTML so _printInvoicePreview can access it without
            // querying the DOM (which is unreliable inside a sandboxed iframe).
            this._previewHtml = html;
            this.modalsManager.setOptions({ isLoading: false, html });
        } catch (err) {
            this.notifications.serverError(err);
            this.modalsManager.done();
        }
    }

    /**
     * Copy the public customer payment link for this invoice to the clipboard.
     *
     * The URL pattern is:  <origin>/~/invoice?id=<invoice.public_id>
     *
     * This resolves via the host console's top-level `virtual` route (/:slug)
     * with slug='invoice', which looks up the 'invoice' item registered in the
     * 'auth:login' registry and renders the customer-invoice component.
     * No authentication is required — the customer can open this link directly.
     */
    @action copyInvoiceUrl(invoice) {
        const origin = window.location.origin;
        const url = `${origin}/~/invoice?id=${invoice.public_id}`;
        if (navigator.clipboard) {
            navigator.clipboard
                .writeText(url)
                .then(() => {
                    this.notifications.success(this.intl.t('invoice.actions.payment-link-copied'));
                })
                .catch(() => {
                    this._fallbackCopy(url);
                });
        } else {
            this._fallbackCopy(url);
        }
    }

    /**
     * Return the public invoice URL for the given invoice.
     *
     * @param {Model} invoice
     * @returns {string}
     */
    getInvoiceUrl(invoice) {
        const origin = window.location.origin;
        return `${origin}/~/invoice?id=${invoice.public_id}`;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Print the rendered invoice HTML.
     *
     * Sandboxed iframes block print() and scripts, so we cannot call
     * iframe.contentWindow.print() directly.  Instead we open the HTML in a
     * new, unsandboxed popup window and trigger print() there.  The popup is
     * closed automatically after the print dialog is dismissed.
     */
    _printInvoicePreview() {
        // Use the HTML cached when the preview was loaded.
        // We cannot read it from the sandboxed iframe's srcdoc attribute
        // because cross-origin sandbox restrictions block DOM access.
        const html = this._previewHtml;
        if (!html) {
            return;
        }

        // Open a blank popup window.
        const printWindow = window.open('', '_blank', 'width=900,height=700,scrollbars=yes');
        if (!printWindow) {
            // Popup was blocked — fall back to printing the current page.
            window.print();
            return;
        }

        // Write the full invoice HTML into the popup and trigger print.
        printWindow.document.open();
        printWindow.document.write(html);
        printWindow.document.close();

        // Wait for resources to load before printing.
        printWindow.onload = () => {
            printWindow.focus();
            printWindow.print();
            // Close the popup after the print dialog is dismissed.
            printWindow.onafterprint = () => printWindow.close();
        };
    }

    /**
     * Trigger a PDF download by hitting the render-pdf endpoint.
     * Uses this.fetch.download() which is the correct method on the fetch service
     * (this.fetch.blob does not exist — the service exposes `download` instead).
     */
    async _downloadInvoicePdf(invoice) {
        this.modalsManager.setOptions({ isPdfLoading: true });
        try {
            const filename = `invoice-${invoice.number ?? invoice.id}.pdf`;
            await this.fetch.download(
                `invoices/${invoice.id}/render-pdf`,
                {},
                {
                    method: 'POST',
                    fileName: filename,
                    mimeType: 'application/pdf',
                    namespace: 'ledger/int/v1',
                }
            );
        } catch (err) {
            this.notifications.serverError(err);
        } finally {
            this.modalsManager.setOptions({ isPdfLoading: false });
        }
    }

    _fallbackCopy(text) {
        const el = document.createElement('textarea');
        el.value = text;
        el.style.position = 'fixed';
        el.style.opacity = '0';
        document.body.appendChild(el);
        el.focus();
        el.select();
        try {
            document.execCommand('copy');
            this.notifications.success(this.intl.t('invoice.actions.payment-link-copied'));
        } catch {
            this.notifications.error(this.intl.t('invoice.actions.payment-link-copy-failed'));
        }
        document.body.removeChild(el);
    }
}
