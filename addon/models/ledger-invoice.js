import Model, { attr, belongsTo, hasMany } from '@ember-data/model';
import { computed } from '@ember/object';
import { format as formatDate, formatDistanceToNow, isValid as isValidDate } from 'date-fns';
import { isVoid } from '../utils/invoice-state';

export default class LedgerInvoiceModel extends Model {
    // -------------------------------------------------------------------------
    // Identifiers
    // -------------------------------------------------------------------------
    @attr('string') uuid;
    @attr('string') public_id;
    @attr('string') number;

    // -------------------------------------------------------------------------
    // Foreign keys
    // -------------------------------------------------------------------------
    @attr('string') customer_uuid;
    @attr('string') customer_type;
    @attr('string') order_uuid;
    @attr('string') order_public_id;
    @attr('string') order_tracking_number;
    @attr('boolean') order_deleted;
    /** Every order it bills, `{ id, label }`, when that is more than one. */
    @attr('raw') orders;
    @attr('string') transaction_uuid;
    @attr('string') template_uuid;

    // -------------------------------------------------------------------------
    // Scalar fields
    // -------------------------------------------------------------------------
    @attr('string') status;
    @attr('string') currency;
    @attr('string') notes;
    @attr('string') terms;
    @attr('number') subtotal; // integer cents
    @attr('number') tax; // integer cents
    @attr('number') total_amount; // integer cents — canonical "total" field
    @attr('number') amount_paid; // integer cents
    @attr('number') balance; // integer cents
    @attr('raw') meta;

    // -------------------------------------------------------------------------
    // Dates
    // -------------------------------------------------------------------------
    @attr('date') date;
    @attr('date') due_date;
    @attr('date') paid_at;
    @attr('date') sent_at;
    @attr('date') viewed_at;
    @attr('date') reminded_at;
    @attr('date') created_at;
    @attr('date') updated_at;

    // -------------------------------------------------------------------------
    // Relationships
    // -------------------------------------------------------------------------
    @hasMany('ledger-invoice-item', { async: false, inverse: 'invoice' }) items;
    // async: true — the customer is a polymorphic morph-to (vendor/contact/etc.).
    // Ember Data cannot resolve it synchronously from the store when the sideloaded
    // record has a different model type than expected, so we let it be async and
    // guard every accessor with optional-chaining (?.).
    @belongsTo('customer', { async: true, polymorphic: true, inverse: null }) customer;
    @belongsTo('template', { async: true, inverse: null }) template;

    // -------------------------------------------------------------------------
    // Monetary aliases
    // -------------------------------------------------------------------------

    /** Alias for total_amount — used by format-currency helpers. */
    @computed('total_amount') get total() {
        return this.total_amount;
    }

    /** What the order is called: its tracking number, else its id. Never its internal uuid. */
    @computed('order_public_id', 'order_tracking_number', 'orders.length') get orderTrackingLabel() {
        if (this.orders?.length > 1) {
            return `${this.orders[0].label} +${this.orders.length - 1}`;
        }
        return this.order_tracking_number ?? this.order_public_id ?? null;
    }

    @computed('order_public_id', 'order_uuid') get orderRouteIdentifier() {
        return this.order_public_id ?? this.order_uuid;
    }

    // -------------------------------------------------------------------------
    // Customer convenience accessors
    // -------------------------------------------------------------------------

    // NOTE: customer is async, so these getters read from the resolved content.
    // Ember Data exposes the resolved record via .content on the proxy, and
    // @computed on 'customer.name' etc. correctly tracks the async proxy.
    @computed('customer.{name,isFulfilled}') get customerName() {
        return this.customer?.get('name') ?? null;
    }

    /** What is still asked for: nothing once it is void. */
    @computed('balance', 'status') get owed() {
        return isVoid(this) ? 0 : Number(this.balance ?? 0);
    }

    @computed('customer.{email,isFulfilled}') get customerEmail() {
        return this.customer?.get('email') ?? null;
    }

    @computed('customer.{phone,isFulfilled}') get customerPhone() {
        return this.customer?.get('phone') ?? null;
    }

    // -------------------------------------------------------------------------
    // Template convenience accessor
    // -------------------------------------------------------------------------

    @computed('template.{name,isFulfilled}') get templateName() {
        return this.template?.get('name') ?? null;
    }

    // -------------------------------------------------------------------------
    // Date helpers — date (invoice date)
    // -------------------------------------------------------------------------
    @computed('date') get invoiceDateAgo() {
        if (!isValidDate(this.date)) {
            return null;
        }
        return formatDistanceToNow(this.date);
    }

    @computed('date') get invoiceDate() {
        if (!isValidDate(this.date)) {
            return null;
        }
        return formatDate(this.date, 'PP');
    }

    /** Alias so templates can use @resource.issuedAt consistently. */
    @computed('date', 'invoiceDate') get issuedAt() {
        return this.invoiceDate;
    }

    @computed('date') get invoiceDateShort() {
        if (!isValidDate(this.date)) {
            return null;
        }
        return formatDate(this.date, 'dd MMM');
    }

    // -------------------------------------------------------------------------
    // Date helpers — due_date
    // -------------------------------------------------------------------------
    @computed('due_date') get dueDateAgo() {
        if (!isValidDate(this.due_date)) {
            return null;
        }
        return formatDistanceToNow(this.due_date);
    }

    @computed('due_date') get dueDate() {
        if (!isValidDate(this.due_date)) {
            return null;
        }
        return formatDate(this.due_date, 'PP');
    }

    @computed('due_date') get dueDateShort() {
        if (!isValidDate(this.due_date)) {
            return null;
        }
        return formatDate(this.due_date, 'dd MMM');
    }

    // -------------------------------------------------------------------------
    // Date helpers — paid_at
    // -------------------------------------------------------------------------
    @computed('paid_at') get paidAtAgo() {
        if (!isValidDate(this.paid_at)) {
            return null;
        }
        return formatDistanceToNow(this.paid_at);
    }

    @computed('paid_at') get paidAt() {
        if (!isValidDate(this.paid_at)) {
            return null;
        }
        return formatDate(this.paid_at, 'PP HH:mm');
    }

    // -------------------------------------------------------------------------
    // Date helpers — sent_at / viewed_at
    // -------------------------------------------------------------------------
    @computed('sent_at') get sentAt() {
        if (!isValidDate(this.sent_at)) {
            return null;
        }
        return formatDate(this.sent_at, 'PP HH:mm');
    }

    @computed('viewed_at') get viewedAt() {
        if (!isValidDate(this.viewed_at)) {
            return null;
        }
        return formatDate(this.viewed_at, 'PP HH:mm');
    }

    // -------------------------------------------------------------------------
    // Date helpers — created_at / updated_at
    // -------------------------------------------------------------------------
    @computed('created_at') get createdAtAgo() {
        if (!isValidDate(this.created_at)) {
            return null;
        }
        return formatDistanceToNow(this.created_at);
    }

    @computed('created_at') get createdAt() {
        if (!isValidDate(this.created_at)) {
            return null;
        }
        return formatDate(this.created_at, 'PP HH:mm');
    }

    @computed('created_at') get createdAtShort() {
        if (!isValidDate(this.created_at)) {
            return null;
        }
        return formatDate(this.created_at, 'dd MMM');
    }

    @computed('updated_at') get updatedAtAgo() {
        if (!isValidDate(this.updated_at)) {
            return null;
        }
        return formatDistanceToNow(this.updated_at);
    }

    @computed('updated_at') get updatedAt() {
        if (!isValidDate(this.updated_at)) {
            return null;
        }
        return formatDate(this.updated_at, 'PP HH:mm');
    }

    // -------------------------------------------------------------------------
    // Status helpers
    // -------------------------------------------------------------------------
    @computed('status') get isOverdue() {
        return this.status === 'overdue';
    }

    @computed('status') get isPaid() {
        return this.status === 'paid';
    }

    @computed('status') get isDraft() {
        return this.status === 'draft';
    }

    @computed('status') get isSent() {
        return this.status === 'sent';
    }

    @computed('status') get isVoid() {
        return this.status === 'void' || this.status === 'cancelled';
    }

    /**
     * Returns a Tailwind colour name appropriate for the current status,
     * compatible with the <Badge @color=...> component.
     */
    @computed('status') get statusBadgeColor() {
        const map = {
            draft: 'gray',
            sent: 'blue',
            viewed: 'indigo',
            partial: 'yellow',
            partial_refund_pending: 'yellow',
            paid: 'green',
            credited: 'gray',
            refund_pending: 'yellow',
            refunded: 'green',
            overdue: 'red',
            cancelled: 'red',
            void: 'red',
        };
        return map[this.status] ?? 'gray';
    }
}
