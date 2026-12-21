import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { addDays, format } from 'date-fns';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import { OPEN_STATUSES, STATUS_OPTIONS, canCorrect, canEdit, canRecordPayment, canRemind, canSend, canVoid } from '../../../utils/invoice-state';

const OPEN = OPEN_STATUSES.join(',');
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

    @tracked queryParams = this.invoiceActions.queryParamsFor([
        'page',
        'limit',
        'sort',
        'query',
        'status',
        'currency',
        'order',
        'customer',
        'created_at',
        'due_date',
        'paid_at',
        'amount',
        'view',
    ]);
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
    @tracked paid_at = null;
    @tracked amount = null;
    @tracked view = 'list';
    @tracked table = null;

    /** On the canvas the invoices are a table under what is owed, or the ones that need something. */
    get isCanvas() {
        return shellState.isCanvas;
    }

    get canvasViews() {
        return [
            { id: 'list', label: this.intl.t('invoice.canvas.list') },
            { id: 'todo', label: this.intl.t('invoice.canvas.todo') },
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
        return this.period?.label ?? this.intl.t('invoice.canvas.any-date');
    }

    get periodItems() {
        return [
            ...this.periods.map((period) => ({ label: period.label, checked: this.period?.id === period.id, action: () => this.setPeriod(period) })),
            { separator: true },
            { label: this.intl.t('invoice.canvas.any-date'), checked: !this.created_at, action: () => this.setPeriod(null) },
        ];
    }

    /** Due within a week, as the list's `due_date` filter. */
    get soon() {
        const now = new Date();
        return `${format(now, 'yyyy-MM-dd')},${format(addDays(now, 7), 'yyyy-MM-dd')} 23:59:59`;
    }

    /** What each figure over the list filters it to. */
    get tileFilters() {
        const month = this.period ?? monthPeriod(0);
        const filter = (status, due_date = null, paid_at = null) => ({ status, due_date, paid_at });
        return {
            outstanding: filter(OPEN),
            overdue: filter('overdue'),
            'due-soon': filter(OPEN, this.soon),
            drafts: filter('draft'),
            paid: filter(null, null, month.filter),
        };
    }

    /** The figure the list is filtered to, if its filters are one's. */
    get tile() {
        const found = Object.entries(this.tileFilters).find(([, filter]) => Object.entries(filter).every(([key, value]) => (this[key] ?? null) === value));
        return found?.[0] ?? null;
    }

    /** Filter the list to a figure, or show everything when it already is. */
    @action selectTile(id) {
        const filter = this.tile === id ? { status: null, due_date: null, paid_at: null } : this.tileFilters[id];
        Object.assign(this, filter, { page: 1 });
    }

    @action setPeriod(period) {
        this.created_at = period?.filter ?? null;
        this.page = 1;
    }

    @action switchView(id) {
        this.view = id;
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

    /** New invoice is in the pill above. */
    get canvasButtons() {
        return this.actionButtons.filter((button) => button.id !== 'create');
    }

    get bulkActions() {
        const selected = this.tableContext.getSelectedRows();
        return [
            ...(this.isCanvas
                ? [
                      {
                          id: 'bulk-send',
                          label: this.intl.t('invoice.several.send'),
                          icon: 'paper-plane',
                          fn: (rows) => this.invoiceActions.sendSeveral(rows ?? this.tableContext.getSelectedRows()),
                      },
                      {
                          id: 'bulk-pdf',
                          label: this.intl.t('invoice.several.pdf'),
                          icon: 'download',
                          fn: (rows) => this.invoiceActions.downloadSeveral(rows ?? this.tableContext.getSelectedRows()),
                      },
                  ]
                : []),
            {
                id: 'bulk-delete',
                label: this.intl.t('common.delete-selected-count', { count: selected.length }),
                class: 'text-red-500',
                fn: this.invoiceActions.bulkDelete,
            },
        ];
    }

    get canvasColumns() {
        const t = (key) => this.intl.t(`invoice.list.${key}`);
        const actions = this.invoiceActions;
        const date = (id, label, field, extra = {}) => ({
            id,
            label,
            valuePath: field,
            sortParam: field,
            cellComponent: 'table/cell/invoice-date',
            resizable: true,
            sortable: true,
            ...extra,
        });
        const money = (id, label, field, extra = {}) => ({
            id,
            label,
            valuePath: field,
            sortParam: field,
            cellComponent: 'table/cell/currency',
            currencyPath: 'currency',
            cellClassNames: 'ledger-iv-money',
            headerClass: 'ledger-iv-money',
            width: 100,
            resizable: true,
            sortable: true,
            ...extra,
        });
        const byDate = (param) => ({ filterable: true, filterParam: param, filterComponent: 'filter/date' });

        return [
            {
                id: 'number',
                sticky: true,
                label: t('invoice'),
                valuePath: 'number',
                cellComponent: 'table/cell/anchor',
                action: actions.transition.view,
                anchorSpanClass: 'ledger-iv-cell',
                width: 118,
                resizable: true,
                sortable: true,
            },
            {
                id: 'customer-name',
                label: t('customer'),
                valuePath: 'customerName',
                width: 118,
                resizable: true,
                sortable: false,
                filterable: true,
                filterParam: 'customer',
                filterComponent: 'filter/model',
                filterComponentPlaceholder: t('select-customer'),
                model: 'customer',
            },
            {
                id: 'order-tracking-label',
                label: t('order'),
                valuePath: 'orderTrackingLabel',
                width: 140,
                cellComponent: 'table/cell/anchor',
                action: this.viewOrder,
                anchorSpanClass: 'ledger-iv-cell is-order',
                resizable: true,
                sortable: false,
                filterable: true,
                filterParam: 'order',
                filterComponent: 'filter/model',
                filterComponentPlaceholder: t('select-order'),
                model: 'order',
                modelNamePath: 'tracking',
            },
            date('invoice-date', t('issued'), 'date', { width: 84 }),
            {
                id: 'due-date',
                label: t('due'),
                valuePath: 'due_date',
                sortParam: 'due_date',
                cellComponent: 'table/cell/invoice-due',
                width: 132,
                resizable: true,
                sortable: true,
                ...byDate('due_date'),
            },
            money('total', t('amount'), 'total_amount', {
                filterable: true,
                filterParam: 'amount',
                filterComponent: 'filter/range',
                min: 0,
                max: 10000000,
                step: 100,
                minLabel: 'Min',
                maxLabel: 'Max',
            }),
            money('balance', t('owed'), 'owed', { sortParam: 'balance', cellClassNames: 'ledger-iv-money is-owed' }),
            {
                id: 'status',
                label: t('status'),
                valuePath: 'status',
                cellComponent: 'table/cell/invoice-status',
                width: 104,
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'status',
                filterComponent: 'filter/multi-option',
                filterOptions: STATUS_OPTIONS,
            },
            date('sent-at', t('sent-on'), 'sent_at', { hidden: true }),
            date('viewed-at', t('viewed-on'), 'viewed_at', { hidden: true }),
            date('paid-at', t('paid-on'), 'paid_at', { hidden: true, ...byDate('paid_at') }),
            date('created-at', t('created-on'), 'created_at', { hidden: true, ...byDate('created_at') }),
            {
                id: 'currency',
                label: t('currency'),
                valuePath: 'currency',
                hidden: true,
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'currency',
                filterComponent: 'filter/string',
            },
            {
                id: 'row-actions',
                label: '',
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: t('actions'),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                sortable: false,
                filterable: false,
                resizable: false,
                searchable: false,
                actions: this.canvasRowActions,
            },
        ];
    }

    /** What can be done with a row: only what its invoice allows. */
    get canvasRowActions() {
        const t = (key) => this.intl.t(`invoice.sheet.${key}`);
        const actions = this.invoiceActions;
        const may = 'ledger update invoice';
        return [
            { id: 'view', label: t('open'), icon: 'eye', fn: actions.transition.view, permission: 'ledger view invoice' },
            { id: 'send', label: t('send'), icon: 'paper-plane', fn: actions.confirmSend, isVisible: canSend, permission: may },
            { id: 'record-payment', label: t('record-payment'), icon: 'credit-card', fn: actions.recordPayment, isVisible: canRecordPayment, permission: may },
            { id: 'remind', label: t('remind'), icon: 'bell', fn: actions.confirmSend, isVisible: canRemind, permission: may },
            { id: 'copy-invoice-url', label: t('copy-link'), icon: 'link', fn: actions.copyInvoiceUrl, permission: 'ledger view invoice' },
            { id: 'download', label: t('download'), icon: 'download', fn: actions.downloadPdf, permission: 'ledger view invoice' },
            { id: 'edit', label: t('edit'), icon: 'pencil', fn: actions.transition.edit, isVisible: canEdit, permission: may },
            { separator: true },
            { id: 'correct', label: t('correct'), icon: 'file-circle-minus', fn: actions.correctFromList, isVisible: canCorrect, permission: may },
            { id: 'void', label: t('void'), icon: 'ban', class: 'ledger-iv-danger', fn: actions.voidInvoice, isVisible: canVoid, permission: may },
            { id: 'delete', label: t('delete'), icon: 'trash', class: 'ledger-iv-danger', fn: actions.delete, isVisible: canSend, permission: 'ledger delete invoice' },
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
