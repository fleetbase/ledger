/**
 * accounting-sync
 *
 * Adds the accounting sync status column and the "Sync now" / "View in …"
 * actions to the invoice list and details, through the `ledger:invoice:table`
 * and `ledger:invoice:details` registries. They only show once an accounting
 * provider is connected; see the `accounting-sync` service.
 */
export function initialize(engineInstance) {
    try {
        engineInstance.lookup('service:accounting-sync')?.registerInvoiceViews();
    } catch (error) {
        // The sync status is extra: Ledger must still start without it.
        // eslint-disable-next-line no-console
        console.warn('[ledger] Accounting sync could not be set up on the invoice views.', error);
    }
}

export default { initialize };
