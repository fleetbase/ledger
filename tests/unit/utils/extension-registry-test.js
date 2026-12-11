import { module, test } from 'qunit';
import { lookupVirtualMenuItem, registeredTabs, registeredPanelTabs } from '@fleetbase/ledger-engine/utils/extension-registry';

function menuServiceWith(items = [], panels = []) {
    return {
        getMenuItems: () => items,
        getMenuPanels: () => panels,
        lookupMenuItem(registry, slug, view = null, section = null) {
            return items.find((item) => item.slug === slug && (!view || item.view === view) && (!section || item.section === section));
        },
    };
}

module('Unit | Utility | extension-registry', function () {
    test('lookupVirtualMenuItem finds sectioned, unsectioned and panel items', function (assert) {
        const sync = { slug: 'sync', section: 'settings' };
        const audit = { slug: 'audit-trail', section: null };
        const payRuns = { slug: 'pay-runs' };
        const menuService = menuServiceWith([sync, audit], [{ slug: 'payroll', items: [payRuns] }]);

        assert.strictEqual(lookupVirtualMenuItem(menuService, 'sync', null, 'settings'), sync);
        assert.strictEqual(lookupVirtualMenuItem(menuService, 'sync', null, 'billing'), undefined, 'an item is only found under its own section');
        assert.strictEqual(lookupVirtualMenuItem(menuService, 'audit-trail', null, 'extensions'), audit);
        assert.strictEqual(lookupVirtualMenuItem(menuService, 'sync', null, 'extensions'), undefined, 'a sectioned item is not found under extensions');
        assert.strictEqual(lookupVirtualMenuItem(menuService, 'pay-runs', null, 'payroll'), payRuns);
        assert.strictEqual(lookupVirtualMenuItem(menuService, 'missing', null, 'settings'), undefined);
    });

    test('registeredTabs keeps tabs that can open and routes component tabs to the virtual route', function (assert) {
        const routed = { title: 'Routed', slug: 'routed', route: 'billing.invoices.index.details.custom' };
        const component = { title: 'Sync', slug: 'sync', route: null, component: { engine: '@acme/sync-engine', path: 'invoice-sync' } };
        const menuService = menuServiceWith([routed, component, { title: 'Nothing to open' }, null]);
        const tabs = registeredTabs(menuService, 'ledger:component:invoice:details', 'billing.invoices.index.details.virtual');

        assert.deepEqual(
            tabs.map((tab) => [tab.slug, tab.route]),
            [
                ['routed', 'billing.invoices.index.details.custom'],
                ['sync', 'billing.invoices.index.details.virtual'],
            ]
        );
        assert.strictEqual(component.route, null, 'the registered item is not changed');
        assert.deepEqual(registeredTabs({ getMenuItems: () => undefined }, 'ledger:component:invoice:details'), []);
    });

    test('registeredPanelTabs keeps tabs with a component', function (assert) {
        const menuService = menuServiceWith([
            { title: 'Routed', slug: 'routed', route: 'somewhere' },
            { title: 'Sync', id: 'sync', slug: 'sync', component: 'invoice-sync' },
        ]);

        assert.deepEqual(
            registeredPanelTabs(menuService, 'ledger:component:invoice:details').map((tab) => [tab.key, tab.label]),
            [['sync', 'Sync']]
        );
    });
});
