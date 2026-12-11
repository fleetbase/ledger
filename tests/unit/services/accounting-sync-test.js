import { module, test } from 'qunit';
import Service from '@ember/service';
import { setupTest } from 'fleetbase-ledger-engine/tests/helpers';

const CONNECTED = { id: 'conn_1', provider: 'xero', status: 'connected', external_name: 'Demo Company' };

class FetchStub extends Service {
    requests = [];
    providers = [{ key: 'xero', label: 'Xero', configured: true, connection: null }];
    links = [{ local_uuid: 'inv_1', provider: 'xero', state: 'synced', state_reason: null, external_url: 'https://accounting.example/invoices/1' }];

    get(path, query, options) {
        const params = decodeURIComponent(query.toString());

        this.requests.push({ method: 'GET', path: params ? `${path}?${params}` : path, namespace: options.namespace });

        if (path === 'accounting/providers') {
            return Promise.resolve({ providers: this.providers });
        }

        if (path === 'accounting/links') {
            return Promise.resolve({ links: this.links });
        }

        if (path.endsWith('/backfill')) {
            return Promise.resolve({ count: 12 });
        }

        return Promise.resolve({ reference: [], fetched_at: null });
    }

    post(path, data, options) {
        this.requests.push({ method: 'POST', path, data, namespace: options.namespace });

        if (path.endsWith('/connect')) {
            return Promise.resolve({ authorize_url: 'https://login.example/authorize' });
        }

        if (/connections\/conn_1\/(select-tenant|pause|resume|disconnect)$/.test(path)) {
            const status = { pause: 'paused', disconnect: 'disconnected' }[path.split('/').pop()] ?? 'connected';

            return Promise.resolve({ connection: { ...CONNECTED, status } });
        }

        return Promise.resolve({});
    }

    put(path, data, options) {
        this.requests.push({ method: 'PUT', path, data, namespace: options.namespace });

        return Promise.resolve({ mappings: data.mappings ?? [], missing: [{ kind: 'sales_account', local_key: '', message: 'Choose a sales account' }] });
    }
}

class AbilitiesStub extends Service {
    denied = [];

    can(permission) {
        return !this.denied.includes(permission);
    }
}

class IntlStub extends Service {
    t(key, options) {
        return options?.label ? `${key} ${options.label}` : key;
    }
}

class NotificationsStub extends Service {
    messages = [];

    success(message) {
        this.messages.push(message);
    }

    serverError(error) {
        this.messages.push(error);
    }
}

class RegistryServiceStub extends Service {
    providers = [];
    components = [];

    getRegistry(section, list) {
        return section === 'ledger:accounting-sync' && list === 'providers' ? this.providers : [];
    }

    registerRenderableComponent(registry, component) {
        this.components.push([registry, component.path ?? component.name]);
    }
}

class ResourceViewStub extends Service {
    registered = [];

    registerRowAction(extension, resource, action) {
        this.replace(`${extension}:${resource}:table:row-actions`, action);
    }

    registerDetailsMenuItem(extension, resource, action) {
        this.replace(`${extension}:${resource}:details:menu`, action);
    }

    registerTableColumn(extension, resource, column) {
        this.replace(`${extension}:${resource}:table:columns`, column);
    }

    replace(registry, item) {
        this.unregister(registry, item.id);
        this.registered.push({ registry, item });
    }

    unregister(registry, id) {
        this.registered = this.registered.filter((entry) => entry.registry !== registry || entry.item.id !== id);
    }

    ids(registry) {
        return this.registered.filter((entry) => entry.registry === registry).map((entry) => entry.item.id);
    }
}

module('Unit | Service | accounting-sync', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.register('service:intl', IntlStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:current-user', class extends Service {});
        this.owner.register('service:universe/registry-service', RegistryServiceStub);
        this.owner.register('service:universe/resource-view-service', ResourceViewStub);

        this.service = this.owner.lookup('service:accounting-sync');
        this.fetch = this.owner.lookup('service:fetch');
        this.registry = this.owner.lookup('service:universe/registry-service');
        this.views = this.owner.lookup('service:universe/resource-view-service');
        this.paths = () => this.fetch.requests.map((request) => `${request.method} ${request.path}`);
    });

    test('it makes no request while no provider is installed, or for a user who may not see sync', async function (assert) {
        assert.false(await this.service.ready(), 'nothing is installed');

        this.service.requestLinks({ id: 'inv_1' });
        assert.deepEqual(this.service.linksFor({ id: 'inv_1' }), []);
        await this.service.flushLinks();

        this.registry.providers = [{ key: 'xero', label: 'Xero' }];
        this.owner.lookup('service:abilities').denied = ['ledger view accounting-sync'];

        assert.false(await this.service.ready(), 'the user may not see accounting sync');
        assert.deepEqual(this.fetch.requests, []);
    });

    test('a providers call that fails never holds up the invoice list, and is not repeated for it', async function (assert) {
        this.registry.providers = [{ key: 'xero', label: 'Xero' }];
        this.fetch.get = (path) => {
            this.fetch.requests.push({ method: 'GET', path });

            return Promise.reject(new Error('Not found'));
        };

        assert.false(await this.service.ready());
        assert.false(await this.service.ready());
        assert.strictEqual(this.fetch.requests.length, 1);

        await assert.rejects(this.service.loadProviders(), /Not found/, 'the settings page still hears about it');
        assert.strictEqual(this.fetch.requests.length, 2);
    });

    test('it loads the providers once and merges what their engines registered', async function (assert) {
        this.registry.providers = [{ key: 'xero', label: 'Xero', logo: '/xero.svg' }];
        this.fetch.providers = [{ key: 'xero', label: 'Xero (API)', configured: true, connection: CONNECTED }];

        assert.true(await this.service.ready());
        assert.true(await this.service.ready());
        await this.service.loadProviders();

        assert.deepEqual(this.paths(), ['GET accounting/providers']);
        assert.strictEqual(this.fetch.requests[0].namespace, 'ledger/int/v1');
        assert.strictEqual(this.service.providers[0].label, 'Xero');
        assert.strictEqual(this.service.providers[0].logo, '/xero.svg');
        assert.deepEqual(
            this.service.linkedProviders.map((provider) => provider.key),
            ['xero']
        );
        assert.strictEqual(this.service.labelFor('xero'), 'Xero');

        await this.service.loadProviders({ force: true });
        assert.strictEqual(this.fetch.requests.length, 2, 'a forced load asks again');
    });

    test('it starts an authorisation and keeps the connection the API returns', async function (assert) {
        await this.service.loadProviders();

        const url = await this.service.connect(this.service.provider('xero'), '/ledger/settings/accounting-sync');

        assert.strictEqual(url, 'https://login.example/authorize');
        assert.deepEqual(this.fetch.requests[1], {
            method: 'POST',
            path: 'accounting/connections/xero/connect',
            data: { redirect_to: '/ledger/settings/accounting-sync' },
            namespace: 'ledger/int/v1',
        });
        assert.false(this.service.hasLinkedProvider);

        await this.service.selectTenant({ id: 'conn_1' }, 'tenant_1');

        assert.deepEqual(this.fetch.requests[2].data, { tenant_id: 'tenant_1' });
        assert.true(this.service.hasLinkedProvider);
        assert.strictEqual(this.service.provider('xero').connection.external_name, 'Demo Company');

        await this.service.pause(CONNECTED);
        assert.strictEqual(this.service.provider('xero').connection.status, 'paused');
        assert.true(this.service.hasLinkedProvider, 'a paused connection is still connected');

        await this.service.disconnect(CONNECTED);
        assert.false(this.service.hasLinkedProvider);
        assert.deepEqual(this.fetch.requests.pop().data, {}, 'links and mappings are kept for a reconnect');

        await this.service.disconnect(CONNECTED, { reset: true });
        assert.deepEqual(this.fetch.requests.pop().data, { reset: true }, 'unless the organisation is being let go');
    });

    test('it adds the invoice column and actions only while a provider is connected', async function (assert) {
        this.service.registerInvoiceViews();
        this.service.registerInvoiceViews();

        assert.deepEqual(this.views.ids('ledger:invoice:table:row-actions'), ['accounting-sync-now']);
        assert.deepEqual(this.views.ids('ledger:invoice:details:menu'), ['accounting-sync-now']);
        assert.deepEqual(this.views.ids('ledger:invoice:table:columns'), [], 'no column before a provider is connected');
        assert.deepEqual(this.registry.components, [['ledger:component:invoice:details:start', 'accounting-sync/invoice-status']]);

        const [{ item: syncNow }] = this.views.registered;

        assert.false(syncNow.isVisible({ id: 'inv_1' }), 'Sync now is hidden until a provider is connected');

        await this.service.loadProviders();
        await this.service.selectTenant({ id: 'conn_1' }, 'tenant_1');

        assert.true(syncNow.isVisible({ id: 'inv_1' }));
        assert.deepEqual(this.views.ids('ledger:invoice:table:columns'), ['accounting-sync-status']);
        assert.deepEqual(this.views.ids('ledger:invoice:table:row-actions'), ['accounting-sync-now', 'accounting-sync-view-xero']);
        assert.deepEqual(this.views.ids('ledger:invoice:details:menu'), ['accounting-sync-now', 'accounting-sync-view-xero']);

        const column = this.views.registered.find((entry) => entry.item.id === 'accounting-sync-status').item;

        assert.strictEqual(column.cellComponent, 'table/cell/accounting-sync-status');
        assert.strictEqual(column.permission, 'ledger view accounting-sync');
        assert.strictEqual(column.after, 'status');

        await this.service.disconnect(CONNECTED);
        assert.deepEqual(this.views.ids('ledger:invoice:table:columns'), [], 'the column goes when the last provider is disconnected');
        assert.deepEqual(this.views.ids('ledger:invoice:table:row-actions'), ['accounting-sync-now'], 'and so does its "View in"');
        assert.deepEqual(this.views.ids('ledger:invoice:details:menu'), ['accounting-sync-now']);
    });

    test('it reads the sync status of a page of invoices in one request', async function (assert) {
        this.fetch.providers = [{ key: 'xero', label: 'Xero', configured: true, connection: CONNECTED }];
        await this.service.loadProviders();
        this.fetch.requests = [];

        this.service.requestLinks({ uuid: 'inv_1', id: 'INV-0001' });
        this.service.requestLinks({ id: 'inv_2' });
        assert.deepEqual(this.service.linksFor({ id: 'inv_3' }), [], 'an unread record has no links yet, and is asked for');

        await this.service.flushLinks();

        assert.deepEqual(this.paths(), ['GET accounting/links?local_type=invoice&ids[]=inv_1&ids[]=inv_2&ids[]=inv_3']);
        assert.strictEqual(this.service.linkFor({ uuid: 'inv_1' }, 'xero').state, 'synced');
        assert.strictEqual(this.service.linkFor({ uuid: 'inv_1' }, 'qbo'), null);
        assert.deepEqual(this.service.linksFor({ id: 'inv_2' }), []);

        await this.service.flushLinks();
        assert.strictEqual(this.fetch.requests.length, 1, 'a record known to have no links is not asked for again');

        const viewThere = [];
        this.service.openExternal = (address) => viewThere.push(address);
        this.service.registerInvoiceViews();

        const view = this.views.registered.find((entry) => entry.item.id === 'accounting-sync-view-xero').item;

        assert.true(view.isVisible({ uuid: 'inv_1' }));
        assert.false(view.isVisible({ id: 'inv_2' }));
        view.fn({ uuid: 'inv_1' });
        assert.deepEqual(viewThere, ['https://accounting.example/invoices/1']);
    });

    test('it queues one record, and says so', async function (assert) {
        this.fetch.providers = [{ key: 'xero', label: 'Xero', configured: true, connection: CONNECTED }];
        await this.service.loadProviders();
        this.fetch.requests = [];

        await this.service.syncNow({ id: 'inv_1' });
        await this.service.syncNow({ id: 'inv_1' }, 'xero');
        await this.service.flushLinks();

        assert.deepEqual(this.fetch.requests[0].data, { local_type: 'invoice', id: 'inv_1' });
        assert.deepEqual(this.fetch.requests[1].data, { local_type: 'invoice', id: 'inv_1', provider: 'xero' });
        assert.deepEqual(this.owner.lookup('service:notifications').messages, ['accounting-sync.sync-queued', 'accounting-sync.sync-queued']);
        assert.strictEqual(this.paths()[2], 'GET accounting/links?local_type=invoice&ids[]=inv_1', 'its status is read again');
    });

    test('it keeps what is unmapped, caches reference lists, and shapes the log and backfill requests', async function (assert) {
        await this.service.saveMappings(CONNECTED, [{ kind: 'sales_account', local_key: '', external_id: 'acc-200' }]);

        assert.deepEqual(this.fetch.requests[0].data, { mappings: [{ kind: 'sales_account', local_key: '', external_id: 'acc-200' }] });
        assert.deepEqual(
            this.service.missingFor(CONNECTED).map((gap) => gap.message),
            ['Choose a sales account']
        );
        assert.deepEqual(this.service.missingFor({ id: 'other' }), []);

        this.fetch.requests = [];
        await this.service.loadReference(CONNECTED, 'account');
        await this.service.loadReference(CONNECTED, 'account');
        await this.service.loadReference(CONNECTED, 'tax_rate');
        await this.service.refreshReference(CONNECTED);
        await this.service.loadReference(CONNECTED, 'account');

        assert.deepEqual(this.paths(), [
            'GET accounting/connections/conn_1/reference?kind=account',
            'GET accounting/connections/conn_1/reference?kind=tax_rate',
            'POST accounting/connections/conn_1/reference/refresh',
            'GET accounting/connections/conn_1/reference?kind=account',
        ]);

        this.fetch.requests = [];
        await this.service.loadJobs(CONNECTED, { state: 'failed', localType: 'invoice', from: '2026-12-01', page: 2 });
        await this.service.saveSettings(CONNECTED, { settings: { trigger: 'manual' }, providerOptions: { invoice_status: 'DRAFT' } });
        assert.strictEqual(await this.service.backfillCount(CONNECTED, '2026-11-01'), 12);
        await this.service.backfill(CONNECTED, '2026-11-01');
        await this.service.retryJob({ id: 'job_1' });
        await this.service.retryFailed(CONNECTED);
        await this.service.resolveLink({ id: 'link_1' }, 'overwrite');
        await this.service.loadAppCredentials({ key: 'xero' });
        await this.service.saveAppCredentials({ key: 'xero' }, { client_id: 'abc' });

        assert.deepEqual(this.paths(), [
            'GET accounting/connections/conn_1/jobs?state=failed&local_type=invoice&from=2026-12-01&page=2&limit=25',
            'PUT accounting/connections/conn_1/settings',
            'GET accounting/connections/conn_1/backfill?since=2026-11-01',
            'POST accounting/connections/conn_1/backfill',
            'POST accounting/jobs/job_1/retry',
            'POST accounting/connections/conn_1/retry-failed',
            'POST accounting/links/link_1/resolve',
            'GET accounting/providers/xero/app-credentials',
            'PUT accounting/providers/xero/app-credentials',
            'GET accounting/providers',
        ]);
        assert.deepEqual(this.fetch.requests[8].data, { values: { client_id: 'abc' } });
        assert.deepEqual(this.fetch.requests[1].data, { settings: { trigger: 'manual' }, provider_options: { invoice_status: 'DRAFT' } });
        assert.deepEqual(this.fetch.requests[3].data, { since: '2026-11-01' });
        assert.deepEqual(this.fetch.requests[6].data, { action: 'overwrite' });
    });
});
