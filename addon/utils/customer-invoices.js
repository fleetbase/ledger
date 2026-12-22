const FRESH_FOR = 5000;
const summaries = new Map();

/**
 * A customer's invoices at a glance: `{ total, unpaid, next }`, `next` the unpaid ones due first.
 *
 * Several components on one customer ask for it as their details open, so an answer is shared
 * for a few seconds. Null when it cannot be read.
 *
 * @param {Object} fetch The fetch service
 * @param {String} customerId
 * @returns {Promise<Object|null>}
 */
export function customerInvoiceSummary(fetch, customerId, now = Date.now()) {
    const known = summaries.get(customerId);
    if (known && now - known.at < FRESH_FOR) {
        return known.request;
    }

    const request = fetch.get(`invoices/customer/${customerId}/summary`, {}, { namespace: 'ledger/int/v1' }).catch(() => null);
    summaries.set(customerId, { at: now, request });

    return request;
}
