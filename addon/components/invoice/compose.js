import InvoiceLineItemsComponent from './line-items';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { addDays, differenceInCalendarDays, isValid } from 'date-fns';
import { itemsOf, taxLabel } from '../../utils/invoice-state';
import nameCrumb from '../../utils/name-crumb';

const TERMS = [0, 7, 14, 30, 45, 60, 90];
const CUSTOM = 'custom';

const isBlank = (item) => !item.description?.trim() && !item.computedAmount;

/**
 * A line as it is drawn. The price field keeps its own text while it is typed in, so it is given
 * the price the line started with and only reports from then on.
 */
class LineRow {
    @tracked wasRefused = false;

    constructor(item) {
        this.item = item;
        this.startPrice = item.unit_price;
    }

    get isBadDescription() {
        return this.wasRefused && !this.item.description?.trim();
    }

    get isBadPrice() {
        return this.wasRefused && !this.isBadDescription && !this.item.computedAmount;
    }
}

/**
 * `Invoice::Compose`: writing or changing an invoice on the canvas, with the page its customer
 * gets beside it as it is written.
 *
 * - `@resource` the invoice, `@controller` its controller, `@registerRef(form)`.
 * - `@title`, `@isNew`, `@isSaving`.
 * - `@onSave()`, `@onSaveAndSend()`, `@onCancel()`; `@onCredit()` for an invoice its customer has.
 */
export default class InvoiceComposeComponent extends InvoiceLineItemsComponent {
    @service currentUser;
    @service intl;

    @tracked currency = this.args.resource?.currency ?? 'USD';
    /** The order picked here, or a stand-in for the one the invoice already has. */
    @tracked order = this.args.resource?.order_uuid ? { id: this.args.resource.order_uuid, tracking: this.args.resource.orderTrackingLabel } : null;
    @tracked isCustomTerm = false;
    @tracked isPreviewing = false;
    @tracked hasTouched = false;

    /** The lines it started with, to put back what was removed. */
    #saved = [];
    #rows = new WeakMap();

    constructor() {
        super(...arguments);
        const items = itemsOf(this.args.resource);
        this.#saved = items;
        this.items = items.length || !this.args.isNew ? items : [this.store.createRecord('ledger-invoice-item', { description: '', quantity: 1, unit_price: '0', tax_rate: 0 })];
    }

    /** An invoice being changed names its window by its number, not its id. */
    @action nameCrumb() {
        nameCrumb(this, this.args.resource?.number);
    }

    // ── What the controller asks of the form ────────────────────────────────

    /** Something was written that closing would lose. */
    get isDirty() {
        return this.hasTouched || (!this.args.isNew && (this.args.resource?.hasDirtyAttributes || this.items.some((item) => item.hasDirtyAttributes)));
    }

    /** Hands the lines to the invoice to save. Throws, with every line's problem marked, when they are not finished. */
    syncItemsToInvoice(invoice) {
        const blank = this.items.filter(isBlank);
        const kept = this.items.filter((item) => !isBlank(item));
        kept.forEach((item) => (this.rowOf(item).wasRefused = true));

        const message = this.problem ?? (kept.length ? null : this.intl.t('invoice.form.add-one'));
        if (message) {
            const error = new Error(message);
            error.errors = [message];
            throw error;
        }

        blank.forEach((item) => this.removeItem(item));
        invoice.items = kept;
    }

    /** Puts everything back as it was saved. */
    rollback() {
        const invoice = this.args.resource;
        new Set([...this.items, ...this.#saved]).forEach((item) => (item.isNew ? item.unloadRecord() : item.rollbackAttributes()));
        if (invoice.isNew) {
            invoice.unloadRecord();
        } else {
            invoice.items = this.#saved;
            invoice.rollbackAttributes();
        }
    }

    // ── What is on screen ───────────────────────────────────────────────────

    get rows() {
        return this.items.map((item) => this.rowOf(item));
    }

    rowOf(item) {
        if (!this.#rows.has(item)) {
            this.#rows.set(item, new LineRow(item));
        }
        return this.#rows.get(item);
    }

    get problem() {
        const row = this.rows.find((entry) => entry.isBadPrice || entry.isBadDescription);
        if (!row) {
            return null;
        }
        return row.isBadPrice ? this.intl.t('invoice.form.no-price', { name: row.item.description.trim() }) : this.intl.t('invoice.form.no-description');
    }

    /** The page beside the form shows the lines as written, less the ones still empty. */
    get paperItems() {
        return this.items.filter((item) => !isBlank(item));
    }

    get taxLabel() {
        return taxLabel(this.items);
    }

    get canSend() {
        return Boolean(this.args.resource?.customerEmail);
    }

    get sendHint() {
        return this.canSend ? null : this.intl.t(this.args.resource?.customerName ? 'invoice.form.needs-email' : 'invoice.form.needs-customer');
    }

    /** The customer already has this invoice: a change is seen at the link they were sent. */
    get warning() {
        const invoice = this.args.resource;
        if (this.args.isNew || !invoice || invoice.status === 'draft') {
            return null;
        }
        const customer = invoice.customerName ?? this.intl.t('invoice.canvas.the-customer');
        return this.intl.t(invoice.viewed_at ? 'invoice.form.opened' : 'invoice.form.was-sent', { customer });
    }

    // ── Its dates ───────────────────────────────────────────────────────────

    get termDays() {
        const { date, due_date: due } = this.args.resource;
        return isValid(date) && isValid(due) ? differenceInCalendarDays(due, date) : null;
    }

    get term() {
        const days = this.termDays;
        return this.isCustomTerm || !TERMS.includes(days) ? CUSTOM : String(days);
    }

    get terms() {
        return [
            ...TERMS.map((days) => ({ value: String(days), label: days === 0 ? this.intl.t('invoice.form.on-receipt') : this.intl.t('invoice.form.days', { count: days }) })),
            { value: CUSTOM, label: this.intl.t('invoice.form.custom-term') },
        ];
    }

    @action setTerm(value) {
        this.hasTouched = true;
        this.isCustomTerm = value === CUSTOM;
        if (value !== CUSTOM) {
            const invoice = this.args.resource;
            invoice.due_date = addDays(isValid(invoice.date) ? invoice.date : new Date(), Number(value));
        }
    }

    @action setIssued({ date }) {
        const invoice = this.args.resource;
        const days = this.isCustomTerm ? null : this.termDays;
        this.hasTouched = true;
        invoice.date = date ?? null;
        // The due date keeps its distance.
        if (date && days !== null) {
            invoice.due_date = addDays(date, days);
        }
    }

    @action setDue({ date }) {
        this.hasTouched = true;
        this.isCustomTerm = false;
        this.args.resource.due_date = date ?? null;
    }

    // ── Who it is for ───────────────────────────────────────────────────────

    @action setCustomer(customer) {
        this.hasTouched = true;
        this.args.resource.customer = customer ?? null;
        this.args.resource.customer_uuid = customer?.id ?? null;
    }

    @action async setOrder(order) {
        const invoice = this.args.resource;
        this.hasTouched = true;
        this.order = order ?? null;
        invoice.order_uuid = order ? (order.uuid ?? order.id) : null;
        invoice.order_public_id = order?.public_id ?? null;
        invoice.order_tracking_number = order?.tracking ?? null;

        // An invoice without a customer takes the order's.
        const customerId = order?.customer_uuid;
        if (customerId && !invoice.customerName) {
            try {
                const found = await this.store.query('customer', { query: order.customer_name ?? order.customer?.get?.('name') ?? '', limit: 25 });
                const customer = Array.from(found).find((entry) => entry.id === customerId);
                if (customer && this.order === order && !invoice.customerName) {
                    this.setCustomer(customer);
                }
            } catch {
                // They choose the customer themselves.
            }
        }
    }

    // ── The rest ────────────────────────────────────────────────────────────

    @action setCurrency(code) {
        this.hasTouched = true;
        this.currency = code;
        this.args.resource.currency = code;
    }

    @action setTemplate(template) {
        this.hasTouched = true;
        this.args.resource.template = template ?? null;
        this.args.resource.template_uuid = template?.id ?? null;
    }

    @action setText(field, event) {
        this.hasTouched = true;
        this.args.resource[field] = event.target.value;
    }

    @action setDescription(item, event) {
        this.hasTouched = true;
        item.description = event.target.value;
    }

    /** The price field reports itself as it is drawn; only a change is one. */
    @action setPrice(item, cents) {
        if (Number(cents) !== Number(item.unit_price)) {
            this.hasTouched = true;
            this.updateUnitPrice(item, String(cents));
        }
    }

    @action setQuantity(item, event) {
        this.hasTouched = true;
        this.updateQuantity(item, event);
    }

    @action setTaxRate(item, event) {
        this.hasTouched = true;
        this.updateTaxRate(item, event);
    }

    /** A new line is taxed as the one above it. */
    @action addLine() {
        const rate = this.items.at(-1)?.tax_rate ?? 0;
        this.addItem();
        this.items.at(-1).tax_rate = rate;
        this.hasTouched = true;
    }

    @action removeLine(item) {
        this.hasTouched = true;
        this.removeItem(item);
        if (!this.items.length) {
            this.addItem();
        }
    }

    @action togglePreview() {
        this.isPreviewing = !this.isPreviewing;
    }
}
