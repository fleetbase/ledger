import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

export default class SettingsPaymentController extends Controller {
    @service fetch;
    @service notifications;
    @service store;

    // ── Tracked settings fields ───────────────────────────────────────────────
    @tracked default_gateway_uuid = null;
    @tracked default_gateway = null;
    @tracked allow_partial_payments = false;
    @tracked auto_apply_wallet_credit = false;
    @tracked send_payment_receipt = true;

    // ── Driver cash (ledger.driver-cash-settings) ─────────────────────────────
    @tracked cash_limit = null;
    @tracked cash_limit_currency = null;
    @tracked cash_tell_dispatch = false;
    @tracked cash_stop_cod_offers = false;
    @tracked cashLoaded = false;
    driverCashSettings = {};

    // ── Gateway list for the selector ─────────────────────────────────────────
    @tracked availableGateways = [];

    constructor() {
        super(...arguments);
        this.loadGateways.perform();
        this.getSettings.perform();
        this.getDriverCashSettings.perform();
    }

    /** The page draws its skeleton while either half of the settings loads. */
    get isLoading() {
        return this.getSettings.isRunning || this.getDriverCashSettings.isRunning;
    }

    // ── Tasks ─────────────────────────────────────────────────────────────────

    @task *loadGateways() {
        try {
            const gateways = yield this.store.query('ledger-gateway', {
                status: 'active',
                limit: 100,
                sort: 'name',
            });
            this.availableGateways = gateways.toArray();
        } catch {
            // Non-fatal: gateway list just won't populate
            this.availableGateways = [];
        }
    }

    @task *getSettings() {
        try {
            const { paymentSettings } = yield this.fetch.get('settings/payment-settings', {}, { namespace: 'ledger/int/v1' });
            if (paymentSettings) {
                this.default_gateway_uuid = paymentSettings.default_gateway_uuid ?? null;
                this.default_gateway = paymentSettings.default_gateway ?? null;
                this.allow_partial_payments = paymentSettings.allow_partial_payments ?? false;
                this.auto_apply_wallet_credit = paymentSettings.auto_apply_wallet_credit ?? false;
                this.send_payment_receipt = paymentSettings.send_payment_receipt ?? true;
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *getDriverCashSettings() {
        try {
            const { driverCashSettings } = yield this.fetch.get('settings/driver-cash-settings', {}, { namespace: 'ledger/int/v1' });
            this.driverCashSettings = driverCashSettings ?? {};
            this.cash_limit = this.driverCashSettings.limit ?? null;
            this.cash_limit_currency = this.driverCashSettings.currency ?? null;
            this.cash_tell_dispatch = this.driverCashSettings.tell_dispatch ?? false;
            this.cash_stop_cod_offers = this.driverCashSettings.stop_cod_offers ?? false;
        } catch (error) {
            this.notifications.serverError(error);
        }
        // The money field reads its value once, so it is drawn after the value is known.
        this.cashLoaded = true;
    }

    /**
     * The settings bar's Discard: reload both halves of the saved settings. The money
     * field reads its value once, so it is drawn again with the saved one.
     */
    @task *discardSettings() {
        this.cashLoaded = false;
        yield Promise.all([this.getSettings.perform(), this.getDriverCashSettings.perform()]);
    }

    /** The settings bar's Save (and ⌘S). An error keeps the changes in the bar. */
    @task *saveSettings() {
        try {
            yield this.fetch.post(
                'settings/payment-settings',
                {
                    paymentSettings: {
                        default_gateway_uuid: this.default_gateway_uuid,
                        allow_partial_payments: this.allow_partial_payments,
                        auto_apply_wallet_credit: this.auto_apply_wallet_credit,
                        send_payment_receipt: this.send_payment_receipt,
                    },
                },
                { namespace: 'ledger/int/v1' }
            );
            yield this.fetch.post(
                'settings/driver-cash-settings',
                {
                    driverCashSettings: {
                        limit: this.cash_limit ? Number(this.cash_limit) : null,
                        currency: this.cash_limit_currency,
                        tell_dispatch: this.cash_tell_dispatch,
                        stop_cod_offers: this.cash_stop_cod_offers,
                    },
                },
                { namespace: 'ledger/int/v1' }
            );
            this.notifications.success('Payment settings saved.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    // ── Actions ───────────────────────────────────────────────────────────────

    @action onSelectDefaultGateway(gateway) {
        if (gateway) {
            // Prefer uuid (internal), fall back to public_id or Ember Data id
            this.default_gateway_uuid = gateway.uuid || gateway.public_id || gateway.id;
            this.default_gateway = gateway;
        } else {
            this.default_gateway_uuid = null;
            this.default_gateway = null;
        }
    }

    // ── Computed helpers ──────────────────────────────────────────────────────

    get selectedGateway() {
        if (!this.default_gateway_uuid) return null;
        return this.availableGateways.find((g) => g.uuid === this.default_gateway_uuid || g.public_id === this.default_gateway_uuid || g.id === this.default_gateway_uuid) ?? null;
    }
}
