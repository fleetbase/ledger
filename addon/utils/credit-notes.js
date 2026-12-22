/** What a credit of `quantity` units takes of an invoice line that can still be credited, as the server works it out. */
export function creditOfLine(line, quantity) {
    const units = Math.max(0, Math.min(Number(quantity) || 0, line.remaining_quantity));
    if (!units) {
        return { units: 0, amount: 0, tax: 0 };
    }
    if (units === line.remaining_quantity) {
        return { units, amount: line.remaining_amount, tax: line.remaining_tax };
    }
    const share = units / Math.max(1, line.quantity);
    return { units, amount: Math.round(line.amount * share), tax: Math.round(line.tax_amount * share) };
}

/** What a credit note for these choices comes to, and where it goes: off the balance first, then back to the customer. */
export function creditFigures(creditable, quantities = {}, other = 0, isRefunding = true) {
    const lines = (creditable?.lines ?? []).map((line) => creditOfLine(line, quantities[line.uuid]));
    const total = lines.reduce((sum, line) => sum + line.amount + line.tax, 0) + Math.max(0, Number(other) || 0);
    const applied = Math.min(total, creditable?.outstanding ?? 0);
    const refund = isRefunding ? Math.min(total - applied, creditable?.refundable ?? 0) : 0;
    return { total, applied, refund, kept: total - applied - refund, over: Math.max(0, total - (creditable?.remaining ?? 0)) };
}

/**
 * Opens the form that issues a credit note against an invoice. `services` are the caller's `fetch`,
 * `modalsManager`, `notifications` and `intl`; `onDone(creditNote)` runs after one was issued.
 */
export async function issueCreditNote({ fetch, modalsManager, notifications, intl }, invoice, onDone) {
    let found;
    try {
        found = await fetch.get(`invoices/${invoice.id}/credit-notes`, {}, { namespace: 'ledger/int/v1' });
    } catch (error) {
        notifications.serverError(error);
        return;
    }
    const creditable = found?.creditable;
    if (!creditable || creditable.refusal || found.can_issue !== true) {
        notifications.warning(creditable?.refusal ?? (typeof found?.can_issue === 'string' ? found.can_issue : intl.t('credit-note.not-available')));
        return;
    }

    const options = {
        title: intl.t('credit-note.issue-for', { number: invoice.number }),
        acceptButtonText: intl.t('credit-note.issue'),
        acceptButtonIcon: 'file-circle-minus',
        invoice,
        creditable,
        quantities: {},
        other: 0,
        otherDescription: '',
        reason: '',
        isRefunding: true,
        // It closes itself once it is issued: what was chosen stays when it was not
        keepOpen: true,
        confirm: async (modal) => {
            const figures = creditFigures(creditable, options.quantities, options.other, options.isRefunding);
            if (figures.total <= 0) {
                notifications.warning(intl.t('credit-note.nothing-chosen'));
                return;
            }
            if (figures.over > 0) {
                notifications.warning(intl.t('credit-note.too-much'));
                return;
            }
            const lines = creditable.lines
                .filter((line) => Number(options.quantities[line.uuid]) > 0)
                .map((line) => ({ invoice_item_uuid: line.uuid, quantity: Number(options.quantities[line.uuid]) }));
            if (Number(options.other) > 0) {
                lines.push({ description: options.otherDescription || intl.t('credit-note.other-credit'), amount: Number(options.other), quantity: 1 });
            }
            modal.startLoading();
            try {
                const response = await fetch.post(
                    `invoices/${invoice.id}/credit-notes`,
                    { lines, reason: options.reason || null, refund: options.isRefunding },
                    { namespace: 'ledger/int/v1' }
                );
                const note = response.credit_note;
                if (note?.refund_status === 'failed') {
                    notifications.warning(intl.t('credit-note.issued-refund-failed', { number: note.number }));
                } else {
                    notifications.success(intl.t('credit-note.issued', { number: note?.number }));
                }
                modal.done();
                await onDone?.(note);
            } catch (error) {
                notifications.serverError(error);
                modal.stopLoading();
            }
        },
    };

    modalsManager.show('modals/issue-credit-note', options);
}
