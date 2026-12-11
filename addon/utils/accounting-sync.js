/**
 * Shared names and pure helpers for Ledger's accounting sync screens.
 * The contract they follow is docs/accounting-sync.md.
 */

/** The registry a provider's engine adds its card to: list `providers`, keyed by provider key. */
export const PROVIDER_REGISTRY = 'ledger:accounting-sync';
export const PROVIDER_LIST = 'providers';

export const VIEW_PERMISSION = 'ledger view accounting-sync';
export const MANAGE_PERMISSION = 'ledger manage accounting-sync';

export const API_NAMESPACE = 'ledger/int/v1';

/** Badge colours (ember-ui status badges) for a connection, a link and a queue job. */
export const CONNECTION_COLOURS = { connected: 'green', pending: 'yellow', needs_reconnect: 'red', paused: 'yellow', disconnected: 'gray', not_connected: 'gray', not_configured: 'gray' };
export const LINK_COLOURS = { pending: 'yellow', synced: 'green', failed: 'red', needs_attention: 'yellow', out_of_sync: 'yellow', skipped: 'gray', voided: 'gray', deleted_there: 'red' };
export const JOB_COLOURS = { queued: 'info', running: 'info', waiting: 'yellow', held: 'yellow', blocked: 'yellow', succeeded: 'green', skipped: 'gray', failed: 'red', cancelled: 'gray' };

export const JOB_STATES = ['queued', 'running', 'waiting', 'held', 'blocked', 'succeeded', 'skipped', 'failed', 'cancelled'];
/** The log's `counts.queued` is everything on its way; filtering by it asks for these states. */
export const IN_PROGRESS = 'in_progress';
const IN_PROGRESS_STATES = ['queued', 'waiting', 'running'];
export const RECORD_TYPES = ['customer', 'invoice', 'payment'];
export const TRIGGERS = ['on_send', 'manual'];

/** A connection in one of these states has an organisation behind it. */
const LINKED_STATUSES = ['connected', 'needs_reconnect', 'paused'];

/** What a person can do about a record that was changed or deleted in the accounting system. */
const RESOLVE_ACTIONS = {
    needs_attention: ['overwrite', 'stop'],
    out_of_sync: ['overwrite', 'stop'],
    deleted_there: ['recreate', 'stop'],
};

export function colourFor(colours, state) {
    return colours[state] ?? 'gray';
}

/**
 * Query params for the fetch service: blank values are left out and an array
 * becomes repeated `key[]` params.
 *
 * @param {Object} params
 * @returns {URLSearchParams}
 */
export function buildQuery(params = {}) {
    const query = new URLSearchParams();

    for (const [key, value] of Object.entries(params ?? {})) {
        if (Array.isArray(value)) {
            value.filter(isPresent).forEach((item) => query.append(`${key}[]`, item));
        } else if (isPresent(value)) {
            query.append(key, value);
        }
    }

    return query;
}

function isPresent(value) {
    return value !== null && value !== undefined && value !== '';
}

/**
 * The providers the API lists, each with what its engine registered in the
 * console (label, description, logo and its optional components). The API
 * decides which providers exist; a registry entry only adds to one.
 *
 * @param {Array} apiProviders `providers` from `GET accounting/providers`
 * @param {Array} registered The `ledger:accounting-sync` / `providers` registry
 * @returns {Array}
 */
export function mergeProviders(apiProviders = [], registered = []) {
    const entries = Array.from(registered ?? []);

    return Array.from(apiProviders ?? []).map((provider) => {
        const entry = entries.find((candidate) => (candidate?.key ?? candidate?._registryKey) === provider.key) ?? {};

        return {
            description: null,
            logo: null,
            connectButton: null,
            optionsForm: null,
            tenantPicker: null,
            ...entry,
            ...provider,
            label: entry.label ?? provider.label ?? provider.key,
            capabilities: provider.capabilities ?? {},
            credential_fields: provider.credential_fields ?? [],
            connection: provider.connection ?? null,
        };
    });
}

/**
 * Whether a provider can do something (`push_payments`, `pull_payments`, …).
 * The API sends `{ capability: Boolean }`; a list of names is read too, and a
 * provider that says nothing is taken to do it all.
 */
export function supports(provider, capability) {
    const capabilities = provider?.capabilities ?? {};

    if (Array.isArray(capabilities)) {
        return capabilities.length === 0 || capabilities.includes(capability);
    }

    return Object.keys(capabilities).length === 0 || Boolean(capabilities[capability]);
}

/** The `state` param of the log for a filter value: `in_progress` is three states. */
export function stateFilter(state) {
    return state === IN_PROGRESS ? [...IN_PROGRESS_STATES] : state || null;
}

/** Whether a connection has an organisation behind it (connected, paused or waiting to be reconnected). */
export function isLinked(connection) {
    return LINKED_STATUSES.includes(connection?.status);
}

/**
 * What a provider's card shows as its status: `not_configured` and
 * `not_connected` when there is no connection to speak of, else the
 * connection's own status.
 */
export function connectionState(provider) {
    const status = provider?.connection?.status;

    if (status && status !== 'disconnected') {
        return status;
    }

    return provider?.configured === false ? 'not_configured' : 'not_connected';
}

/** The time a connection is waiting for (a provider's rate limit), when that is still ahead. */
export function pausedUntil(connection, now = new Date()) {
    if (!connection?.paused_until) {
        return null;
    }

    const date = new Date(connection.paused_until);

    return !Number.isNaN(date.getTime()) && date > now ? date : null;
}

/** "200 — Sales", or the name alone when the provider has no codes. */
export function referenceLabel(item) {
    return [item?.code, item?.name].filter(isPresent).join(' — ') || item?.external_id || '';
}

/**
 * Options for a mapping dropdown: the active items, plus the one already
 * chosen when it has since been archived (so the row still shows it).
 */
export function referenceOptions(reference = [], selectedId = null) {
    return Array.from(reference ?? [])
        .filter((item) => item.active !== false || (selectedId && item.external_id === selectedId))
        .map((item) => ({ value: item.external_id, label: referenceLabel(item), archived: item.active === false }));
}

/**
 * The rows of the three mapping tables, from `GET connections/{id}/mappings`.
 * Payment accounts get a default row (local key '') and one per payment
 * method in use; tax rates one per percentage in use. A kind the provider does
 * not need for this connection (`needed.sales_account` false, no payment
 * methods) has no rows, unless something is mapped for it already.
 *
 * @returns {{ sales_account: Array, payment_account: Array, tax_rate: Array }}
 */
export function mappingRows({ mappings = [], needed = {}, missing = [] } = {}) {
    const row = (kind, localKey, label = null) => {
        const key = String(localKey ?? '');
        const mapping = mappings.find((candidate) => candidate.kind === kind && String(candidate.local_key ?? '') === key);
        const gap = missing.find((candidate) => candidate.kind === kind && String(candidate.local_key ?? '') === key);

        return { kind, local_key: key, label, external_id: mapping?.external_id ?? null, external_code: mapping?.external_code ?? null, missing: gap?.message ?? null };
    };

    const keysOf = (kind) => mappings.filter((mapping) => mapping.kind === kind).map((mapping) => String(mapping.local_key ?? ''));
    const unique = (values) => [...new Set(values)];

    const methods = (needed.payment_methods ?? []).map((method) => ({ key: String(method.key), label: method.label ?? method.key }));
    const methodKeys = unique([...methods.map((method) => method.key), ...keysOf('payment_account')]).filter((key) => key !== '');
    const taxKeys = unique([...(needed.tax_rates ?? []).map(String), ...keysOf('tax_rate')]);

    const needsSales = needed.sales_account !== false || keysOf('sales_account').length > 0;
    const needsPayments = methods.length > 0 || keysOf('payment_account').length > 0;
    const methodLabel = (key) => methods.find((method) => method.key === key)?.label ?? key;
    const paymentRows = [row('payment_account', ''), ...methodKeys.map((key) => row('payment_account', key, methodLabel(key)))];

    return {
        sales_account: needsSales ? [row('sales_account', '')] : [],
        payment_account: needsPayments ? paymentRows : [],
        tax_rate: taxKeys.map((key) => row('tax_rate', key, `${key}%`)),
    };
}

/**
 * The body of `PUT connections/{id}/mappings`: every row, with the code and
 * name of what was chosen. A row with no choice is sent with a null
 * `external_id`, which removes its mapping.
 */
export function mappingsPayload(rows = [], reference = []) {
    return rows.map((row) => {
        if (!isPresent(row.external_id)) {
            return { kind: row.kind, local_key: row.local_key, external_id: null, external_code: null, label: null };
        }

        const item = reference.find((candidate) => candidate.external_id === row.external_id);

        return { kind: row.kind, local_key: row.local_key, external_id: row.external_id, external_code: item?.code ?? row.external_code ?? null, label: item?.name ?? null };
    });
}

/** Paging figures for the log, from `meta: { total, page, limit }`. */
export function pageInfo(meta = {}) {
    const total = Number(meta?.total) || 0;
    const limit = Number(meta?.limit) || 25;
    const page = Number(meta?.page) || 1;
    const pages = Math.max(1, Math.ceil(total / limit));

    return { total, limit, page, pages, from: total ? (page - 1) * limit + 1 : 0, to: Math.min(total, page * limit), hasPrevious: page > 1, hasNext: page < pages };
}

/**
 * What the public OAuth callback asked the page to say, from the query
 * params it sends the browser back with.
 *
 * @returns {{ provider: ?String, status: String, type: String, message: ?String }|null}
 */
export function callbackNotice({ provider = null, status = null, message = null } = {}) {
    const type = { connected: 'success', pending: 'info', error: 'error' }[status];

    return type ? { provider: provider || null, status, type, message: message || null } : null;
}

/** `overwrite`, `stop`, `recreate`: what can be done for a link in this state. */
export function resolveActions(state) {
    return RESOLVE_ACTIONS[state] ?? [];
}

/** Whether a queue job can be sent again by hand. */
export function canRetry(job) {
    return ['failed', 'blocked'].includes(job?.state);
}

/** The id a link is stored against for a record: its uuid, else its id. */
export function localId(record) {
    if (typeof record === 'string') {
        return record;
    }

    return record?.uuid ?? record?.id ?? null;
}

/** A person's name out of `connected_by`, which may be a name or a small user object. */
export function personName(person) {
    if (typeof person === 'string') {
        return person;
    }

    return person?.name ?? person?.email ?? null;
}

/** `YYYY-MM-DD` for a date picked in the browser (its local day), or null. */
export function dateString(value) {
    if (!value) {
        return null;
    }

    if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}/.test(value)) {
        return value.slice(0, 10);
    }

    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    const pad = (number) => String(number).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}
