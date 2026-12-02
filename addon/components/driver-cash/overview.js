import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { sinceLabel, whenLabel, money, statusColour } from '../../utils/driver-cash';

/**
 * Payments › Driver cash (board s234): the cash on delivery drivers hold and the hand-ins at
 * the depot, for finance. Each confirmed hand-in is a journal entry (Cash in transit against
 * Cash held by drivers, a difference to Cash over and short), linked from its row. The desk
 * itself is Payments › Cash desk.
 *
 * Data: GET ledger/int/v1/driver-cash?period=… (Ledger reads Fleet-Ops' hand-overs).
 */
export default class DriverCashOverviewComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;
    @service hostRouter;

    @tracked data = null;
    @tracked period = 'week';

    periods = ['today', 'week', 'last_week', 'month'];

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task({ restartable: true }) *load() {
        try {
            this.data = yield this.fetch.get('driver-cash', { period: this.period }, { namespace: 'ledger/int/v1' });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action openDesk() {
        return this.hostRouter.transitionTo('console.ledger.payments.cash-desk');
    }

    @action setPeriod(event) {
        this.period = event.target.value;
        this.load.perform();
    }

    get loaded() {
        return this.data !== null;
    }

    get available() {
        return this.data?.available !== false;
    }

    get currency() {
        return this.data?.currency;
    }

    get figures() {
        return this.data?.figures ?? null;
    }

    get settings() {
        return this.data?.settings ?? {};
    }

    get limitText() {
        const { limit, currency } = this.settings;
        return limit ? this.intl.t('driver-cash.limit-per-driver', { amount: money(limit, currency || this.currency) }) : null;
    }

    get drivers() {
        return (this.data?.drivers ?? []).map((driver) => ({
            ...driver,
            sinceText: sinceLabel(driver.since, this.intl),
            isOver: driver.limit_state === 'over',
            isNear: driver.limit_state === 'near',
        }));
    }

    get handins() {
        return (this.data?.handins ?? []).map((handin) => {
            const difference = handin.difference ?? 0;
            let statusText = this.intl.t(`driver-cash.status-${handin.status}`);
            if (handin.status === 'short' && difference) {
                statusText = this.intl.t('driver-cash.status-short-amount', { amount: money(difference, handin.currency).replace('-', '−') });
            } else if (handin.status === 'over' && difference) {
                statusText = this.intl.t('driver-cash.status-over-amount', { amount: `+${money(difference, handin.currency)}` });
            }
            return {
                ...handin,
                whenText: whenLabel(handin.confirmed_at ?? handin.handed_at, this.intl),
                statusText,
                statusColour: statusColour(handin.status),
                isHeld: handin.status === 'disputed',
            };
        });
    }

    /** "31 hand-ins", and what they recognised: revenue, and invoices they settled. */
    get handedInSub() {
        const handedIn = this.figures?.handed_in;
        if (!handedIn) {
            return null;
        }
        const parts = [this.intl.t('driver-cash.handed-in-sub', { count: handedIn.count })];
        if (handedIn.revenue) {
            parts.push(this.intl.t('driver-cash.handed-in-revenue', { amount: money(handedIn.revenue, this.currency) }));
        }
        if (handedIn.invoiced) {
            parts.push(this.intl.t('driver-cash.handed-in-invoiced', { amount: money(handedIn.invoiced, this.currency) }));
        }
        return parts.join(' · ');
    }

    get differenceAmount() {
        const amount = this.figures?.differences?.amount ?? 0;
        return money(amount, this.currency).replace('-', '−');
    }

    get differenceIsNegative() {
        return (this.figures?.differences?.amount ?? 0) < 0;
    }

    /** The hand-ins of the period, as a CSV file. */
    @action export() {
        const t = (key) => this.intl.t(`driver-cash.${key}`);
        const rows = [[t('when'), t('driver'), t('app-says'), t('counted'), t('status'), t('entry')]];
        for (const handin of this.handins) {
            rows.push([
                handin.confirmed_at ?? handin.handed_at ?? '',
                handin.driver?.name ?? '',
                money(handin.amount_expected, handin.currency),
                handin.amount_counted === null ? '' : money(handin.amount_counted, handin.currency),
                handin.statusText,
                handin.isHeld ? t('held') : (handin.journal?.number ?? ''),
            ]);
        }
        const csv = rows.map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(',')).join('\n');
        const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = `${t('csv-name')}-${this.period}.csv`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    }
}
