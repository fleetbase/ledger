import { module, test } from 'qunit';
import extension from '@fleetbase/ledger-engine/extension';

module('Unit | extension', function () {
    test('it registers invoice tabs for FleetOps and Storefront order details', function (assert) {
        assert.expect(21);

        const registrations = [];
        const registries = [];
        const renderables = [];
        const dashboards = [];
        const widgetRegistrations = [];
        const universe = {
            getService(name) {
                if (name === 'universe/menu-service') {
                    return {
                        registerHeaderMenuItem() {},
                        registerMenuItem(registry, menuItem) {
                            registrations.push({ registry, menuItem });
                        },
                    };
                }

                if (name === 'universe/registry-service') {
                    return {
                        createRegistries(names) {
                            registries.push(...names);
                        },
                        registerRenderableComponent(registry, component) {
                            renderables.push([registry, component.name]);
                        },
                    };
                }

                if (name === 'universe/widget-service') {
                    return {
                        registerDashboard(id) {
                            dashboards.push(id);
                        },
                        registerWidgets(id, widgets) {
                            widgetRegistrations.push({ id, widgets });
                        },
                    };
                }
            },
        };

        extension.setupExtension(null, universe);

        const fleetOpsTab = registrations.find(({ registry, menuItem }) => registry === 'fleet-ops:component:order:details' && menuItem.slug === 'invoice');
        const storefrontTab = registrations.find(({ registry, menuItem }) => registry === 'storefront:component:order:details' && menuItem.slug === 'invoice');

        assert.ok(fleetOpsTab);
        assert.strictEqual(fleetOpsTab.menuItem.route, 'operations.orders.index.details.virtual');
        assert.strictEqual(fleetOpsTab.menuItem.icon, 'file-invoice-dollar');
        assert.strictEqual(fleetOpsTab.menuItem.component.name, 'order-invoice');

        assert.ok(storefrontTab);
        assert.strictEqual(storefrontTab.menuItem.route, 'orders.index.view.virtual');
        assert.strictEqual(storefrontTab.menuItem.icon, 'file-invoice-dollar');
        assert.strictEqual(storefrontTab.menuItem.component.name, 'order-invoice');

        const customerTab = registrations.find(({ registry }) => registry === 'fleet-ops:component:customer:details');
        assert.deepEqual([customerTab.menuItem.slug, customerTab.menuItem.component.name, customerTab.menuItem.permission], ['invoices', 'customer/invoices', 'ledger list invoice']);
        assert.deepEqual(renderables, [
            ['fleet-ops:component:customer:details:stats', 'customer/invoices-stat'],
            ['fleet-ops:component:customer:details:overview', 'customer/unpaid-invoices'],
            ['fleet-ops:component:customer:header:pills', 'customer/invoices-pill'],
        ]);

        assert.deepEqual(dashboards, ['ledger']);

        const homeWidgets = widgetRegistrations.find(({ id }) => id === 'dashboard').widgets.map((widget) => (typeof widget.toObject === 'function' ? widget.toObject() : widget));
        assert.deepEqual(
            homeWidgets.filter((widget) => widget.default && widget.id.startsWith('ledger-kpi-')).map((widget) => [widget.id, widget.grid_options.w]),
            [
                ['ledger-kpi-revenue', 3],
                ['ledger-kpi-net-income', 3],
                ['ledger-kpi-outstanding-ar', 3],
                ['ledger-kpi-overdue-ar', 3],
            ],
            'the KPI tiles on the console dashboard fill one row'
        );
        assert.true(
            homeWidgets.some((widget) => widget.id === 'ledger-kpi-expenses'),
            'Expenses is still offered there'
        );

        assert.true(registries.includes('engine:ledger'), 'creates the sidebar registry');
        assert.true(registries.includes('@fleetbase/ledger-engine'), 'creates the engine-wide registry');
        assert.true(
            ['account', 'gateway', 'invoice', 'journal', 'transaction', 'wallet'].every((resource) =>
                [`ledger:component:${resource}:details`, `ledger:component:${resource}:form`, `ledger:component:${resource}:form:details`].every((name) => registries.includes(name))
            ),
            'creates details and form registries for every resource'
        );

        const slots = ['invoice:details:start', 'invoice:details:end', 'invoice:form:start', 'invoice:form:end', 'record-payment:form'];
        const settingsPages = ['invoice', 'payment', 'accounting'];

        assert.true(
            slots.every((name) => registries.includes(`ledger:component:${name}`)),
            'creates the invoice start/end and record payment registries'
        );
        assert.true(
            settingsPages.every((page) => registries.includes(`ledger:template:settings:${page}`)),
            'creates a registry per settings page'
        );

        const accountingSync = [
            'ledger:accounting-sync',
            'ledger:template:settings:accounting-sync',
            'ledger:component:accounting-sync:connection',
            'ledger:component:accounting-sync:mapping',
            'ledger:component:accounting-sync:log',
        ];

        assert.true(
            accountingSync.every((name) => registries.includes(name)),
            'creates the accounting sync registries'
        );

        const ledgerWidgets = widgetRegistrations.find((registration) => registration.id === 'ledger')?.widgets ?? [];
        assert.ok(ledgerWidgets.find((widget) => widget.id === 'ledger-kpi-revenue'));
        assert.ok(ledgerWidgets.find((widget) => widget.id === 'ledger-report-shortcuts'));
        assert.notOk(ledgerWidgets.find((widget) => widget.id === 'ledger-overview')?.default);
    });
});
