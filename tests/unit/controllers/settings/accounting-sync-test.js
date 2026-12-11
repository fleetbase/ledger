import { module, test } from 'qunit';
import Service from '@ember/service';
import { settled } from '@ember/test-helpers';
import { setupTest } from 'fleetbase-ledger-engine/tests/helpers';

class AccountingSyncStub extends Service {
    canManage = true;
    isLoaded = true;
    loads = [];
    connected = [];
    left = [];
    providers = [
        { key: 'xero', label: 'Xero', connection: { id: 'conn_1', provider: 'xero', status: 'needs_reconnect' } },
        { key: 'qbo', label: 'QuickBooks Online', connection: { id: 'conn_2', provider: 'qbo', status: 'connected' } },
        { key: 'sage', label: 'Sage', connection: null },
    ];

    get linkedProviders() {
        return this.providers.filter((provider) => provider.connection);
    }

    labelFor(key) {
        return this.providers.find((provider) => provider.key === key)?.label ?? key;
    }

    loadProviders(options) {
        this.loads.push(options);
        return Promise.resolve(this.providers);
    }

    loadMappings() {
        return Promise.resolve({});
    }

    missingFor(connection) {
        return connection?.id === 'conn_1' ? [{ kind: 'sales_account', local_key: '', message: 'Choose a sales account' }] : [];
    }

    connect(provider, redirectTo) {
        this.connected.push([provider.key, redirectTo]);
        return Promise.resolve('https://login.example/authorize');
    }

    leaveFor(address) {
        this.left.push(address);
    }
}

class NotificationsStub extends Service {
    messages = [];

    success(message) {
        this.messages.push(['success', message]);
    }

    info(message) {
        this.messages.push(['info', message]);
    }

    error(message) {
        this.messages.push(['error', message]);
    }

    serverError(error) {
        this.messages.push(['serverError', error]);
    }
}

class IntlStub extends Service {
    t(key, options) {
        return options?.label ? `${key} ${options.label}` : key;
    }
}

class HostRouterStub extends Service {
    urlFor(route) {
        return route === 'console.ledger.settings.accounting-sync' ? '/ledger/settings/accounting-sync' : '/';
    }
}

module('Unit | Controller | settings/accounting-sync', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:accounting-sync', AccountingSyncStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:intl', IntlStub);
        this.owner.register('service:host-router', HostRouterStub);
        this.owner.register('service:modals-manager', class extends Service {});

        this.controller = this.owner.lookup('controller:settings/accounting-sync');
        this.accountingSync = this.owner.lookup('service:accounting-sync');
        this.notifications = this.owner.lookup('service:notifications');
    });

    test('it says what the OAuth callback reported once, then drops the query params', async function (assert) {
        this.controller.setProperties({ provider: 'qbo', status: 'error', message: 'Access was denied.', tab: 'log' });
        this.controller.arrive();
        await settled();

        assert.deepEqual(this.notifications.messages, [['error', 'Access was denied.']]);
        assert.deepEqual(this.controller.notice, { provider: 'qbo', status: 'error', type: 'error', message: 'Access was denied.' });
        assert.strictEqual(this.controller.tab, 'connection');
        assert.deepEqual([this.controller.provider, this.controller.status, this.controller.message], [null, null, null]);
        assert.deepEqual(this.accountingSync.loads, [{ force: true }], 'the providers are read again after a callback');

        this.controller.arrive();
        await settled();

        assert.strictEqual(this.notifications.messages.length, 1, 'coming back to the page does not repeat it');
        assert.deepEqual(this.accountingSync.loads[1], { force: false });
    });

    test('it announces a connected and a pending callback in their own words', async function (assert) {
        this.controller.setProperties({ provider: 'xero', status: 'connected' });
        this.controller.arrive();
        await settled();

        this.controller.setProperties({ provider: 'xero', status: 'pending' });
        this.controller.arrive();
        await settled();

        assert.deepEqual(this.notifications.messages, [
            ['success', 'accounting-sync.connected-notice Xero'],
            ['info', 'accounting-sync.pending-notice Xero'],
        ]);
    });

    test('its tabs act on the selected connected provider', function (assert) {
        assert.strictEqual(this.controller.selectedProvider.key, 'xero', 'the first connected provider by default');
        assert.true(this.controller.needsReconnect);
        assert.strictEqual(this.controller.tabs.find((tab) => tab.id === 'mapping').badge, 1, 'the Mapping tab counts what is unmapped');

        this.controller.selectProvider({ key: 'qbo' });

        assert.strictEqual(this.controller.connection.id, 'conn_2');
        assert.false(this.controller.needsReconnect);
        assert.deepEqual(this.controller.missingMappings, []);

        this.controller.selectTab({ id: 'log' });
        assert.strictEqual(this.controller.tab, 'log');
    });

    test('connecting asks for the consent address with the page to come back to, and goes there', async function (assert) {
        await this.controller.connect.perform({ key: 'sage', label: 'Sage' });

        assert.deepEqual(this.accountingSync.connected, [['sage', '/ledger/settings/accounting-sync']]);
        assert.deepEqual(this.accountingSync.left, ['https://login.example/authorize']);
    });
});
