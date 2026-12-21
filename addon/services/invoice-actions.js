import ResourceActionService from '@fleetbase/ember-core/services/resource-action';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { isArray } from '@ember/array';
import { tracked } from '@glimmer/tracking';
import { format } from 'date-fns';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import { registeredPanelTabs } from '../utils/extension-registry';
import { issueCreditNote } from '../utils/credit-notes';
import { canCorrect, canRemind, canSend, canVoid } from '../utils/invoice-state';
import InvoiceEmail from '../utils/invoice-email';
import InvoiceNotice from '../utils/invoice-notice';
import InvoicePayment from '../utils/invoice-payment';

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
        const written = new InvoicePayment(invoice);
        const modalOptions = {
            title: this.intl.t('invoice.pay.title'),
            acceptButtonText: this.intl.t('invoice.sheet.record-payment'),
            // It closes itself once it is done: what was typed stays when it was not
            keepOpen: true,
            acceptButtonIcon: 'check-circle',
            invoice,
            payment: written,
            // The amount field keeps its own text while it is typed in
            startAmount: invoice.balance ?? 0,
            amount: invoice.balance ?? 0,
            paymentMethod: (paymentMethodOptions.find((method) => method.value === 'bank_transfer') ?? paymentMethodOptions[0])?.value,
            reference: '',
            paidAt: null,
            extra: {},
            paymentMethodOptions,
            setAmount: (centsValue) => {
                modalOptions.amount = centsValue;
                written.amount = Number(centsValue) || 0;
                this.modalsManager.setOptions({ acceptButtonDisabled: !written.isReady });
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
                written.error = null;
                modal.startLoading();
                try {
                    const payment = {
                        ...modalOptions.extra,
                        amount: modalOptions.amount,
                        payment_method: modalOptions.paymentMethod,
                        reference: modalOptions.reference || null,
                        ...(modalOptions.paidAt ? { paid_at: modalOptions.paidAt } : {}),
                        ...(written.emailsReceipt ? { email_receipt: true } : {}),
                    };

                    const answer = await this.fetch.post(`invoices/${invoice.id}/record-payment`, payment, { namespace: 'ledger/int/v1' });
                    await this.reload(invoice);
                    const said = { amount: formatCurrency(payment.amount, invoice.currency), number: invoice.number };
                    this.notifications.success(this.intl.t(invoice.status === 'paid' ? 'invoice.pay.done-paid' : 'invoice.pay.done', said));
                    if (answer?.receipt?.error) {
                        this.notifications.warning(this.intl.t('invoice.receipt.not-sent', { why: answer.receipt.error }));
                    }
                    this.emailsSent++;
                    this.universe.trigger('ledger.invoice.payment_recorded', invoice, payment);
                    modal.done();
                    this.refresh();
                } catch (error) {
                    written.error = errorText(error, this.intl.t('invoice.pay.failed'));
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

    /** Ask who a receipt or statement goes to, then send it. */
    #sendNotice({ title, about, accept, notice, path, payload = {}, done }) {
        return this.modalsManager.show('modals/send-notice', {
            title,
            about,
            notice,
            modalClass: 'ledger-ie-modal',
            // It closes itself once it is done: what was typed stays when it was not
            keepOpen: true,
            acceptButtonText: accept,
            acceptButtonIcon: 'paper-plane',
            confirm: async (modal) => {
                if (!notice.check()) {
                    return;
                }
                notice.error = null;
                modal.startLoading();
                try {
                    const { sent_to: email } = await this.fetch.post(path, { ...payload, ...notice.payload }, { namespace: 'ledger/int/v1' });
                    this.notifications.success(done(email));
                    this.emailsSent++;
                    modal.done();
                } catch (error) {
                    notice.error = errorText(error, this.intl.t('invoice.email.failed'));
                    modal.stopLoading();
                }
            },
        });
    }

    /** Email the customer that their payment arrived. */
    @action sendReceipt(invoice) {
        const t = (key, options) => this.intl.t(`invoice.receipt.${key}`, options);
        return this.#sendNotice({
            title: t('title'),
            about: t('about', { number: invoice.number }),
            accept: t('send'),
            notice: new InvoiceNotice({ to: invoice.customerEmail }),
            path: `invoices/${invoice.id}/send-receipt`,
            done: (email) => t('sent', { email }),
        });
    }

    /** Email a customer everything they still owe. `customer` is a line of `Invoice::Aging`. */
    @action sendStatement(customer) {
        const t = (key, options) => this.intl.t(`invoice.statement.${key}`, options);
        const name = customer.customer_name ?? this.intl.t('invoice.canvas.the-customer');
        return this.#sendNotice({
            title: t('title', { customer: name }),
            about: t('about', { count: customer.count }),
            accept: t('send'),
            notice: new InvoiceNotice({ to: customer.customer_email, message: t('message') }),
            path: 'invoices/send-statement',
            payload: { customer: customer.customer_uuid },
            done: (email) => t('sent', { email }),
        });
    }

    /** Email several: drafts are sent, ones that are out get a reminder, the rest are left out. */
    @action sendSeveral(invoices) {
        const t = (key, options) => this.intl.t(`invoice.several.${key}`, options);
        const waiting = invoices.filter((invoice) => canSend(invoice) || canRemind(invoice));
        const isReminders = waiting.every(canRemind);
        if (!waiting.length) {
            this.notifications.warning(t('nothing-to-send'));
            return;
        }
        const names = [...new Set(waiting.map((invoice) => invoice.customerName).filter(Boolean))];
        return this.modalsManager.confirm({
            title: t(isReminders ? 'remind-title' : 'send-title', { count: waiting.length }),
            body: [
                names.length ? t('to', { customers: this.intl.formatList(names) }) : null,
                waiting.length < invoices.length ? t('left-out', { count: invoices.length - waiting.length }) : null,
            ]
                .filter(Boolean)
                .join(' '),
            acceptButtonText: t(isReminders ? 'remind' : 'send'),
            keepOpen: true,
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    const { sent, failed } = await this.fetch.post('invoices/send-several', { ids: waiting.map((invoice) => invoice.id) }, { namespace: 'ledger/int/v1' });
                    if (sent.length) {
                        const customers = [...new Set(sent.map((entry) => entry.customer ?? entry.number))];
                        this.notifications.success(t(isReminders ? 'reminded' : 'sent', { customers: this.intl.formatList(customers) }));
                    }
                    if (failed.length) {
                        this.notifications.warning(t('not-sent', { list: failed.map((entry) => `${entry.number}: ${entry.error}`).join(' ') }));
                    }
                    modal.done();
                    this.emailsSent++;
                    this.refresh();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /** Several invoices as PDFs in one file. */
    @action async downloadSeveral(invoices) {
        try {
            await this.fetch.download(
                'invoices/pdf-several',
                { ids: invoices.map((invoice) => invoice.id) },
                { method: 'POST', fileName: 'invoices.zip', mimeType: 'application/zip', namespace: 'ledger/int/v1' }
            );
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    // ── Billing orders ──────────────────────────────────────────────────────

    /**
     * Pick delivered orders nobody has billed yet. `use(orders)` gets them; the dialog closes when
     * it resolves to anything but `false`.
     */
    @action pickOrders({ use, ...options }) {
        let picked = [];
        return this.modalsManager.show('modals/pick-orders', {
            title: this.intl.t('invoice.bill.pick-title'),
            modalClass: 'ledger-ie-modal',
            keepOpen: true,
            acceptButtonText: this.intl.t('invoice.bill.accept', { count: 0 }),
            acceptButtonDisabled: true,
            onPick: (orders) => (picked = orders),
            ...options,
            confirm: async (modal) => {
                modal.startLoading();
                if ((await use(picked)) === false) {
                    modal.stopLoading();
                } else {
                    modal.done();
                }
            },
        });
    }

    /** Pick orders and make their invoice. */
    @action billOrder() {
        return this.pickOrders({ use: (orders) => this.billOrders(orders, { isTogether: true }) });
    }

    /** Make a draft for each order, or one for all of them. Resolves to whether any was made. */
    @action async billOrders(orders, { isTogether = false } = {}) {
        const t = (key, options) => this.intl.t(`invoice.bill.${key}`, options);
        try {
            const { invoices, failed } = await this.fetch.post('invoices/bill-orders', { orders: orders.map((order) => order.id), together: isTogether }, { namespace: 'ledger/int/v1' });
            this.notifications.success(invoices.length === 1 ? t('made-one', { number: invoices[0].number }) : t('made', { count: invoices.length }));
            if (failed.length) {
                this.notifications.warning(failed.map((entry) => entry.error).join(' '));
            }
            this.universe.trigger('ledger.invoice.created', invoices);
            this.refresh();
            return true;
        } catch (error) {
            this.notifications.serverError(error);
            return false;
        }
    }

    /** Keep an order out of the orders to bill, or put it back. Resolves to whether it worked. */
    @action async setBillable(order, isBillable) {
        try {
            await this.fetch.post('invoices/not-billable', { order: order.id, is_billable: isBillable }, { namespace: 'ledger/int/v1' });
            return true;
        } catch (error) {
            this.notifications.serverError(error);
            return false;
        }
    }

    /** Pay an invoice with credit its customer kept. `credit` is what the server says of it. */
    @action useCredit(invoice, credit) {
        const t = (key, options) => this.intl.t(`invoice.credit.${key}`, options);
        const amount = formatCurrency(credit.usable, invoice.currency);
        return this.modalsManager.confirm({
            title: t('title', { amount, number: invoice.number }),
            body: t(credit.usable >= Number(invoice.balance) ? 'pays-it' : 'pays-part', { left: formatCurrency(Number(invoice.balance) - credit.usable, invoice.currency) }),
            acceptButtonText: t('use'),
            keepOpen: true,
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.fetch.post(`invoices/${invoice.id}/use-credit`, {}, { namespace: 'ledger/int/v1' });
                    this.notifications.success(t('used', { amount, number: invoice.number }));
                    await this.reload(invoice);
                    this.emailsSent++;
                    modal.done();
                    this.refresh();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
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
