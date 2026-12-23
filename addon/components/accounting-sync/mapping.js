import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { mappingRows, mappingsPayload, referenceOptions } from '../../utils/accounting-sync';

/**
 * Settings › Accounting sync › Mapping: which account invoice lines post to,
 * which account each payment method lands in, and which tax rate stands for
 * each tax percentage. The choices come from lists Ledger caches from the
 * provider; "Refresh" asks for them again.
 */
export default class AccountingSyncMappingComponent extends Component {
    @service accountingSync;
    @service notifications;
    @service intl;

    @tracked rows = { sales_account: [], payment_account: [], tax_rate: [] };
    @tracked accounts = [];
    @tracked taxRates = [];
    @tracked fetchedAt = null;
    @tracked loaded = false;
    /** Edited since loaded or saved: the settings bar saves it through the page's `saveSettings`. */
    @tracked isDirty = false;

    constructor() {
        super(...arguments);
        this.args.controller?.registerForm?.(this);
        this.load.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.args.controller?.unregisterForm?.(this);
    }

    get canManage() {
        return this.accountingSync.canManage;
    }

    get tables() {
        const label = this.args.provider?.label;
        const withOptions = (rows, reference, fallbackLabel) =>
            rows.map((row) => {
                const options = referenceOptions(reference, row.external_id);

                return { ...row, label: row.label ?? fallbackLabel, options, archived: options.some((option) => option.archived && option.value === row.external_id) };
            });

        return [
            {
                id: 'sales_account',
                title: this.intl.t('accounting-sync.mapping-sales'),
                help: this.intl.t('accounting-sync.mapping-sales-help', { label }),
                local: this.intl.t('accounting-sync.mapping-ledger'),
                rows: withOptions(this.rows.sales_account, this.accounts, this.intl.t('accounting-sync.mapping-sales-row')),
            },
            {
                id: 'payment_account',
                title: this.intl.t('accounting-sync.mapping-payments'),
                help: this.intl.t('accounting-sync.mapping-payments-help', { label }),
                local: this.intl.t('accounting-sync.mapping-payment-method'),
                rows: withOptions(this.rows.payment_account, this.accounts, this.intl.t('accounting-sync.mapping-payment-default')),
            },
            {
                id: 'tax_rate',
                title: this.intl.t('accounting-sync.mapping-taxes'),
                help: this.intl.t('accounting-sync.mapping-taxes-help', { label }),
                local: this.intl.t('accounting-sync.mapping-tax'),
                empty: this.intl.t('accounting-sync.mapping-no-taxes'),
                rows: withOptions(this.rows.tax_rate, this.taxRates, null),
            },
            // A table the provider does not need for this connection is left out.
        ].filter((group) => group.rows.length > 0 || group.empty);
    }

    @task({ restartable: true }) *load() {
        const { connection } = this.args;

        try {
            const [mappings, accounts, taxRates] = yield Promise.all([
                this.accountingSync.loadMappings(connection),
                this.accountingSync.loadReference(connection, 'account'),
                this.accountingSync.loadReference(connection, 'tax_rate'),
            ]);

            this.rows = mappingRows(mappings);
            this.accounts = accounts?.reference ?? [];
            this.taxRates = taxRates?.reference ?? [];
            this.fetchedAt = accounts?.fetched_at ?? taxRates?.fetched_at ?? null;
            this.loaded = true;
            this.isDirty = false;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Ask the provider for its accounts and tax rates again. */
    @task({ drop: true }) *refresh() {
        try {
            yield this.accountingSync.refreshReference(this.args.connection);
            yield this.load.perform();
            this.notifications.success(this.intl.t('accounting-sync.mapping-refreshed', { label: this.args.provider?.label }));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *save() {
        const { sales_account: sales, payment_account: payments, tax_rate: taxes } = this.rows;
        const mappings = [...mappingsPayload([...sales, ...payments], this.accounts), ...mappingsPayload(taxes, this.taxRates)];

        try {
            const response = yield this.accountingSync.saveMappings(this.args.connection, mappings);

            if (response?.mappings) {
                this.rows = mappingRows(response);
            }

            this.isDirty = false;

            this.notifications.success(this.intl.t('accounting-sync.mapping-saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action choose(row, event) {
        const externalId = event.target.value || null;
        const rows = this.rows[row.kind].map((candidate) => {
            if (candidate.local_key !== row.local_key) {
                return candidate;
            }

            return { ...candidate, external_id: externalId, missing: externalId ? null : candidate.missing };
        });

        this.rows = { ...this.rows, [row.kind]: rows };
        this.isDirty = true;
    }
}
