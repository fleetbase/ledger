import ResourceActionService from '@fleetbase/ember-core/services/resource-action';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { isArray } from '@ember/array';
import { tracked } from '@glimmer/tracking';
import { format } from 'date-fns';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import { registeredPanelTabs } from '../utils/extension-registry';
import { issueCreditNote } from '../utils/credit-notes';
import { canCorrect, canVoid } from '../utils/invoice-state';
import InvoiceEmail from '../utils/invoice-email';

const errorText = (error, fallback) => (Array.isArray(error?.errors) ? error.errors[0] : error?.message) || fallback;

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

    /** `{ id, kind }`: what the invoice sheet opens with, set by the list before it goes there. */
    pending = null;

    /** Goes up with each email sent, so an open sheet reads its history again. */
    @tracked emailsSent = 0;

    /** The invoice the form starts as a copy of. */
    copying = null;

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
            // It closes itself once it is done: what was typed stays when it was not
            keepOpen: true,
            acceptButtonIcon: 'check-circle',
            invoice,
            amount: invoice.balance ?? 0,
            paymentMethod: (paymentMethodOptions.find((method) => method.value === 'bank_transfer') ?? paymentMethodOptions[0])?.value,
            reference: '',
            paidAt: null,
            extra: {},
            paymentMethodOptions,
            setAmount: (centsValue) => {
                modalOptions.amount = centsValue;
            },
            setPaymentMethod: (value) => {
                modalOptions.paymentMethod = value;
            },
            setPaidAt: ({ date }) => {
                modalOptions.paidAt = date ? format(date, 'yyyy-MM-dd') : null;
            },
            setReference: (event) => {
                modalOptions.reference = event.target.value;
            },
            confirm: async (modal) => {
                if (!modalOptions.amount || modalOptions.amount <= 0) {
                    this.notifications.warning('Please enter a valid payment amount greater than zero.');
                    return;
                }
                if (Number(modalOptions.amount) > Number(invoice.balance ?? 0)) {
                    this.notifications.warning(this.intl.t('invoice.pay.too-much', { amount: formatCurrency(invoice.balance, invoice.currency) }));
                    return;
                }
                modal.startLoading();
                try {
                    const payment = {
                        ...modalOptions.extra,
                        amount: modalOptions.amount,
                        payment_method: modalOptions.paymentMethod,
                        reference: modalOptions.reference || null,
                        ...(modalOptions.paidAt ? { paid_at: modalOptions.paidAt } : {}),
                    };

                    await this.fetch.post(`invoices/${invoice.id}/record-payment`, payment, { namespace: 'ledger/int/v1' });
                    this.notifications.success('Payment recorded successfully.');
                    await invoice.reload();
                    this.universe.trigger('ledger.invoice.payment_recorded', invoice, payment);
                    modal.done();
                    this.refresh();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
            ...options,
        };
        this.modalsManager.show('modals/record-payment', modalOptions);
    }

    /** Write the email an invoice goes out with, then send it; one that is out already gets a reminder. */
    @action confirmSend(invoice) {
        const t = (key, options) => this.intl.t(`invoice.email.${key}`, options);
        const customerName = invoice.customerName ?? this.intl.t('invoice.canvas.the-customer');
        const email = new InvoiceEmail(invoice, { intl: this.intl, company: this.currentUser.companyName ?? '' });
        const accept = t(email.isReminder ? 'send-reminder' : 'send');

        this.findReminders(invoice, email);

        return this.modalsManager.show('modals/send-invoice', {
            title: email.isReminder ? t('reminder-title') : t('title', { number: invoice.number }),
            modalClass: 'ledger-ie-modal',
            // It closes itself once it is done: what was typed stays when it was not
            keepOpen: true,
            acceptButtonText: accept,
            acceptButtonIcon: 'paper-plane',
            actionButtons: [{ text: t('test'), wrapperClass: 'ledger-ie-test', onClick: () => this.sendTest(invoice, email) }],
            email,
            customerName,
            canSaveAddress: !email.hadAddress && Boolean(invoice.customer_uuid),
            confirm: async (modal) => {
                if (!email.check()) {
                    return;
                }
                modal.startLoading();
                if (await this.send(invoice, email)) {
                    modal.done();
                } else {
                    modal.stopLoading();
                    this.modalsManager.setOptions({ acceptButtonText: t('again') });
                }
            },
        });
    }

    /** Whether reminders would follow it: as the settings say, unless it was chosen meanwhile. */
    async findReminders(invoice, email) {
        if (!email.canRemind) {
            return;
        }
        try {
            const { is_followed: isFollowed } = await this.fetch.get(`invoices/${invoice.id}/activity`, {}, { namespace: 'ledger/int/v1' });
            if (!email.hasChosenReminds) {
                email.reminds = Boolean(isFollowed);
            }
        } catch {
            // it stays off here, and follows the settings when it is sent
        }
    }

    /** Email it to whoever is writing it, leaving the invoice as it is. */
    @action async sendTest(invoice, email) {
        email.error = null;
        try {
            await this.fetch.post(`invoices/${invoice.id}/send`, { ...email.payload, to: null, cc: [], test: true }, { namespace: 'ledger/int/v1' });
            this.notifications.success(this.intl.t('invoice.email.test-sent'));
        } catch (error) {
            email.error = errorText(error, this.intl.t('invoice.email.failed'));
        }
    }

    /** Email the invoice. Resolves to whether it went; what stopped it is said in the email's dialog. */
    @action async send(invoice, email) {
        email.error = null;
        try {
            await this.fetch.post(`invoices/${invoice.id}/send`, email.payload, { namespace: 'ledger/int/v1' });
        } catch (error) {
            email.error = errorText(error, this.intl.t('invoice.email.failed'));
            return false;
        }

        this.notifications.success(this.intl.t(email.isReminder ? 'invoice.email.reminder-sent' : 'invoice.canvas.sent-to', { number: invoice.number, email: email.to }));
        await this.reload(invoice);
        this.emailsSent++;
        this.universe.trigger('ledger.invoice.sent', invoice);
        this.refresh();
        return true;
    }

    /** Mark a draft as sent without an email: it was handed over some other way. */
    @action async markAsSent(invoice) {
        try {
            await this.fetch.post(`invoices/${invoice.id}/mark-as-sent`, {}, { namespace: 'ledger/int/v1' });
            this.notifications.success(this.intl.t('invoice.canvas.marked-sent', { number: invoice.number }));
            await this.reload(invoice);
            this.universe.trigger('ledger.invoice.sent', invoice);
            this.refresh();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * The invoice as it is on the server. The request before this has already succeeded, so a
     * failed reload is not an error to show: the refresh that follows loads it again.
     */
    async reload(invoice) {
        try {
            await invoice.reload();
        } catch {
            // See above.
        }
    }

    @action async downloadPdf(invoice) {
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

    /** Start a new invoice that says what this one says. */
    @action duplicate(invoice) {
        this.copying = invoice;
        return this.transition.create();
    }

    /** The page the customer gets, in a tab of its own. */
    @action openCustomerPage(invoice) {
        window.open(this.getInvoiceUrl(invoice), '_blank', 'noopener');
    }

    /** Void an invoice nobody has paid, saying why. */
    @action voidInvoice(invoice) {
        const options = {
            title: this.intl.t('invoice.void.title', { number: invoice.number }),
            acceptButtonText: this.intl.t('invoice.void.accept'),
            // It closes itself once it is done: what was typed stays when it was not
            keepOpen: true,
            acceptButtonIcon: 'ban',
            acceptButtonScheme: 'danger',
            declineButtonText: this.intl.t('invoice.void.keep'),
            reason: '',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.fetch.post(`invoices/${invoice.id}/void`, { reason: options.reason || null }, { namespace: 'ledger/int/v1' });
                    this.notifications.success(this.intl.t('invoice.void.done', { number: invoice.number }));
                    await this.reload(invoice);
                    this.universe.trigger('ledger.invoice.voided', invoice);
                    modal.done();
                    this.refresh();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        };

        return this.modalsManager.show('modals/void-invoice', options);
    }

    /** Take money off an issued invoice with a credit note. */
    @action issueCreditNote(invoice) {
        return issueCreditNote(this, invoice, async () => {
            await this.reload(invoice);
            this.refresh();
        });
    }

    /**
     * Ask what is wrong with an issued invoice, then open what puts it right: a credit note, a
     * void, its form or a refund.
     *
     * @param {Model} invoice
     * @param {{ edit: ?Function, refund: ?Function }} ways What the page can do besides
     */
    @action correct(invoice, { edit, refund } = {}) {
        if (!canCorrect(invoice)) {
            this.notifications.warning(this.intl.t('invoice.correct.not-now', { number: invoice.number }));
            return;
        }

        const t = (key, options) => this.intl.t(`invoice.correct.${key}`, options);
        const isPaid = Number(invoice.amount_paid) > 0;
        const choices = [
            { id: 'some', icon: 'file-circle-minus', title: t('some'), note: t(isPaid ? 'some-paid-note' : 'some-note'), run: () => this.issueCreditNote(invoice) },
            isPaid && refund ? { id: 'refund', icon: 'undo', title: t('refund'), note: t('refund-note'), run: refund } : null,
            canVoid(invoice) ? { id: 'void', icon: 'ban', title: t('all'), note: t('all-note'), run: () => this.voidInvoice(invoice) } : null,
            edit ? { id: 'edit', icon: 'pencil', title: t('wording'), note: t('wording-note'), run: edit } : null,
        ].filter(Boolean);

        return this.modalsManager.show('modals/correct-invoice', {
            title: t('title', { number: invoice.number }),
            body: isPaid ? t('about-paid') : t('about', { customer: invoice.customerName ?? this.intl.t('invoice.canvas.the-customer') }),
            hideAcceptButton: true,
            declineButtonText: this.intl.t('common.cancel'),
            choices,
        });
    }

    /** From the list: open the invoice and ask there, where it can also be refunded and edited. */
    @action correctFromList(invoice) {
        this.pending = { id: invoice.id, kind: 'correct' };
        return this.transition.view(invoice);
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
