import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { debounce } from '@ember/runloop';
import { ExtensionComponent } from '@fleetbase/ember-core/contracts';
import { API_NAMESPACE, MANAGE_PERMISSION, PROVIDER_LIST, PROVIDER_REGISTRY, VIEW_PERMISSION, buildQuery, isLinked, localId, mergeProviders } from '../utils/accounting-sync';

const INVOICE_COLUMN = 'accounting-sync-status';
const SYNC_ACTION = 'accounting-sync-now';
const VIEW_ACTION = 'accounting-sync-view';

/**
 * Everything the console needs from `ledger/int/v1/accounting`: the installed
 * providers and their connections, mappings, options, the log, and the sync
 * status of records. Components stay thin and ask here.
 *
 * It also adds the sync column and the "Sync now" / "View in …" actions to
 * the invoice list and details, through the same `ledger:invoice:table` and
 * `ledger:invoice:details` registries another extension would use.
 *
 * The contract is docs/accounting-sync.md.
 */
export default class AccountingSyncService extends Service {
    @service fetch;
    @service abilities;
    @service intl;
    @service notifications;
    @service currentUser;
    @service('universe/registry-service') registryService;
    @service('universe/resource-view-service') resourceView;

    /** `providers` from the API; null until the first load. */
    @tracked apiProviders = null;

    /** Sync links by local record id (`{ [uuid]: [link] }`), filled a page at a time. */
    @tracked links = {};

    /** What is still unmapped, by connection id, as the API last reported it. */
    @tracked missingMappings = {};

    providersRequest = null;
    providersFailed = false;
    referenceRequests = new Map();
    pendingLinkIds = new Set();
    viewActionKeys = new Set();
    viewsRegistered = false;

    // ── Who may do what ───────────────────────────────────────────────────────

    get canView() {
        return this.abilities.can(VIEW_PERMISSION);
    }

    get canManage() {
        return this.abilities.can(MANAGE_PERMISSION);
    }

    /** An administrator of the instance: the only one who may enter a provider's app credentials. */
    get isAdmin() {
        return Boolean(this.currentUser?.isAdmin);
    }

    // ── Providers and connections ─────────────────────────────────────────────

    /** What provider engines registered in the console. */
    get registered() {
        return this.registryService.getRegistry(PROVIDER_REGISTRY, PROVIDER_LIST) ?? [];
    }

    get isLoaded() {
        return this.apiProviders !== null;
    }

    /** The installed providers, each with its connection and its console entry. */
    get providers() {
        return mergeProviders(this.apiProviders ?? [], this.registered);
    }

    /** The providers this organisation is connected to. */
    get linkedProviders() {
        return this.providers.filter((provider) => isLinked(provider.connection));
    }

    get hasLinkedProvider() {
        return this.linkedProviders.length > 0;
    }

    provider(key) {
        return this.providers.find((provider) => provider.key === key) ?? null;
    }

    /** A provider's name, before the API has answered if need be. */
    labelFor(key) {
        const entry = Array.from(this.registered).find((candidate) => (candidate?.key ?? candidate?._registryKey) === key);

        return this.provider(key)?.label ?? entry?.label ?? key ?? this.intl.t('accounting-sync.accounting-system');
    }

    /**
     * Load the providers, once for the session unless forced.
     *
     * @returns {Promise<Array>}
     */
    loadProviders({ force = false } = {}) {
        if (!force && this.providersRequest) {
            return this.providersRequest;
        }

        const request = this.read('providers')
            .then(({ providers = [] } = {}) => {
                this.apiProviders = providers;
                this.providersFailed = false;
                this.syncInvoiceViews();

                return this.providers;
            })
            .catch((error) => {
                if (this.providersRequest === request) {
                    this.providersRequest = null;
                }

                this.providersFailed = true;

                throw error;
            });

        this.providersRequest = request;

        return request;
    }

    /**
     * Whether records can show a sync status, for the invoice list and
     * details. Makes no request when no provider is installed in the console
     * or the user may not see accounting sync, never rejects, and does not ask
     * again in a session where the providers could not be read (the settings
     * page does, with `loadProviders`).
     *
     * @returns {Promise<Boolean>}
     */
    async ready() {
        if (!this.canView || (!this.isLoaded && (this.providersFailed || this.registered.length === 0))) {
            return false;
        }

        try {
            await this.loadProviders();
        } catch {
            return false;
        }

        return this.hasLinkedProvider;
    }

    /** Start an authorisation; resolves with the address to send the browser to. */
    async connect(provider, redirectTo = null) {
        const { authorize_url: authorizeUrl } = await this.send(`connections/${provider?.key ?? provider}/connect`, redirectTo ? { redirect_to: redirectTo } : {});

        return authorizeUrl;
    }

    selectTenant(connection, tenantId) {
        return this.changeConnection(connection, 'select-tenant', { tenant_id: tenantId });
    }

    /**
     * End a connection. Its links and mappings stay, so the same organisation
     * can be reconnected; with `reset` they go, so a different one can be.
     */
    disconnect(connection, { reset = false } = {}) {
        return this.changeConnection(connection, 'disconnect', reset ? { reset: true } : {});
    }

    pause(connection) {
        return this.changeConnection(connection, 'pause');
    }

    resume(connection) {
        return this.changeConnection(connection, 'resume');
    }

    async changeConnection(connection, action, data = {}) {
        const { connection: changed } = await this.send(`connections/${connection.id}/${action}`, data);

        return this.setConnection(changed ?? connection);
    }

    /** Put a connection the API returned in place of the one held for its provider. */
    setConnection(connection) {
        if (connection && this.apiProviders) {
            this.apiProviders = this.apiProviders.map((provider) => (provider.key === connection.provider ? { ...provider, connection } : provider));
            this.syncInvoiceViews();
        }

        return connection;
    }

    /**
     * A provider's own app credentials, for an instance administrator:
     * `{ fields: [{ key, label, secret?, help? }], values, source: env | saved | none }`.
     */
    loadAppCredentials(provider) {
        return this.read(`providers/${provider?.key ?? provider}/app-credentials`);
    }

    /** Save them, then read the providers again: one that had none is now set up. */
    async saveAppCredentials(provider, values = {}) {
        const response = await this.replace(`providers/${provider?.key ?? provider}/app-credentials`, { values });

        await this.loadProviders({ force: true });

        return response;
    }

    /** Send the browser to a provider's consent screen. */
    leaveFor(url) {
        window.location.assign(url);
    }

    openExternal(url) {
        window.open(url, '_blank', 'noopener,noreferrer');
    }

    // ── Options ───────────────────────────────────────────────────────────────

    loadSettings(connection) {
        return this.read(`connections/${connection.id}/settings`);
    }

    saveSettings(connection, { settings = {}, providerOptions = {} } = {}) {
        return this.replace(`connections/${connection.id}/settings`, { settings, provider_options: providerOptions });
    }

    // ── Mapping ───────────────────────────────────────────────────────────────

    async loadMappings(connection) {
        return this.rememberMissing(connection, await this.read(`connections/${connection.id}/mappings`));
    }

    async saveMappings(connection, mappings = []) {
        return this.rememberMissing(connection, await this.replace(`connections/${connection.id}/mappings`, { mappings }));
    }

    rememberMissing(connection, response = {}) {
        this.missingMappings = { ...this.missingMappings, [connection.id]: response?.missing ?? [] };

        return response;
    }

    missingFor(connection) {
        return this.missingMappings[connection?.id] ?? [];
    }

    /**
     * A cached list from the provider (`account`, `tax_rate`, …), asked for
     * once per connection and kind until it is refreshed.
     *
     * @returns {Promise<{ reference: Array, fetched_at: ?String }>}
     */
    loadReference(connection, kind) {
        const key = `${connection.id}:${kind}`;

        if (!this.referenceRequests.has(key)) {
            const request = this.read(`connections/${connection.id}/reference`, { kind }).catch((error) => {
                this.referenceRequests.delete(key);
                throw error;
            });

            this.referenceRequests.set(key, request);
        }

        return this.referenceRequests.get(key);
    }

    /** Ask the provider for its lists again, and forget the cached ones. */
    async refreshReference(connection) {
        const response = await this.send(`connections/${connection.id}/reference/refresh`);

        for (const key of [...this.referenceRequests.keys()]) {
            if (key.startsWith(`${connection.id}:`)) {
                this.referenceRequests.delete(key);
            }
        }

        return response;
    }

    // ── Log ───────────────────────────────────────────────────────────────────

    loadJobs(connection, { state = null, localType = null, from = null, to = null, page = 1, limit = 25 } = {}) {
        return this.read(`connections/${connection.id}/jobs`, { state, local_type: localType, from, to, page, limit });
    }

    async loadJob(id) {
        const { job } = await this.read(`jobs/${id}`);

        return job;
    }

    async retryJob(job) {
        const { job: retried } = await this.send(`jobs/${job.id}/retry`);

        return retried ?? job;
    }

    retryFailed(connection) {
        return this.send(`connections/${connection.id}/retry-failed`);
    }

    /** How many invoices "sync since" would queue. */
    async backfillCount(connection, since) {
        const { count = 0 } = await this.read(`connections/${connection.id}/backfill`, { since });

        return count;
    }

    backfill(connection, since) {
        return this.send(`connections/${connection.id}/backfill`, { since });
    }

    // ── Records ───────────────────────────────────────────────────────────────

    /** Queue one record now, for one provider or for every connected one. */
    sync(localType, id, provider = null) {
        return this.send('sync', provider ? { local_type: localType, id, provider } : { local_type: localType, id });
    }

    /** "Sync now" on an invoice: queue it, say so, and read its status again. */
    async syncNow(invoice, provider = null) {
        try {
            await this.sync('invoice', invoice.id, provider);
            this.notifications.success(this.intl.t('accounting-sync.sync-queued'));
            this.requestLinks(invoice);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    async resolveLink(link, action) {
        const { link: resolved } = await this.send(`links/${link.id}/resolve`, { action });

        if (resolved?.local_uuid) {
            this.requestLinks(resolved.local_uuid);
        }

        return resolved ?? link;
    }

    /**
     * The sync links known for a record. Asks for them, with the rest of the
     * page, the first time a record is read.
     *
     * @returns {Array}
     */
    linksFor(record) {
        const id = localId(record);
        const known = id ? this.links[id] : [];

        if (known === undefined) {
            this.requestLinks(id);
        }

        return known ?? [];
    }

    linkFor(record, providerKey) {
        return this.linksFor(record).find((link) => link.provider === providerKey) ?? null;
    }

    /**
     * Read the links of one or more records again. Requests made together
     * (a page of table rows) go out as one `GET accounting/links`.
     */
    requestLinks(records) {
        if (!this.canView || !this.hasLinkedProvider) {
            return;
        }

        const ids = (Array.isArray(records) ? records : [records]).map(localId).filter(Boolean);
        if (ids.length === 0) {
            return;
        }

        ids.forEach((id) => this.pendingLinkIds.add(id));
        debounce(this, this.flushLinks, 25);
    }

    async flushLinks() {
        const ids = [...this.pendingLinkIds];
        this.pendingLinkIds.clear();

        if (ids.length === 0 || this.isDestroying || this.isDestroyed) {
            return;
        }

        const found = Object.fromEntries(ids.map((id) => [id, []]));

        try {
            const { links = [] } = await this.read('links', { local_type: 'invoice', ids });

            for (const link of links) {
                (found[link.local_uuid] ??= []).push(link);
            }
        } catch {
            // Status is extra: a list that cannot read it still shows its invoices.
        }

        if (!this.isDestroying && !this.isDestroyed) {
            this.links = { ...this.links, ...found };
        }
    }

    // ── Invoice list and details ──────────────────────────────────────────────

    /**
     * Add "Sync now" to the invoice row actions and details menu, and the
     * status section to the invoice details. They show only once a provider
     * is connected; the column and "View in …" follow in `syncInvoiceViews`.
     */
    registerInvoiceViews() {
        if (this.viewsRegistered || !this.resourceView) {
            return;
        }

        this.viewsRegistered = true;

        const syncNow = {
            id: SYNC_ACTION,
            label: this.intl.t('accounting-sync.sync-now'),
            icon: 'rotate',
            permission: MANAGE_PERMISSION,
            fn: (invoice) => this.syncNow(invoice),
            isVisible: () => this.canManage && this.hasLinkedProvider,
        };

        this.resourceView.registerRowAction('ledger', 'invoice', syncNow);
        this.resourceView.registerDetailsMenuItem('ledger', 'invoice', syncNow);
        this.registryService.registerRenderableComponent('ledger:component:invoice:details:start', new ExtensionComponent('@fleetbase/ledger-engine', 'accounting-sync/invoice-status'));
        this.syncInvoiceViews();
    }

    /**
     * Keep the status column and each provider's "View in …" action in step
     * with the connections: there while a provider is connected, gone when
     * none is.
     */
    syncInvoiceViews() {
        if (!this.viewsRegistered) {
            return;
        }

        const linked = this.linkedProviders;

        // "View in …" of a provider that is no longer connected goes.
        for (const key of [...this.viewActionKeys].filter((candidate) => !linked.some((provider) => provider.key === candidate))) {
            this.resourceView.unregister('ledger:invoice:table:row-actions', `${VIEW_ACTION}-${key}`);
            this.resourceView.unregister('ledger:invoice:details:menu', `${VIEW_ACTION}-${key}`);
            this.viewActionKeys.delete(key);
        }

        if (linked.length === 0) {
            this.resourceView.unregister('ledger:invoice:table:columns', INVOICE_COLUMN);
            return;
        }

        this.resourceView.registerTableColumn('ledger', 'invoice', {
            id: INVOICE_COLUMN,
            label: this.intl.t('accounting-sync.column'),
            valuePath: 'id',
            cellComponent: 'table/cell/accounting-sync-status',
            permission: VIEW_PERMISSION,
            width: '130px',
            sortable: false,
            resizable: true,
            after: 'status',
        });

        for (const provider of linked) {
            const viewThere = {
                id: `${VIEW_ACTION}-${provider.key}`,
                label: this.intl.t('accounting-sync.view-in', { label: provider.label }),
                icon: 'arrow-up-right-from-square',
                fn: (invoice) => this.openExternal(this.linkFor(invoice, provider.key)?.external_url),
                isVisible: (invoice) => Boolean(this.linkFor(invoice, provider.key)?.external_url),
            };

            this.resourceView.registerRowAction('ledger', 'invoice', viewThere);
            this.resourceView.registerDetailsMenuItem('ledger', 'invoice', viewThere);
            this.viewActionKeys.add(provider.key);
        }
    }

    // ── Requests ──────────────────────────────────────────────────────────────

    // Named for what they do rather than `get`/`post`/`put`: a service's own `get` is Ember's.

    read(path, query = {}) {
        return this.fetch.get(`accounting/${path}`, buildQuery(query), { namespace: API_NAMESPACE });
    }

    send(path, data = {}) {
        return this.fetch.post(`accounting/${path}`, data, { namespace: API_NAMESPACE });
    }

    replace(path, data = {}) {
        return this.fetch.put(`accounting/${path}`, data, { namespace: API_NAMESPACE });
    }
}
