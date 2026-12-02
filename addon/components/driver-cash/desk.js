import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { sinceLabel, waitedLabel, money, statusColour, limitState, firstName } from '../../utils/driver-cash';

/**
 * Payments › Cash desk (boards s236, s237): where the depot takes drivers' cash.
 *
 * The person at the desk reads their four-digit code to a driver handing cash in; the driver
 * types it on their phone and the hand-over is confirmed. They can enter what they counted
 * for a driver first: a count that differs from what the app says goes back to the driver's
 * phone. Hand-overs a driver left for the console are confirmed here, with what was counted;
 * a different count shows the difference and asks for a note before it is confirmed as
 * short or over. Drivers over the organisation's cash limit are flagged.
 *
 * The desk is Fleet-Ops' (fleet-ops/int/v1/cash-handovers/desk, desk/code, desk/count,
 * {id}/confirm, {id}/dispute); the limit is Ledger's (settings/driver-cash-settings). Each
 * confirmed hand-in is posted to the books by Ledger, see Payments › Driver cash.
 */
export default class DriverCashDeskComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;
    @service modalsManager;

    @tracked code = null;
    @tracked me = null;
    @tracked holding = [];
    @tracked waiting = [];
    @tracked recent = [];
    @tracked counts = {};
    @tracked notes = {};
    @tracked settings = {};
    @tracked loaded = false;

    constructor() {
        super(...arguments);
        this.load.perform();
        this.loadSettings.perform();
    }

    @task({ restartable: true }) *load() {
        try {
            const desk = yield this.fetch.get('cash-handovers/desk', {}, { namespace: 'fleet-ops/int/v1' });
            this.code = desk.code;
            this.me = desk.me;
            this.holding = desk.holding ?? [];
            this.waiting = desk.waiting ?? [];
            this.recent = desk.recent ?? [];
        } catch (error) {
            this.notifications.serverError(error);
        }
        this.loaded = true;
    }

    @task *loadSettings() {
        try {
            const { driverCashSettings } = yield this.fetch.get('settings/driver-cash-settings', {}, { namespace: 'ledger/int/v1' });
            this.settings = driverCashSettings ?? {};
        } catch {
            this.settings = {};
        }
    }

    get codeDigits() {
        return String(this.code?.code ?? '').split('');
    }

    get codeLabel() {
        return this.codeDigits.join(' ');
    }

    /** What each driver handed over and the depot hasn't confirmed: it stays on their total. */
    get waitingByDriver() {
        const totals = {};
        for (const handover of this.waiting) {
            const id = handover.driver?.id;
            if (id) totals[id] = (totals[id] ?? 0) + (handover.amount_expected ?? 0);
        }
        return totals;
    }

    get waitingRows() {
        return this.waiting.map((handover) => {
            const counted = this.counts[handover.id];
            const entered = counted !== undefined && counted !== null && counted !== '';
            const difference = entered ? Number(counted) - handover.amount_expected : 0;
            return {
                handover,
                subline: [
                    this.intl.t('driver-cash.orders-count', { count: handover.orders?.length ?? 0 }),
                    this.dayTime(handover.handed_at),
                    this.intl.t(`driver-cash.method-${handover.method}`),
                    this.intl.t('driver-cash.waiting-for', { duration: waitedLabel(handover.handed_at ?? handover.created_at, this.intl) }),
                ].join(' · '),
                difference,
                isShort: difference < 0,
                isOver: difference > 0,
                differenceText:
                    difference < 0
                        ? this.intl.t('driver-cash.short-by', { amount: money(-difference, handover.currency) })
                        : this.intl.t('driver-cash.over-by', { amount: money(difference, handover.currency) }),
            };
        });
    }

    get holdingRows() {
        const waiting = this.waitingByDriver;
        return this.holding.map((driver) => {
            const held = driver.held?.[0] ?? {};
            const currency = held.currency;
            const total = (held.amount ?? 0) + (waiting[driver.id] ?? 0);
            const state = limitState(this.settings, total, currency);
            const orders = driver.orders ?? [];
            const ids = orders.map((order) => order.tracking_number ?? order.id);
            const oldest = orders
                .map((order) => order.collected_at)
                .filter(Boolean)
                .sort()[0];
            let subline = ids.length > 2 ? `${ids.slice(0, 2).join(', ')}, +${ids.length - 2}` : ids.join(', ');
            if (state === 'over') {
                subline = this.intl.t('driver-cash.orders-oldest', {
                    orders: this.intl.t('driver-cash.orders-count', { count: orders.length }),
                    date: sinceLabel(oldest, this.intl),
                });
            } else if (state === 'near') {
                subline = this.intl.t('driver-cash.orders-count', { count: orders.length });
            }
            return { driver, held, currency, total, state, isOver: state === 'over', isNear: state === 'near', subline, plainIds: !state, first: firstName(driver.name) };
        });
    }

    get overLimit() {
        return this.holdingRows.filter((row) => row.isOver);
    }

    get limitAmount() {
        return this.settings?.limit ? money(this.settings.limit, this.settings.currency || this.holdingRows[0]?.currency) : null;
    }

    get overBannerLine() {
        if (this.settings?.stop_cod_offers) return this.intl.t('driver-cash.over-banner-stop');
        if (this.settings?.tell_dispatch) return this.intl.t('driver-cash.over-banner-tell');
        return this.intl.t('driver-cash.over-banner-none');
    }

    get recentRows() {
        return this.recent.map((handover) => ({
            handover,
            statusColour: statusColour(handover.status),
            when: this.dayTime(handover.confirmed_at ?? handover.handed_at),
        }));
    }

    dayTime(value) {
        if (!value) return '';
        const date = new Date(value);
        const pad = (n) => String(n).padStart(2, '0');
        const month = date.toLocaleString('en-GB', { month: 'short' });
        return `${pad(date.getDate())} ${month} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
    }

    @action setCount(key, amount) {
        this.counts = { ...this.counts, [key]: amount };
    }

    @action setNote(key, event) {
        this.notes = { ...this.notes, [key]: event.target.value };
    }

    @action countAgain(key) {
        const counts = { ...this.counts };
        delete counts[key];
        this.counts = counts;
    }

    @task *rotateCode() {
        try {
            const { code } = yield this.fetch.post('cash-handovers/desk/code', {}, { namespace: 'fleet-ops/int/v1' });
            this.code = code;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *recordCount(driver) {
        try {
            const amount = this.counts[driver.id];
            yield this.fetch.post('cash-handovers/desk/count', { driver: driver.id, amount: amount ?? null }, { namespace: 'fleet-ops/int/v1' });
            this.notifications.success(this.intl.t('driver-cash.count-recorded', { name: driver.name }));
            this.countAgain(driver.id);
            yield this.load.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *confirm(handover) {
        try {
            const counted = this.counts[handover.id];
            const payload = { amount_counted: counted === undefined || counted === null || counted === '' ? handover.amount_expected : counted };
            if (this.notes[handover.id]) payload.depot_note = this.notes[handover.id];
            yield this.fetch.post(`cash-handovers/${handover.id}/confirm`, payload, { namespace: 'fleet-ops/int/v1' });
            this.notifications.success(this.intl.t('driver-cash.confirmed', { name: handover.driver?.name ?? '' }));
            this.countAgain(handover.id);
            yield this.load.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *dispute(handover) {
        try {
            const payload = this.notes[handover.id] ? { depot_note: this.notes[handover.id] } : {};
            yield this.fetch.post(`cash-handovers/${handover.id}/dispute`, payload, { namespace: 'fleet-ops/int/v1' });
            this.notifications.info(this.intl.t('driver-cash.questioned', { name: handover.driver?.name ?? '' }));
            this.countAgain(handover.id);
            yield this.load.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** "Message Sam": a push to the driver's phone (Fleet-Ops drivers/{id}/send-notification). */
    @action message(row) {
        const name = row.driver.name;
        const options = {
            title: this.intl.t('driver-cash.message-title', { name }),
            acceptButtonText: this.intl.t('driver-cash.message-send'),
            acceptButtonIcon: 'paper-plane',
            messageLabel: this.intl.t('driver-cash.message-label'),
            message: this.intl.t('driver-cash.message-body', { amount: money(row.total, row.currency), limit: this.limitAmount }),
            setMessage: (event) => {
                options.message = event.target.value;
            },
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.fetch.post(
                        `drivers/${row.driver.id}/send-notification`,
                        { title: this.intl.t('driver-cash.message-heading'), message: options.message },
                        { namespace: 'fleet-ops/int/v1' }
                    );
                    this.notifications.success(this.intl.t('driver-cash.message-sent', { name }));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        };
        this.modalsManager.show('modals/driver-cash-message', options);
    }
}
