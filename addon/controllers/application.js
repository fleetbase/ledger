import Controller from '@ember/controller';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';
import { MENU_REGISTRY, MENU_SECTIONS, UNSECTIONED, panelSlug, registeredMenuPanels } from '../utils/extension-registry';
import { VIEW_PERMISSION } from '../utils/accounting-sync';
import { shellState } from '@fleetbase/ember-ui/services/shell';

export default class ApplicationController extends Controller {
    @service fetch;
    @service universe;
    @service('universe/menu-service') menuService;
    @service abilities;
    @service intl;

    routePrefix = 'console.ledger.';

    /**
     * In the canvas layout the dock flyout lists Ledger's pages from the `engine:ledger`
     * registry (`registerLedgerPages` in extension.js), so the sidebar is not yielded.
     */
    get isCanvas() {
        return shellState.isCanvas;
    }

    /**
     * The sidebar: Ledger's own sections, each with the items other extensions
     * registered for it in `engine:ledger`, then an "Extensions" group for
     * registered items with no section, then one group per registered menu panel.
     */
    get navigationItems() {
        return [...this.coreNavigationItems, this.extensionsBranch, ...this.registryPanelItems].filter((item) => item.children?.length || item.route || item.url || item.onClick);
    }

    get coreNavigationItems() {
        return [
            {
                label: 'Dashboard',
                description: 'Ledger dashboard and financial overview.',
                icon: 'chart-simple',
                route: 'console.ledger.home',
                keywords: ['overview', 'metrics', 'finance dashboard'],
            },
            {
                id: 'billing',
                label: 'Billing',
                description: 'Invoices and reusable invoice templates.',
                icon: 'file-invoice-dollar',
                children: this.withRegistryItems('billing', [
                    {
                        label: 'Invoices',
                        description: 'Create, send, and manage customer invoices.',
                        icon: 'file-invoice-dollar',
                        route: 'console.ledger.billing.invoices.index',
                        keywords: ['receivables', 'customers', 'payments due'],
                    },
                    {
                        label: 'Invoice Templates',
                        description: 'Design reusable invoice templates.',
                        icon: 'file-code',
                        route: 'console.ledger.billing.invoice-templates.index',
                        keywords: ['templates', 'invoice design', 'documents'],
                    },
                ]),
            },
            {
                id: 'payments',
                label: 'Payments',
                description: 'Transactions, wallets, and payment gateways.',
                icon: 'money-bill-transfer',
                children: this.withRegistryItems('payments', [
                    {
                        label: 'Transactions',
                        description: 'Review payment and wallet transaction history.',
                        icon: 'money-bill-transfer',
                        route: 'console.ledger.payments.transactions.index',
                        keywords: ['payments', 'charges', 'refunds', 'settlements'],
                    },
                    {
                        label: 'Wallets',
                        description: 'Manage company, customer, and driver wallets.',
                        icon: 'wallet',
                        route: 'console.ledger.payments.wallets.index',
                        keywords: ['balances', 'top ups', 'payouts'],
                    },
                    {
                        label: 'Driver cash',
                        description: 'Cash on delivery drivers hold, and their hand-ins as journal entries.',
                        icon: 'money-bill-wave',
                        route: 'console.ledger.payments.driver-cash',
                        keywords: ['cash on delivery', 'cod', 'driver float', 'hand-in', 'cash in transit'],
                    },
                    {
                        label: 'Cash desk',
                        description: 'Take cash from drivers at the depot: your hand-over code, counts and confirmations.',
                        icon: 'cash-register',
                        route: 'console.ledger.payments.cash-desk',
                        keywords: ['cash on delivery', 'cod', 'depot', 'hand-over code', 'count'],
                    },
                    {
                        label: 'Gateways',
                        description: 'Configure payment gateway integrations.',
                        icon: 'credit-card',
                        route: 'console.ledger.payments.gateways.index',
                        keywords: ['stripe', 'payment providers', 'checkout'],
                    },
                ]),
            },
            {
                id: 'accounting',
                label: 'Accounting',
                description: 'Chart of accounts, journals, and general ledger.',
                icon: 'calculator',
                children: this.withRegistryItems('accounting', [
                    {
                        label: 'Chart of Accounts',
                        description: 'Manage the ledger account structure.',
                        icon: 'sitemap',
                        route: 'console.ledger.accounting.accounts.index',
                        keywords: ['accounts', 'coa', 'accounting'],
                    },
                    {
                        label: 'Journal Entries',
                        description: 'Browse and create double-entry journal entries.',
                        icon: 'book',
                        route: 'console.ledger.accounting.journal.index',
                        keywords: ['journals', 'debits', 'credits'],
                    },
                    {
                        label: 'General Ledger',
                        description: 'Review posted activity across accounts.',
                        icon: 'scroll',
                        route: 'console.ledger.accounting.general-ledger',
                        keywords: ['ledger', 'posted transactions', 'account activity'],
                    },
                ]),
            },
            {
                id: 'reports',
                label: 'Reports',
                description: 'Financial statements and operational reports.',
                icon: 'chart-line',
                children: this.withRegistryItems('reports', [
                    {
                        label: 'Income Statement',
                        description: 'Revenue, expenses, and net income.',
                        icon: 'chart-line',
                        route: 'console.ledger.reports.income-statement',
                        keywords: ['profit and loss', 'pnl', 'revenue', 'expenses'],
                    },
                    {
                        label: 'Balance Sheet',
                        description: 'Assets, liabilities, and equity.',
                        icon: 'scale-balanced',
                        route: 'console.ledger.reports.balance-sheet',
                        keywords: ['assets', 'liabilities', 'equity'],
                    },
                    {
                        label: 'Trial Balance',
                        description: 'Debit and credit balances by account.',
                        icon: 'list-check',
                        route: 'console.ledger.reports.trial-balance',
                        keywords: ['debits', 'credits', 'balances'],
                    },
                    {
                        label: 'Cash Flow',
                        description: 'Cash movement over the selected period.',
                        icon: 'water',
                        route: 'console.ledger.reports.cash-flow',
                        keywords: ['cash', 'inflow', 'outflow'],
                    },
                    {
                        label: 'AR Aging',
                        description: 'Outstanding receivables by age bucket.',
                        icon: 'clock',
                        route: 'console.ledger.reports.ar-aging',
                        keywords: ['receivables', 'overdue invoices', 'aging'],
                    },
                    {
                        label: 'Wallet Summary',
                        description: 'Wallet balances and activity summary.',
                        icon: 'wallet',
                        route: 'console.ledger.reports.wallet-summary',
                        keywords: ['wallet report', 'balances'],
                    },
                ]),
            },
            {
                id: 'settings',
                label: 'Settings',
                description: 'Ledger billing, payment, and accounting settings.',
                icon: 'gear',
                children: this.withRegistryItems('settings', [
                    {
                        label: 'Invoice Settings',
                        description: 'Configure invoice numbering, defaults, and templates.',
                        icon: 'file-invoice',
                        route: 'console.ledger.settings.invoice',
                        keywords: ['invoice defaults', 'numbering', 'template'],
                    },
                    {
                        label: 'Payment Settings',
                        description: 'Configure payment defaults and gateway behavior.',
                        icon: 'gear',
                        route: 'console.ledger.settings.payment',
                        keywords: ['payments', 'gateway defaults'],
                    },
                    {
                        label: 'Accounting Settings',
                        description: 'Configure accounting automation and posting behavior.',
                        icon: 'calculator',
                        route: 'console.ledger.settings.accounting',
                        keywords: ['journal automation', 'posting', 'accounts'],
                    },
                    {
                        label: this.intl.t('accounting-sync.title'),
                        description: this.intl.t('accounting-sync.menu-description'),
                        icon: 'rotate',
                        route: 'console.ledger.settings.accounting-sync',
                        permission: VIEW_PERMISSION,
                        keywords: ['xero', 'quickbooks', 'accounting system', 'sync', 'integration'],
                    },
                ]),
            },
        ];
    }

    get registeredMenuItems() {
        const menuItems = this.menuService.getMenuItems(MENU_REGISTRY);

        return isArray(menuItems) ? [...menuItems] : [];
    }

    get registeredMenuPanels() {
        return registeredMenuPanels(this.menuService);
    }

    /** Registered items with no section, or with one Ledger does not have. */
    get unsectionedMenuItems() {
        return this.registeredMenuItems.filter((menuItem) => !MENU_SECTIONS.includes(menuItem.section));
    }

    get extensionsBranch() {
        return {
            id: UNSECTIONED,
            label: this.intl.t('menu.extensions'),
            icon: 'puzzle-piece',
            children: this.sortByPriority(this.unsectionedMenuItems.filter((menuItem) => !menuItem.renderComponentInPlace).map((menuItem) => this.registryItem(menuItem))),
        };
    }

    get registryPanelItems() {
        return this.sortByPriority(
            this.registeredMenuPanels.map((panel) => {
                const slug = panelSlug(panel);
                const children = this.sortByPriority((panel.items ?? []).filter((menuItem) => !menuItem.renderComponentInPlace).map((menuItem) => this.registryItem(menuItem, slug)));

                return {
                    id: slug,
                    label: panel.intl ? this.intl.t(panel.intl) : panel.title,
                    icon: panel.icon,
                    visible: panel.visible,
                    permission: panel.permission,
                    priority: panel.priority,
                    keywords: [panel.slug, panel.title, panel.intl].filter(Boolean),
                    children,
                };
            })
        );
    }

    /**
     * Registered items that render their component in the sidebar footer instead
     * of opening a page, keyed by the section being viewed (`root` at the top level).
     */
    get footerRegistryComponents() {
        const inPlace = (menuItems) => menuItems.filter((menuItem) => menuItem.renderComponentInPlace && menuItem.component && this.canSee(menuItem));
        const components = { root: inPlace(this.unsectionedMenuItems) };

        components[UNSECTIONED] = components.root;
        MENU_SECTIONS.forEach((section) => {
            components[section] = inPlace(this.registeredMenuItems.filter((menuItem) => menuItem.section === section));
        });
        this.registeredMenuPanels.forEach((panel) => {
            components[panelSlug(panel)] = inPlace(panel.items ?? []);
        });

        return components;
    }

    canSee(menuItem) {
        if (menuItem.visible === false) {
            return false;
        }

        return !menuItem.permission || this.abilities.can(menuItem.permission);
    }

    /**
     * A sidebar item for a registered menu item. Clicking it opens the item's
     * component on the `virtual` route, at `/ledger/<section>/<slug>`.
     */
    registryItem(menuItem, fallbackSection = UNSECTIONED) {
        const section = menuItem.section ?? fallbackSection;
        const registryMenuItem = {
            ...menuItem,
            _virtual: true,
            section,
            // The navigator marks an item active by its route; these all share the virtual one.
            route: undefined,
            label: menuItem.intl ? this.intl.t(menuItem.intl) : menuItem.title ?? menuItem.label,
            description: menuItem.description,
            icon: menuItem.icon,
            iconPrefix: menuItem.iconPrefix,
            permission: menuItem.permission,
            visible: menuItem.visible,
            keywords: [menuItem.slug, menuItem.view, section, menuItem.title, menuItem.label, menuItem.intl, ...(menuItem.keywords ?? [])].filter(Boolean),
            activeWhen: ({ routeName, router }) => this.isVirtualRouteActive(routeName, router, section, menuItem.slug, menuItem.view),
        };

        registryMenuItem.onClick = () => this.universe.transitionMenuItem(`${this.routePrefix}virtual`, registryMenuItem);

        return registryMenuItem;
    }

    isVirtualRouteActive(routeName, router, section, slug, view = null) {
        if (routeName !== `${this.routePrefix}virtual`) {
            return false;
        }

        const { params = {}, queryParams = {} } = router?.currentRoute ?? {};

        return params.section === section && params.slug === slug && (!view || queryParams.view === view);
    }

    /**
     * Ledger's own items of a section, with the items registered for that section
     * merged in by `priority`. Ledger's items take their position as priority
     * (0, 1, 2…); a registered item defaults to 9, so it goes last unless it
     * asks for a place, e.g. `priority: 0.5` to sit second.
     */
    withRegistryItems(section, items) {
        const registryItems = this.registeredMenuItems.filter((menuItem) => menuItem.section === section && !menuItem.renderComponentInPlace).map((menuItem) => this.registryItem(menuItem));

        return this.sortByPriority([...items.map((item, index) => ({ priority: index, ...item })), ...registryItems]);
    }

    sortByPriority(items = []) {
        return [...items]
            .map((item, index) => ({ item, index }))
            .sort((a, b) => {
                const priorityOrder = (a.item.priority ?? 0) - (b.item.priority ?? 0);

                if (priorityOrder !== 0) {
                    return priorityOrder;
                }

                return a.index - b.index;
            })
            .map(({ item }) => item);
    }

    @action
    async searchNavigation({ query, limit = 12 }) {
        const trimmedQuery = query?.trim();

        if (!trimmedQuery) {
            return [];
        }

        try {
            const response = await this.fetch.get(
                'search',
                {
                    query: trimmedQuery,
                    limit,
                },
                {
                    namespace: 'ledger/int/v1',
                }
            );

            return response.results ?? [];
        } catch (_) {
            return [];
        }
    }
}
