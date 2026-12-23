import { MenuItem, Widget, ExtensionComponent } from '@fleetbase/ember-core/contracts';

/*
 * The console's extensions generator copies this file verbatim into the host app, where the
 * engine is not loaded yet: it may only import host-available modules (no relative imports).
 * Anything the engine shares with it is defined here and re-exported from `utils/ledger-pages`.
 */

/**
 * Ledger's page tree for the canvas shell's dock flyout and settings rail.
 *
 * The classic layout lists the same pages in Ledger's own sidebar (the application
 * controller's `coreNavigationItems`). In the canvas layout the dock flyout reads them
 * from the `engine:ledger` menu registry, so they are registered as menu panels by
 * `registerLedgerPages`. The settings rail lists the pages whose route has a `settings`
 * segment, under their `group`.
 *
 * Each item: [translation key or label, icon, route (relative to console.ledger), permission, group].
 */
export const LEDGER_PAGE_SECTIONS = [
    {
        slug: 'overview',
        title: 'common.overview',
        icon: 'chart-simple',
        items: [['menu.dashboard', 'chart-simple', 'home']],
    },
    {
        slug: 'billing',
        title: 'menu.billing',
        icon: 'file-invoice-dollar',
        items: [
            ['menu.invoices', 'file-invoice-dollar', 'billing.invoices'],
            ['resource.invoice-templates', 'file-code', 'billing.invoice-templates'],
        ],
    },
    {
        slug: 'payments',
        title: 'menu.payments',
        icon: 'money-bill-transfer',
        items: [
            ['common.transactions', 'money-bill-transfer', 'payments.transactions'],
            ['menu.wallets', 'wallet', 'payments.wallets'],
            ['driver-cash.title', 'money-bill-wave', 'payments.driver-cash'],
            ['driver-cash.desk-title', 'cash-register', 'payments.cash-desk'],
            ['menu.gateways', 'credit-card', 'payments.gateways'],
        ],
    },
    {
        slug: 'accounting',
        title: 'menu.accounting',
        icon: 'calculator',
        items: [
            ['menu.chart-of-accounts', 'sitemap', 'accounting.accounts'],
            ['menu.journal-entries', 'book', 'accounting.journal'],
            ['menu.general-ledger', 'scroll', 'accounting.general-ledger'],
        ],
    },
    {
        slug: 'reports',
        title: 'menu.reports',
        icon: 'chart-line',
        items: [
            ['menu.income-statement', 'chart-line', 'reports.income-statement'],
            ['menu.balance-sheet', 'scale-balanced', 'reports.balance-sheet'],
            ['menu.trial-balance', 'list-check', 'reports.trial-balance'],
            ['menu.cash-flow', 'water', 'reports.cash-flow'],
            ['menu.ar-aging', 'clock', 'reports.ar-aging'],
            ['menu.wallet-summary', 'wallet', 'reports.wallet-summary'],
        ],
    },
    {
        slug: 'settings',
        title: 'menu.settings',
        icon: 'gear',
        items: [
            ['menu.invoices', 'file-invoice', 'settings.invoice', null, 'menu.billing'],
            ['menu.payments', 'cash-register', 'settings.payment', null, 'menu.billing'],
            ['menu.accounting', 'calculator', 'settings.accounting', null, 'menu.accounting'],
            ['accounting-sync.title', 'rotate', 'settings.accounting-sync', 'ledger view accounting-sync', 'menu.accounting'],
        ],
    },
];

/** Registry the dock flyout reads Ledger's pages from (`engine:<header item id>`). */
export const LEDGER_PAGES_REGISTRY = 'engine:ledger';

/** Marks the panels registered here, so Ledger's classic sidebar does not list them twice. */
export const CANVAS_PAGES_FLAG = '_ledgerCanvasPages';

const ROUTE_PREFIX = 'console.ledger.';

function translate(t, key) {
    if (!key.includes('.') || typeof t !== 'function') {
        return key;
    }

    try {
        const text = t(key);
        return typeof text === 'string' && text && !text.startsWith('Missing translation') ? text : key;
    } catch {
        return key;
    }
}

/**
 * The page tree as menu panels: `{ title, slug, icon, priority, items, _isMenuPanel }`.
 *
 * @param {Function} [t] Translate function, e.g. `(key) => intl.t(key)`
 * @returns {Array<Object>}
 */
export function buildLedgerPagePanels(t) {
    return LEDGER_PAGE_SECTIONS.map((section, sectionIndex) => ({
        title: translate(t, section.title),
        slug: `ledger-${section.slug}`,
        icon: section.icon,
        open: true,
        priority: sectionIndex,
        _isMenuPanel: true,
        [CANVAS_PAGES_FLAG]: true,
        items: section.items.map(([label, icon, route, permission, group], index) => ({
            id: `ledger:${route}`,
            title: translate(t, label),
            icon,
            route: `${ROUTE_PREFIX}${route}`,
            ...(permission ? { permission } : {}),
            priority: index,
            section: section.slug,
            ...(group ? { group: translate(t, group) } : {}),
            _isPanelItem: true,
            [CANVAS_PAGES_FLAG]: true,
        })),
    }));
}

/**
 * Register the page tree in the `engine:ledger` menu registry for the dock flyout.
 *
 * @param {Object} registryService ember-core's universe registry service
 * @param {Function} [t] Translate function
 * @returns {Array<Object>} The panels registered (empty without a registry service)
 */
export function registerLedgerPages(registryService, t) {
    if (!registryService || typeof registryService.register !== 'function') {
        return [];
    }

    const panels = buildLedgerPagePanels(t);
    for (const panel of panels) {
        registryService.register(LEDGER_PAGES_REGISTRY, 'menu-panel', panel.slug, panel);
    }

    return panels;
}

/**
 * Ledger in Pallet: a sales order's invoices and credit notes in the `invoice` slot of its document, a badge for where
 * the money stands, the invoice number as a list column and export, and a way into Ledger from the order's menu. Pallet
 * knows nothing of Ledger; it draws what is registered here (the keys are described in Pallet's `pallet-extensions`
 * service), reading what Ledger's server added to each order under `ext.ledger`. Without Pallet nobody reads it.
 */
export function registerLedgerInPallet(registryService) {
    if (!registryService || typeof registryService.register !== 'function') {
        return;
    }
    const key = (name) => `ledger-pallet.${name}`;
    const ofLedger = (order) => order.ext?.ledger;
    const tones = { paid: 'pk-ok', credited: 'pk-neu', part: 'pk-warn', open: 'pk-info' };
    // a list row carries the first invoice's number, the document every invoice
    const firstInvoice = (order) => ofLedger(order)?.invoices?.find((invoice) => !invoice.is_void);

    registryService.register('pallet:sales-order', 'contribution', 'ledger', {
        badges: (order, say) => {
            const state = ofLedger(order)?.state;
            return tones[state] ? [{ text: say(key(`state.${state}`)), tone: tones[state] }] : [];
        },
        menu: (order, say, host) =>
            firstInvoice(order) && ofLedger(order).can_view
                ? [
                      {
                          label: say(key('open-invoice-in-ledger')),
                          icon: 'external',
                          run: () => host.hostRouter.transitionTo('console.ledger.billing.invoices.index.details', firstInvoice(order).id),
                      },
                  ]
                : [],
        columns: (say) => [
            {
                id: 'ledger',
                label: say(key('invoice')),
                hidden: true,
                cell: (order) => {
                    const from = ofLedger(order);
                    return from?.number ? { text: from.count > 1 ? `${from.number} +${from.count - 1}` : from.number, mono: true } : { text: '—', muted: true };
                },
            },
        ],
        exports: (say) => [['ledger_invoices', say(key('invoices'))]],
        slots: { invoice: new ExtensionComponent('@fleetbase/ledger-engine', 'invoice/pallet-order') },
    });
}

/**
 * Ledger in a customer's details in Fleet-Ops: the Invoices tab with its count, the unpaid
 * invoices among the figures and in the overview, and a pill beside the name. Fleet-Ops knows
 * nothing of Ledger; it draws what is registered here. Without Fleet-Ops nobody reads it, and
 * without Ledger a customer has no invoices to show.
 */
export function registerLedgerInCustomers(menuService, registryService, lookup = () => undefined) {
    const component = (name) => new ExtensionComponent('@fleetbase/ledger-engine', `customer/${name}`);

    menuService.registerMenuItem(
        'fleet-ops:component:customer:details',
        new MenuItem({
            title: 'Invoices',
            route: 'management.customers.index.details.virtual',
            component: component('invoices'),
            icon: 'file-invoice-dollar',
            slug: 'invoices',
            permission: 'ledger list invoice',
            badge: async (customer) => {
                const summary = await lookup('service:fetch')?.get(`invoices/customer/${customer.id}/summary`, {}, { namespace: 'ledger/int/v1' });
                return summary?.total ?? null;
            },
        })
    );
    registryService.registerRenderableComponent('fleet-ops:component:customer:details:stats', component('invoices-stat'));
    registryService.registerRenderableComponent('fleet-ops:component:customer:details:overview', component('unpaid-invoices'));
    registryService.registerRenderableComponent('fleet-ops:component:customer:header:pills', component('invoices-pill'));
}

export default {
    setupExtension(app, universe) {
        const menuService = universe.getService('universe/menu-service');
        const registryService = universe.getService('universe/registry-service');
        const widgetService = universe.getService('universe/widget-service');

        // Register Ledger in the console header navigation
        menuService.registerHeaderMenuItem('Ledger', 'console.ledger', {
            icon: 'calculator',
            priority: 4,
            description: 'Invoicing, payments, accounting, and real-time financial reporting.',
            shortcuts: [
                {
                    title: 'Invoices',
                    description: 'Create, send, and manage customer invoices.',
                    icon: 'file-invoice-dollar',
                    route: 'console.ledger.billing.invoices',
                },
                {
                    title: 'Wallets',
                    description: 'Manage driver, customer, and company wallets and balances.',
                    icon: 'wallet',
                    route: 'console.ledger.payments.wallets',
                },
                {
                    title: 'Transactions',
                    description: 'A chronological record of every transaction.',
                    icon: 'money-bill-transfer',
                    route: 'console.ledger.payments.transactions',
                },
                {
                    title: 'Payment Gateways',
                    description: 'Configure and manage payment gateway integrations.',
                    icon: 'credit-card',
                    route: 'console.ledger.payments.gateways',
                },
                {
                    title: 'Chart of Accounts',
                    description: 'View and manage the full chart of accounts.',
                    icon: 'sitemap',
                    route: 'console.ledger.accounting.accounts',
                },
                {
                    title: 'Journal Entries',
                    description: 'Browse and create double-entry journal entries.',
                    icon: 'book',
                    route: 'console.ledger.accounting.journal',
                },
                {
                    title: 'General Ledger',
                    description: 'Review all posted transactions across every account.',
                    icon: 'book-open',
                    route: 'console.ledger.accounting.general-ledger',
                },
            ],
        });

        // ── Public customer invoice view ───────────────────────────────────────
        // Registers the customer-facing invoice view to the 'engine:ledger'
        // registry so it is accessible at /ledger/invoice/<public_id> without
        // requiring the customer to be authenticated in the console.
        //
        // URL pattern: /ledger/invoice/<invoice-public_id-or-uuid>
        //
        // The customer-invoice component reads @slug from the route model and
        // fetches the invoice from the public API endpoint:
        //   GET /ledger/public/invoices/<public_id>
        //
        // wrapperClass: 'hidden' keeps this item invisible in all navigation
        // menus while still making it resolvable via the virtual route.
        menuService.registerMenuItem(
            'auth:login',
            new MenuItem({
                title: 'Invoice',
                slug: 'invoice',
                route: 'virtual',
                type: 'link',
                wrapperClass: 'hidden',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'customer-invoice'),
                onClick: (menuItem) => {
                    universe.transitionMenuItem('virtual', menuItem);
                },
            })
        );

        // ── Public GNU Taler refund handoff ──────────────────────────────────
        // URL pattern: /~/taler-refund?id=<refund-public_id-or-uuid>
        menuService.registerMenuItem(
            'auth:login',
            new MenuItem({
                title: 'Taler Refund',
                slug: 'taler-refund',
                route: 'virtual',
                type: 'link',
                wrapperClass: 'hidden',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'customer-taler-refund'),
                onClick: (menuItem) => {
                    universe.transitionMenuItem('virtual', menuItem);
                },
            })
        );

        // ── Fleet-Ops order details tab: Invoice ──────────────────────────────
        // Injects an "Invoice" tab into the Fleet-Ops order details panel.
        // The tab renders the order-invoice component which fetches and displays
        // the Ledger invoice associated with the order, including line items and
        // payment summary.
        menuService.registerMenuItem(
            'fleet-ops:component:order:details',
            new MenuItem({
                title: 'Invoice',
                route: 'operations.orders.index.details.virtual',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'order-invoice'),
                icon: 'file-invoice-dollar',
                slug: 'invoice',
            })
        );

        // A customer's invoices in their Fleet-Ops details.
        registerLedgerInCustomers(menuService, registryService, (name) => app?.lookup?.(name));

        // ── Storefront order details tab: Invoice ────────────────────────────
        // Reuses the same order-invoice component inside the Storefront order
        // details panel so commerce orders expose their generated invoice.
        menuService.registerMenuItem(
            'storefront:component:order:details',
            new MenuItem({
                title: 'Invoice',
                route: 'orders.index.view.virtual',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'order-invoice'),
                icon: 'file-invoice-dollar',
                slug: 'invoice',
            })
        );

        // Create the registries other extensions add sidebar items, pages, tabs,
        // form sections and settings sections to. See EXTENDING.md.
        this.createRegistries(registryService);

        // Ledger's pages, for the canvas shell's dock flyout and settings rail.
        const intlService = app?.lookup?.('service:intl');
        registerLedgerPages(registryService, (key) => intlService?.t(key));

        // Pallet, when it is installed, draws Ledger's part of a sales order from this.
        registerLedgerInPallet(registryService);

        // Register dashboard and widgets
        this.registerWidgets(widgetService);

        // Declare the registries extensions can add table columns, actions and
        // buttons to, e.g. `ledger:invoice:table:columns` or `ledger:invoice:details:menu`.
        universe.getService('universe/resource-view-service')?.declare('ledger', ['account', 'gateway', 'invoice', 'invoice-template', 'journal', 'transaction', 'wallet']);
    },

    createRegistries(registryService) {
        registryService.createRegistries([
            // Sidebar items and panels; `section` is billing, payments, accounting, reports or settings
            'engine:ledger',
            // Engine-wide slot, rendered on every Ledger page
            '@fleetbase/ledger-engine',
            // Details views: registered tabs (menu items) and sections (components)
            'ledger:component:invoice:details',
            'ledger:component:invoice:details:start',
            'ledger:component:invoice:details:end',
            'ledger:component:account:details',
            'ledger:component:gateway:details',
            'ledger:component:invoice-template:details',
            'ledger:component:journal:details',
            'ledger:component:transaction:details',
            'ledger:component:wallet:details',
            // Forms: `form` is a section of its own, `form:details` sits among the main fields
            'ledger:component:invoice:form',
            'ledger:component:invoice:form:start',
            'ledger:component:invoice:form:details',
            'ledger:component:invoice:form:end',
            'ledger:component:account:form',
            'ledger:component:account:form:details',
            'ledger:component:gateway:form',
            'ledger:component:gateway:form:details',
            'ledger:component:journal:form',
            'ledger:component:journal:form:details',
            'ledger:component:transaction:form',
            'ledger:component:transaction:form:details',
            'ledger:component:wallet:form',
            'ledger:component:wallet:form:details',
            // The Record Payment modal
            'ledger:component:record-payment:form',
            // Settings pages
            'ledger:template:settings:invoice',
            'ledger:template:settings:payment',
            'ledger:template:settings:accounting',
            'ledger:template:settings:accounting-sync',
            // Accounting sync (Settings › Accounting sync). A provider's engine adds its card to the
            // `providers` list of `ledger:accounting-sync`, and sections to the three slots.
            // See docs/accounting-sync.md.
            'ledger:accounting-sync',
            'ledger:component:accounting-sync:connection',
            'ledger:component:accounting-sync:mapping',
            'ledger:component:accounting-sync:log',
        ]);
    },

    registerWidgets(widgetService) {
        const widgets = [
            new Widget({
                id: 'ledger-kpi-revenue',
                name: 'Revenue',
                description: 'Total revenue for the current period with comparison.',
                icon: 'sack-dollar',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/kpi-revenue'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'ledger-kpi-expenses',
                name: 'Expenses',
                description: 'Total expenses for the current period with comparison.',
                icon: 'receipt',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/kpi-expenses'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'ledger-kpi-net-income',
                name: 'Net Income',
                description: 'Revenue less expenses for the current period.',
                icon: 'chart-line',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/kpi-net-income'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'ledger-kpi-outstanding-ar',
                name: 'Outstanding AR',
                description: 'Unpaid receivables balance across open invoices.',
                icon: 'file-invoice-dollar',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/kpi-outstanding-ar'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'ledger-kpi-overdue-ar',
                name: 'Overdue AR',
                description: 'Overdue receivables requiring collection attention.',
                icon: 'clock',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/kpi-overdue-ar'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'ledger-kpi-open-invoices',
                name: 'Open Invoices',
                description: 'Draft, sent, and overdue invoices still requiring action.',
                icon: 'file-circle-exclamation',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/kpi-open-invoices'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'ledger-kpi-wallet-balance',
                name: 'Wallet Balance',
                description: 'Active wallet balances, grouped by currency when needed.',
                icon: 'wallet',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/kpi-wallet-balance'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: true,
            }),
            new Widget({
                id: 'ledger-kpi-active-wallets',
                name: 'Active Wallets',
                description: 'Count of active wallets with current balances.',
                icon: 'wallet',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/kpi-active-wallets'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: true,
            }),

            new Widget({
                id: 'ledger-revenue-trend',
                name: 'Revenue Trend',
                description: 'Revenue and expense trend over selectable periods.',
                icon: 'chart-line',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/revenue-trend'),
                grid_options: { w: 6, h: 9, minW: 5, minH: 8 },
                category: 'Analytics',
                default: true,
            }),
            new Widget({
                id: 'ledger-cash-flow-summary',
                name: 'Cash Flow Summary',
                description: 'Operating, financing, and investing cash movement.',
                icon: 'money-bill-transfer',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/cash-flow-summary'),
                grid_options: { w: 6, h: 9, minW: 5, minH: 8 },
                category: 'Analytics',
                default: true,
            }),
            new Widget({
                id: 'ledger-invoice-status',
                name: 'Invoice Pipeline',
                description: 'Counts and balances by invoice status.',
                icon: 'file-invoice-dollar',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/invoice-status'),
                grid_options: { w: 4, h: 8, minW: 4, minH: 7 },
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'ledger-ar-aging-summary',
                name: 'AR Aging Risk',
                description: 'Condensed accounts receivable aging buckets.',
                icon: 'clock',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/ar-aging-summary'),
                grid_options: { w: 4, h: 8, minW: 4, minH: 7 },
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'ledger-wallet-balances',
                name: 'Wallet Balances',
                description: 'Total wallet balances grouped by currency across all driver and customer wallets.',
                icon: 'wallet',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/wallet-balances'),
                grid_options: { w: 4, h: 8, minW: 4, minH: 7 },
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'ledger-activity-feed',
                name: 'Recent Financial Activity',
                description: 'Live feed of the most recent double-entry journal entries in the ledger.',
                icon: 'book',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/activity-feed'),
                grid_options: { w: 8, h: 10, minW: 6, minH: 8 },
                category: 'Operations',
                default: true,
            }),
            new Widget({
                id: 'ledger-report-shortcuts',
                name: 'Financial Reports',
                description: 'Shortcuts into Ledger financial reports.',
                icon: 'file-lines',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/report-shortcuts'),
                grid_options: { w: 4, h: 10, minW: 4, minH: 7 },
                category: 'Reports',
                default: true,
            }),

            new Widget({
                id: 'ledger-overview',
                name: 'Financial Overview (Legacy)',
                description: 'Legacy grouped KPI widget. Replaced by individual Ledger KPI tiles.',
                icon: 'gauge-high',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/overview'),
                grid_options: { w: 12, h: 4, minW: 8, minH: 4 },
                options: { title: 'Financial Overview' },
                category: 'Legacy',
                default: false,
            }),
            new Widget({
                id: 'ledger-revenue-chart',
                name: 'Revenue Chart (Legacy)',
                description: 'Legacy daily revenue bar widget. Replaced by Revenue Trend.',
                icon: 'chart-line',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/revenue-chart'),
                grid_options: { w: 8, h: 6, minW: 6, minH: 6 },
                options: { title: 'Revenue Chart' },
                category: 'Legacy',
                default: false,
            }),
            new Widget({
                id: 'ledger-invoice-summary',
                name: 'Invoice Summary (Legacy)',
                description: 'Legacy invoice counts widget. Replaced by Invoice Pipeline.',
                icon: 'file-invoice-dollar',
                component: new ExtensionComponent('@fleetbase/ledger-engine', 'widget/invoice-summary'),
                grid_options: { w: 4, h: 6, minW: 3, minH: 5 },
                options: { title: 'Invoice Summary' },
                category: 'Legacy',
                default: false,
            }),
        ];

        const getWidgetById = (id = null, mutate = null) => {
            if (!id) return null;
            const widget = widgets.find((w) => w.id === id);
            if (typeof mutate === 'function') {
                mutate(widget);
            }
            return widget;
        };

        widgetService.registerDashboard('ledger');
        widgetService.registerWidgets('ledger', widgets);
        // Ledger's widgets on the shared default dashboard. `order` places them among every
        // extension's widgets (see fleet-ops' registerWidgets for the whole layout):
        //   41-44    Revenue, Net Income, Outstanding AR, Overdue AR: a full row of four under
        //            Fleet-Ops' KPI strip. Expenses is offered but not placed: a fifth tile
        //            would start a row of its own and push the Live Fleet Map off the left edge.
        //   150/165  Recent Financial Activity (10 rows) with Cash Flow Summary (9) under it,
        //            beside the console's Blog (160, 13 rows) and GitHub card (170, 6 rows).
        //            Cash Flow comes after the Blog so it lands under Activity, not beside it.
        // Ledger's own dashboard above keeps its full set, unordered.
        widgetService.registerWidgets('dashboard', [
            getWidgetById('ledger-kpi-revenue', (widget) => widget.setOption('order', 41)),
            // A copy, so Ledger's own dashboard still places it.
            { ...getWidgetById('ledger-kpi-expenses').toObject(), default: false },
            getWidgetById('ledger-kpi-net-income', (widget) => widget.setOption('order', 42)),
            getWidgetById('ledger-kpi-outstanding-ar', (widget) => widget.setOption('order', 43)),
            getWidgetById('ledger-kpi-overdue-ar', (widget) => widget.setOption('order', 44)),
            getWidgetById('ledger-activity-feed', (widget) => {
                widget.withGridOptions({ w: 6, minW: 6, h: 10, minH: 8 }).setOption('order', 150);
            }),
            getWidgetById('ledger-cash-flow-summary', (widget) => {
                widget.withGridOptions({ w: 6, minW: 5, h: 9, minH: 8 }).setOption('order', 165);
            }),
        ]);
    },
};
