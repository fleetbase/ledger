import { module, test } from 'qunit';
import {
    buildQuery,
    callbackNotice,
    canRetry,
    connectionState,
    dateString,
    isLinked,
    localId,
    mappingRows,
    mappingsPayload,
    mergeProviders,
    pageInfo,
    pausedUntil,
    referenceOptions,
    resolveActions,
    stateFilter,
    supports,
} from '@fleetbase/ledger-engine/utils/accounting-sync';

module('Unit | Utility | accounting-sync', function () {
    test('buildQuery leaves blanks out and repeats array params', function (assert) {
        const query = buildQuery({ local_type: 'invoice', ids: ['a', 'b'], state: null, from: '', page: 2 });

        assert.strictEqual(decodeURIComponent(query.toString()), 'local_type=invoice&ids[]=a&ids[]=b&page=2');
        assert.strictEqual(buildQuery({}).toString(), '');
    });

    test('mergeProviders adds what an engine registered to the providers the API lists', function (assert) {
        const connectButton = { engine: '@acme/xero-engine', path: 'xero/connect-button' };
        const providers = mergeProviders(
            [
                { key: 'xero', label: 'Xero (API)', configured: true, capabilities: ['push_invoices'], connection: { id: 'c1', status: 'connected' } },
                { key: 'qbo', label: 'QuickBooks Online', configured: false },
            ],
            [
                { key: 'xero', label: 'Xero', description: 'Send invoices to Xero.', logo: '/xero.svg', connectButton },
                { key: 'sage', label: 'Sage' },
            ]
        );

        assert.deepEqual(
            providers.map((provider) => provider.key),
            ['xero', 'qbo'],
            'only providers the API knows are listed'
        );
        assert.strictEqual(providers[0].label, 'Xero');
        assert.strictEqual(providers[0].logo, '/xero.svg');
        assert.strictEqual(providers[0].connectButton, connectButton);
        assert.strictEqual(providers[0].connection.id, 'c1');
        assert.strictEqual(providers[1].label, 'QuickBooks Online', 'the API label is used when nothing is registered');
        assert.strictEqual(providers[1].connectButton, null);
        assert.strictEqual(providers[1].connection, null);
        assert.deepEqual(providers[1].capabilities, {});
        assert.deepEqual(providers[1].credential_fields, []);
    });

    test('supports reads what a provider can do, as the API sends it or as a list', function (assert) {
        assert.true(supports({ capabilities: { push_payments: true, pull_payments: false } }, 'push_payments'));
        assert.false(supports({ capabilities: { push_payments: true, pull_payments: false } }, 'pull_payments'));
        assert.true(supports({ capabilities: ['pull_payments'] }, 'pull_payments'));
        assert.false(supports({ capabilities: ['pull_payments'] }, 'push_payments'));
        assert.true(supports({ capabilities: {} }, 'push_payments'), 'a provider that says nothing is taken to do it all');
        assert.true(supports({}, 'push_payments'));
    });

    test('connection helpers read the state a card shows', function (assert) {
        assert.strictEqual(connectionState({ configured: false }), 'not_configured');
        assert.strictEqual(connectionState({ configured: true }), 'not_connected');
        assert.strictEqual(connectionState({ configured: true, connection: { status: 'disconnected' } }), 'not_connected');
        assert.strictEqual(connectionState({ configured: true, connection: { status: 'pending' } }), 'pending');
        assert.strictEqual(connectionState({ configured: false, connection: { status: 'connected' } }), 'connected');

        assert.true(isLinked({ status: 'connected' }));
        assert.true(isLinked({ status: 'needs_reconnect' }));
        assert.true(isLinked({ status: 'paused' }));
        assert.false(isLinked({ status: 'pending' }));
        assert.false(isLinked(null));

        const now = new Date('2026-12-11T10:00:00Z');

        assert.strictEqual(pausedUntil({ paused_until: '2026-12-11T09:00:00Z' }, now), null, 'a time already past is not a pause');
        assert.strictEqual(pausedUntil({ paused_until: '2026-12-11T11:00:00Z' }, now).toISOString(), '2026-12-11T11:00:00.000Z');
        assert.strictEqual(pausedUntil({}, now), null);
    });

    test('mappingRows builds the three tables with what is needed and what is missing', function (assert) {
        const rows = mappingRows({
            mappings: [
                { kind: 'sales_account', local_key: '', external_id: 'acc-200', external_code: '200' },
                { kind: 'tax_rate', local_key: '20', external_id: 'tax-20' },
            ],
            needed: { payment_methods: [{ key: 'cash', label: 'Cash' }], tax_rates: ['0', '7.5'] },
            missing: [
                { kind: 'payment_account', local_key: 'cash', message: 'Choose an account for cash payments' },
                { kind: 'tax_rate', local_key: '7.5', message: 'Map tax 7.5%' },
            ],
        });

        assert.deepEqual(
            rows.sales_account.map((row) => [row.local_key, row.external_id, row.missing]),
            [['', 'acc-200', null]]
        );
        assert.deepEqual(
            rows.payment_account.map((row) => [row.local_key, row.label, row.missing]),
            [
                ['', null, null],
                ['cash', 'Cash', 'Choose an account for cash payments'],
            ],
            'a default row, then one per payment method in use'
        );
        assert.deepEqual(
            rows.tax_rate.map((row) => [row.local_key, row.label, row.external_id, row.missing]),
            [
                ['0', '0%', null, null],
                ['7.5', '7.5%', null, 'Map tax 7.5%'],
                ['20', '20%', 'tax-20', null],
            ],
            'one per percentage in use, and any already mapped'
        );
        assert.deepEqual(mappingRows().sales_account.length, 1, 'an empty answer still has the sales account row');
    });

    test('mappingRows leaves out what the provider does not need for this connection', function (assert) {
        const unneeded = mappingRows({ mappings: [], needed: { sales_account: false, payment_methods: [], tax_rates: [] }, missing: [] });

        assert.deepEqual(unneeded, { sales_account: [], payment_account: [], tax_rate: [] });

        const mapped = mappingRows({ mappings: [{ kind: 'sales_account', local_key: '', external_id: 'acc-200' }], needed: { sales_account: false, payment_methods: [], tax_rates: [] } });

        assert.strictEqual(mapped.sales_account[0].external_id, 'acc-200', 'something already mapped is still shown');
    });

    test('mappingsPayload sends every row, with the code and name of a choice and null to remove one', function (assert) {
        const rows = [
            { kind: 'sales_account', local_key: '', external_id: 'acc-200', external_code: null },
            { kind: 'payment_account', local_key: '', external_id: null },
            { kind: 'payment_account', local_key: 'cash', external_id: 'acc-090', external_code: '090' },
        ];
        const reference = [{ external_id: 'acc-200', code: '200', name: 'Sales' }];

        assert.deepEqual(mappingsPayload(rows, reference), [
            { kind: 'sales_account', local_key: '', external_id: 'acc-200', external_code: '200', label: 'Sales' },
            { kind: 'payment_account', local_key: '', external_id: null, external_code: null, label: null },
            { kind: 'payment_account', local_key: 'cash', external_id: 'acc-090', external_code: '090', label: null },
        ]);
    });

    test('referenceOptions leaves archived items out, except the one already chosen', function (assert) {
        const reference = [
            { external_id: 'a1', code: '200', name: 'Sales', active: true },
            { external_id: 'a2', code: '', name: 'Old sales', active: false },
            { external_id: 'a3', code: '260', name: 'Other', active: false },
        ];

        assert.deepEqual(referenceOptions(reference), [{ value: 'a1', label: '200 — Sales', archived: false }]);
        assert.deepEqual(referenceOptions(reference, 'a2'), [
            { value: 'a1', label: '200 — Sales', archived: false },
            { value: 'a2', label: 'Old sales', archived: true },
        ]);
    });

    test('pageInfo, callbackNotice, resolveActions, stateFilter, canRetry, localId and dateString', function (assert) {
        assert.deepEqual(pageInfo({ total: 51, page: 2, limit: 25 }), { total: 51, limit: 25, page: 2, pages: 3, from: 26, to: 50, hasPrevious: true, hasNext: true });
        assert.deepEqual(pageInfo({}), { total: 0, limit: 25, page: 1, pages: 1, from: 0, to: 0, hasPrevious: false, hasNext: false });

        assert.deepEqual(callbackNotice({ provider: 'xero', status: 'connected' }), { provider: 'xero', status: 'connected', type: 'success', message: null });
        assert.deepEqual(callbackNotice({ provider: 'xero', status: 'error', message: 'Access was denied.' }), {
            provider: 'xero',
            status: 'error',
            type: 'error',
            message: 'Access was denied.',
        });
        assert.strictEqual(callbackNotice({ provider: 'xero', status: 'pending' }).type, 'info');
        assert.strictEqual(callbackNotice({ provider: 'xero' }), null, 'nothing to say without a status');
        assert.strictEqual(callbackNotice({ status: 'anything-else' }), null);

        assert.deepEqual(resolveActions('needs_attention'), ['overwrite', 'stop']);
        assert.deepEqual(resolveActions('out_of_sync'), ['overwrite', 'stop']);
        assert.deepEqual(resolveActions('deleted_there'), ['recreate', 'stop']);
        assert.deepEqual(resolveActions('synced'), []);

        assert.deepEqual(stateFilter('in_progress'), ['queued', 'waiting', 'running'], 'the log counts these three as queued');
        assert.strictEqual(stateFilter('failed'), 'failed');
        assert.strictEqual(stateFilter(''), null);

        assert.true(canRetry({ state: 'failed' }));
        assert.true(canRetry({ state: 'blocked' }));
        assert.false(canRetry({ state: 'succeeded' }));

        assert.strictEqual(localId({ uuid: 'u1', id: 'i1' }), 'u1');
        assert.strictEqual(localId({ id: 'i1' }), 'i1');
        assert.strictEqual(localId('u2'), 'u2');
        assert.strictEqual(localId(null), null);

        assert.strictEqual(dateString(new Date(2026, 11, 1)), '2026-12-01');
        assert.strictEqual(dateString('2026-12-01T10:00:00Z'), '2026-12-01');
        assert.strictEqual(dateString(undefined), null);
    });
});
