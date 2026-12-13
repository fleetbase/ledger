import { module, test } from 'qunit';
import Service from '@ember/service';
import { setupTest } from 'fleetbase-ledger-engine/tests/helpers';

class MenuServiceStub extends Service {
    items = [];
    panels = [];

    getMenuItems(registry) {
        return registry === 'engine:ledger' ? this.items : [];
    }

    getMenuPanels(registry) {
        return registry === 'engine:ledger' ? this.panels : [];
    }
}

class UniverseStub extends Service {
    transitions = [];

    transitionMenuItem(route, menuItem) {
        this.transitions.push({ route, section: menuItem.section, slug: menuItem.slug });
    }
}

class IntlStub extends Service {
    t(key) {
        return key;
    }
}

class AbilitiesStub extends Service {
    denied = [];

    can(permission) {
        return !this.denied.includes(permission);
    }
}

class FetchStub {
    requests = [];
    response = {
        results: [
            {
                label: 'INV-0001',
                description: 'draft USD invoice_123',
                icon: 'file-invoice-dollar',
                type: 'Invoice',
                route: 'console.ledger.billing.invoices.index.details',
                breadcrumb: 'Ledger > Billing > Invoices',
                models: ['invoice_uuid'],
            },
        ],
    };

    get(url, params, options) {
        this.requests.push({ url, params, options });
        return Promise.resolve(this.response);
    }
}

module('Unit | Controller | application', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:universe/menu-service', MenuServiceStub);
        this.owner.register('service:universe', UniverseStub);
        this.owner.register('service:intl', IntlStub);
        this.owner.register('service:abilities', AbilitiesStub);
    });

    test('it builds Ledger sidebar navigator root items and nested sections', function (assert) {
        const controller = this.owner.lookup('controller:application');
        const items = controller.navigationItems;

        assert.deepEqual(
            items.map((item) => item.label),
            ['Dashboard', 'Billing', 'Payments', 'Accounting', 'Reports', 'Settings'],
            'root items match the Ledger sidebar sections'
        );
        assert.deepEqual(
            items.map((item) => item.icon),
            ['chart-simple', 'file-invoice-dollar', 'money-bill-transfer', 'calculator', 'chart-line', 'gear'],
            'root items keep Ledger-specific icons'
        );

        assert.strictEqual(items[0].route, 'console.ledger.home');
        assert.deepEqual(
            items[1].children.map((item) => item.route),
            ['console.ledger.billing.invoices.index', 'console.ledger.billing.invoice-templates.index'],
            'billing children keep existing routes'
        );
        assert.deepEqual(
            items[2].children.map((item) => item.route),
            [
                'console.ledger.payments.transactions.index',
                'console.ledger.payments.wallets.index',
                'console.ledger.payments.driver-cash',
                'console.ledger.payments.cash-desk',
                'console.ledger.payments.gateways.index',
            ],
            'payment children keep existing routes'
        );
        assert.deepEqual(
            items[3].children.map((item) => item.route),
            ['console.ledger.accounting.accounts.index', 'console.ledger.accounting.journal.index', 'console.ledger.accounting.general-ledger'],
            'accounting children keep existing routes'
        );
        assert.deepEqual(
            items[4].children.map((item) => item.route),
            [
                'console.ledger.reports.income-statement',
                'console.ledger.reports.balance-sheet',
                'console.ledger.reports.trial-balance',
                'console.ledger.reports.cash-flow',
                'console.ledger.reports.ar-aging',
                'console.ledger.reports.wallet-summary',
            ],
            'report children keep existing routes'
        );
        assert.deepEqual(
            items[5].children.map((item) => item.route),
            ['console.ledger.settings.invoice', 'console.ledger.settings.payment', 'console.ledger.settings.accounting', 'console.ledger.settings.accounting-sync'],
            'settings children keep existing routes'
        );
        assert.strictEqual(items[5].children[3].permission, 'ledger view accounting-sync', 'accounting sync is only listed for those who may see it');
    });

    test('it merges menu items other extensions registered into their section by priority', function (assert) {
        const controller = this.owner.lookup('controller:application');
        const menuService = this.owner.lookup('service:universe/menu-service');
        const universe = this.owner.lookup('service:universe');

        menuService.items = [
            { title: 'Sync', slug: 'sync', section: 'settings', priority: 9, route: 'console.ledger.virtual', permission: 'ledger view sync' },
            { title: 'Tax Codes', slug: 'tax-codes', section: 'settings', priority: 0.5 },
            { title: 'Statements', slug: 'statements', section: 'billing', priority: 9 },
        ];

        const items = controller.navigationItems;
        const settings = items.find((item) => item.id === 'settings');
        const billing = items.find((item) => item.id === 'billing');

        assert.deepEqual(
            items.map((item) => item.label),
            ['Dashboard', 'Billing', 'Payments', 'Accounting', 'Reports', 'Settings'],
            'sectioned items add no root group'
        );
        assert.deepEqual(
            settings.children.map((item) => item.label),
            ['Invoice Settings', 'Tax Codes', 'Payment Settings', 'Accounting Settings', 'accounting-sync.title', 'Sync'],
            'registered items sit where their priority puts them'
        );
        assert.deepEqual(
            billing.children.map((item) => item.label),
            ['Invoices', 'Invoice Templates', 'Statements']
        );

        const sync = settings.children.find((item) => item.slug === 'sync');

        assert.strictEqual(sync.permission, 'ledger view sync', 'the permission is kept for the navigator to check');
        assert.strictEqual(sync.route, undefined, 'a registered item is opened by its click handler, not a shared route');

        sync.onClick();

        assert.deepEqual(universe.transitions, [{ route: 'console.ledger.virtual', section: 'settings', slug: 'sync' }]);
        assert.true(sync.activeWhen({ routeName: 'console.ledger.virtual', router: { currentRoute: { params: { section: 'settings', slug: 'sync' } } } }));
        assert.false(sync.activeWhen({ routeName: 'console.ledger.virtual', router: { currentRoute: { params: { section: 'settings', slug: 'tax-codes' } } } }));
        assert.false(sync.activeWhen({ routeName: 'console.ledger.settings.invoice', router: { currentRoute: { params: {} } } }));
    });

    test('it lists items with no section under Extensions and menu panels as their own groups', function (assert) {
        const controller = this.owner.lookup('controller:application');
        const menuService = this.owner.lookup('service:universe/menu-service');
        const universe = this.owner.lookup('service:universe');

        menuService.items = [{ title: 'Audit Trail', slug: 'audit-trail', section: null }];
        menuService.panels = [{ title: 'Payroll', slug: 'payroll', icon: 'users', priority: 1, items: [{ title: 'Pay Runs', slug: 'pay-runs' }] }];

        const items = controller.navigationItems;

        assert.deepEqual(
            items.map((item) => item.label),
            ['Dashboard', 'Billing', 'Payments', 'Accounting', 'Reports', 'Settings', 'menu.extensions', 'Payroll']
        );

        const extensions = items.find((item) => item.id === 'extensions');
        const payroll = items.find((item) => item.id === 'payroll');

        extensions.children[0].onClick();
        payroll.children[0].onClick();

        assert.deepEqual(universe.transitions, [
            { route: 'console.ledger.virtual', section: 'extensions', slug: 'audit-trail' },
            { route: 'console.ledger.virtual', section: 'payroll', slug: 'pay-runs' },
        ]);
    });

    test('it keeps items that render in place out of the menu and offers them to the sidebar footer', function (assert) {
        const controller = this.owner.lookup('controller:application');
        const menuService = this.owner.lookup('service:universe/menu-service');
        const abilities = this.owner.lookup('service:abilities');
        const status = { title: 'Sync Status', slug: 'sync-status', section: 'settings', renderComponentInPlace: true, component: { engine: '@acme/sync-engine', path: 'sync-status' } };
        const hidden = { title: 'Hidden', slug: 'hidden', section: 'settings', renderComponentInPlace: true, component: {}, permission: 'ledger view hidden' };
        const banner = { title: 'Banner', slug: 'banner', renderComponentInPlace: true, component: { engine: '@acme/sync-engine', path: 'banner' } };

        abilities.denied = ['ledger view hidden'];
        menuService.items = [status, hidden, banner];

        const settings = controller.navigationItems.find((item) => item.id === 'settings');
        const extensions = controller.navigationItems.find((item) => item.id === 'extensions');

        assert.deepEqual(
            settings.children.map((item) => item.label),
            ['Invoice Settings', 'Payment Settings', 'Accounting Settings', 'accounting-sync.title']
        );
        assert.notOk(extensions, 'an Extensions group with nothing to open is left out');
        assert.deepEqual(controller.footerRegistryComponents.settings, [status]);
        assert.deepEqual(controller.footerRegistryComponents.root, [banner]);
        assert.deepEqual(controller.footerRegistryComponents.billing, []);
    });

    test('it fetches Ledger resource search results for the sidebar navigator', async function (assert) {
        const controller = this.owner.lookup('controller:application');
        const fetch = this.owner.lookup('service:fetch');
        const results = await controller.searchNavigation({ query: ' inv ', limit: 12 });

        assert.deepEqual(
            fetch.requests,
            [
                {
                    url: 'search',
                    params: { query: 'inv', limit: 12 },
                    options: { namespace: 'ledger/int/v1' },
                },
            ],
            'calls the Ledger search endpoint with the trimmed query'
        );
        assert.deepEqual(results, fetch.response.results, 'returns navigator-ready endpoint results');
    });

    test('it skips blank Ledger search queries', async function (assert) {
        const controller = this.owner.lookup('controller:application');
        const fetch = this.owner.lookup('service:fetch');
        const results = await controller.searchNavigation({ query: '   ', limit: 12 });

        assert.deepEqual(results, []);
        assert.deepEqual(fetch.requests, [], 'blank queries do not call the adapter');
    });

    test('it returns empty Ledger search results when the adapter fails', async function (assert) {
        const controller = this.owner.lookup('controller:application');
        const fetch = this.owner.lookup('service:fetch');

        fetch.get = () => Promise.reject(new Error('adapter failed'));

        const results = await controller.searchNavigation({ query: 'invoice', limit: 12 });

        assert.deepEqual(results, []);
    });
});
