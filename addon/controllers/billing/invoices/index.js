import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { shellState } from '@fleetbase/ember-ui/services/shell';

const STATUSES = ['draft', 'sent', 'viewed', 'partial', 'overdue', 'paid', 'credited', 'partial_refund_pending', 'refund_pending', 'refunded', 'void', 'cancelled'];
const asWords = (status) => status.charAt(0).toUpperCase() + status.slice(1).replaceAll('_', ' ');
const pad = (n) => String(n).padStart(2, '0');

/**
 * The period a month back from `now` covers, as the list's `created_at` filter
 * ("2026-11-01,2026-11-30 23:59:59"), the summary's start and end, and a label.
 */
export function monthPeriod(offset = 0, now = new Date()) {
    const first = new Date(now.getFullYear(), now.getMonth() - offset, 1);
    const last = new Date(first.getFullYear(), first.getMonth() + 1, 0);
    const start = `${first.getFullYear()}-${pad(first.getMonth() + 1)}-01`;
    const end = `${last.getFullYear()}-${pad(last.getMonth() + 1)}-${pad(last.getDate())}`;

    return {
        id: `${start.slice(0, 7)}`,
        start,
        end,
        filter: `${start},${end} 23:59:59`,
        label: first.toLocaleDateString('en-US', { month: 'short', year: 'numeric' }),
        month: first.toLocaleDateString('en-US', { month: 'short' }),
    };
}

export default class BillingInvoicesIndexController extends Controller {
    @service invoiceActions;
    @service tableContext;
    @service hostRouter;
    @service intl;

    @tracked queryParams = this.invoiceActions.queryParamsFor(['page', 'limit', 'sort', 'query', 'status', 'currency', 'order', 'customer', 'created_at', 'due_date', 'amount']);
    @tracked page = 1;
    @tracked limit = 30;
    @tracked sort = '-created_at';
    @tracked query = null;
    @tracked status = null;
    @tracked currency = null;
    @tracked order = null;
    @tracked customer = null;
    @tracked created_at = null;
    @tracked due_date = null;
    @tracked amount = null;
    @tracked table = null;

    /** S4: on the canvas the invoices are a list card beside the open invoice's document. */
    get isCanvas() {
        return shellState.isCanvas;
    }

    get canvasViews() {
        return [
            { id: 'list', label: this.intl.t('invoice.canvas.list') },
            { id: 'aging', label: this.intl.t('invoice.canvas.aging') },
        ];
    }

    /** The months the Period menu offers: this one and the five before it. */
    get periods() {
        return [0, 1, 2, 3, 4, 5].map((offset) => monthPeriod(offset));
    }

    /** The month the list is filtered to, if `created_at` is one of the offered months. */
    get period() {
        return this.periods.find((period) => period.filter === this.created_at) ?? null;
    }

    get periodLabel() {
        return this.intl.t('invoice.canvas.period', { period: this.period?.label ?? this.intl.t('invoice.canvas.all-time') });
    }

    get periodItems() {
        return [
            ...this.periods.map((period) => ({ label: period.label, checked: this.period?.id === period.id, action: () => this.setPeriod(period) })),
            { separator: true },
            { label: this.intl.t('invoice.canvas.all-time'), checked: !this.created_at, action: () => this.setPeriod(null) },
        ];
    }

    get statusLabel() {
        return this.status ? asWords(this.status) : this.intl.t('invoice.canvas.any-status');
    }

    get statusItems() {
        return [
            { label: this.intl.t('invoice.canvas.any-status'), checked: !this.status, action: () => this.setStatus(null) },
            { separator: true },
            ...STATUSES.map((status) => ({ label: asWords(status), checked: this.status === status, action: () => this.setStatus(status) })),
        ];
    }

    @action setStatus(status) {
        this.status = status;
        this.page = 1;
    }

    @action setPeriod(period) {
        this.created_at = period?.filter ?? null;
        this.page = 1;
    }

    @action switchView(id) {
        if (id === 'aging') {
            return this.hostRouter.transitionTo('console.ledger.reports.ar-aging');
        }
    }

    @action createInvoice() {
        return this.invoiceActions.transition.create();
    }

    get actionButtons() {
        return [
            {
                id: 'refresh',
                icon: 'refresh',
                onClick: this.invoiceActions.refresh,
                helpText: this.intl.t('common.refresh'),
            },
            {
                id: 'create',
                text: this.intl.t('common.new'),
                type: 'primary',
                icon: 'plus',
                onClick: this.invoiceActions.transition.create,
            },
        ];
    }

    get bulkActions() {
        const selected = this.tableContext.getSelectedRows();
        return [
            {
                id: 'bulk-delete',
                label: this.intl.t('common.delete-selected-count', { count: selected.length }),
                class: 'text-red-500',
                fn: this.invoiceActions.bulkDelete,
            },
        ];
    }

    get columns() {
        return [
            {
                id: 'number',
                sticky: true,
                label: this.intl.t('column.number'),
                valuePath: 'number',
                cellComponent: 'table/cell/anchor',
                action: this.invoiceActions.transition.view,
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'number',
                filterComponent: 'filter/string',
            },
            {
                id: 'customer-name',
                label: this.intl.t('column.customer'),
                valuePath: 'customerName',
                resizable: true,
                sortable: false,
                filterable: true,
                filterParam: 'customer',
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select customer',
                model: 'customer',
            },
            {
                id: 'order-tracking-label',
                label: 'Order',
                valuePath: 'orderTrackingLabel',
                cellComponent: 'table/cell/anchor',
                action: this.viewOrder,
                resizable: true,
                sortable: false,
                filterable: true,
                filterParam: 'order',
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select order',
                model: 'order',
                modelNamePath: 'tracking',
            },
            {
                id: 'status',
                label: this.intl.t('column.status'),
                valuePath: 'status',
                cellComponent: 'table/cell/status',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'status',
                filterComponent: 'filter/select',
                filterOptions: [
                    { label: 'Draft', value: 'draft' },
                    { label: 'Sent', value: 'sent' },
                    { label: 'Viewed', value: 'viewed' },
                    { label: 'Partial', value: 'partial' },
                    { label: 'Paid', value: 'paid' },
                    { label: 'Partial Refund Pending', value: 'partial_refund_pending' },
                    { label: 'Refund Pending', value: 'refund_pending' },
                    { label: 'Refunded', value: 'refunded' },
                    { label: 'Overdue', value: 'overdue' },
                    { label: 'Void', value: 'void' },
                    { label: 'Cancelled', value: 'cancelled' },
                ],
            },
            {
                id: 'total',
                label: this.intl.t('column.total'),
                valuePath: 'total',
                cellComponent: 'table/cell/currency',
                currencyPath: 'currency',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'amount',
                filterComponent: 'filter/range',
                min: 0,
                max: 10000000,
                step: 100,
                minLabel: 'Min',
                maxLabel: 'Max',
            },
            {
                id: 'currency',
                label: this.intl.t('column.currency'),
                valuePath: 'currency',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'currency',
                filterComponent: 'filter/string',
            },
            {
                id: 'balance',
                label: this.intl.t('column.balance'),
                valuePath: 'balance',
                cellComponent: 'table/cell/currency',
                currencyPath: 'currency',
                resizable: true,
                sortable: true,
            },
            {
                id: 'due-date',
                label: this.intl.t('column.due-date'),
                valuePath: 'dueDate',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'due_date',
                filterComponent: 'filter/date',
            },
            {
                id: 'invoice-date',
                label: this.intl.t('column.invoice-date'),
                valuePath: 'invoiceDate',
                resizable: true,
                sortable: true,
            },
            {
                id: 'created-at',
                label: this.intl.t('column.created-at'),
                valuePath: 'createdAt',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'created_at',
                filterComponent: 'filter/date',
            },
            {
                id: 'row-actions',
                label: '',
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('common.resource-actions', { resource: this.intl.t('resource.invoice') }),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                sortable: false,
                filterable: false,
                resizable: false,
                searchable: false,
                actions: [
                    {
                        id: 'view',
                        label: this.intl.t('common.view-resource', { resource: this.intl.t('resource.invoice') }),
                        icon: 'eye',
                        fn: this.invoiceActions.transition.view,
                        permission: 'ledger view invoice',
                    },
                    {
                        id: 'edit',
                        label: this.intl.t('common.edit-resource', { resource: this.intl.t('resource.invoice') }),
                        icon: 'pencil',
                        fn: this.invoiceActions.transition.edit,
                        permission: 'ledger update invoice',
                    },
                    {
                        id: 'record-payment',
                        label: 'Record Payment',
                        icon: 'check-circle',
                        fn: this.invoiceActions.recordPayment,
                        permission: 'ledger update invoice',
                    },
                    {
                        id: 'preview-invoice',
                        label: 'Preview Invoice',
                        icon: 'file-invoice',
                        fn: this.invoiceActions.previewInvoice,
                        permission: 'ledger view invoice',
                    },
                    {
                        id: 'copy-invoice-url',
                        label: this.intl.t('invoice.actions.copy-invoice-url'),
                        icon: 'link',
                        fn: this.invoiceActions.copyInvoiceUrl,
                        permission: 'ledger view invoice',
                    },
                    {
                        id: 'delete',
                        label: this.intl.t('common.delete-resource', { resource: this.intl.t('resource.invoice') }),
                        icon: 'trash',
                        fn: this.invoiceActions.delete,
                        className: 'text-red-500 hover:text-red-700',
                        permission: 'ledger delete invoice',
                    },
                ],
            },
        ];
    }

    @action viewOrder(invoice) {
        const orderId = invoice?.orderRouteIdentifier;
        if (!orderId) {
            return;
        }

        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', orderId);
    }
}
