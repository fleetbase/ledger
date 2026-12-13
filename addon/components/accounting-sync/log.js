import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { IN_PROGRESS, JOB_COLOURS, JOB_STATES, RECORD_TYPES, canRetry, colourFor, dateString, pageInfo, stateFilter } from '../../utils/accounting-sync';

const COUNTED_STATES = ['failed', 'blocked', 'held', IN_PROGRESS];

/**
 * Settings › Accounting sync › Log: everything queued for a connection, with
 * its state and the provider's message. A row opens its attempts; a failed or
 * blocked one can be sent again, one at a time or all together, and invoices
 * since a date can be queued in one go.
 */
export default class AccountingSyncLogComponent extends Component {
    @service accountingSync;
    @service notifications;
    @service modalsManager;
    @service hostRouter;
    @service intl;

    @tracked jobs = [];
    @tracked meta = {};
    @tracked counts = {};
    @tracked loaded = false;

    @tracked state = '';
    @tracked localType = '';
    @tracked from = null;
    @tracked to = null;
    @tracked page = 1;

    /** The date "Sync invoices since" starts from. */
    @tracked since = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get canManage() {
        return this.accountingSync.canManage;
    }

    get states() {
        return [IN_PROGRESS, ...JOB_STATES].map((value) => ({ value, label: this.stateLabel(value) }));
    }

    get recordTypes() {
        return RECORD_TYPES.map((value) => ({ value, label: this.typeLabel(value) }));
    }

    get tiles() {
        // `counts.queued` is everything on its way: queued, waiting on the provider, or being sent.
        return COUNTED_STATES.map((state) => ({ state, label: this.stateLabel(state), count: this.counts?.[state === IN_PROGRESS ? 'queued' : state] ?? 0, active: this.state === state }));
    }

    get hasFailed() {
        return (this.counts?.failed ?? 0) > 0;
    }

    get hasFilters() {
        return Boolean(this.state || this.localType || this.from || this.to);
    }

    get paging() {
        return pageInfo(this.meta);
    }

    get rows() {
        return this.jobs.map((job) => ({
            job,
            record: job.record?.label ?? this.typeLabel(job.local_type),
            action: this.actionLabel(job.action),
            state: this.stateLabel(job.state),
            colour: colourFor(JOB_COLOURS, job.state),
            when: job.finished_at ?? job.started_at ?? job.created_at,
            canRetry: canRetry(job),
        }));
    }

    stateLabel(state) {
        return this.translated(`accounting-sync.job-${state}`, state);
    }

    typeLabel(type) {
        return this.translated(`accounting-sync.record-${type}`, type);
    }

    actionLabel(name) {
        return this.translated(`accounting-sync.action-${name}`, name);
    }

    /** A translation, or the raw value for something a newer API added. */
    translated(key, fallback) {
        if (this.intl.exists(key)) {
            return this.intl.t(key);
        }

        return fallback ?? '';
    }

    @task({ restartable: true }) *load() {
        try {
            const response = yield this.accountingSync.loadJobs(this.args.connection, {
                state: stateFilter(this.state),
                localType: this.localType,
                from: this.from,
                to: this.to,
                page: this.page,
            });

            this.jobs = response?.jobs ?? [];
            this.meta = response?.meta ?? {};
            this.counts = response?.counts ?? {};
            this.loaded = true;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    reload(page = 1) {
        this.page = page;
        return this.load.perform();
    }

    @action refresh() {
        return this.reload(this.page);
    }

    @action setState(event) {
        this.state = event.target.value;
        this.reload();
    }

    @action showState(state) {
        this.state = this.state === state ? '' : state;
        this.reload();
    }

    @action setLocalType(event) {
        this.localType = event.target.value;
        this.reload();
    }

    @action setFrom(date) {
        this.from = dateString(date);
        this.reload();
    }

    @action setTo(date) {
        this.to = dateString(date);
        this.reload();
    }

    @action clearFilters() {
        this.state = '';
        this.localType = '';
        this.from = null;
        this.to = null;
        this.reload();
    }

    @action previousPage() {
        if (this.paging.hasPrevious) {
            this.reload(this.paging.page - 1);
        }
    }

    @action nextPage() {
        if (this.paging.hasNext) {
            this.reload(this.paging.page + 1);
        }
    }

    @action setSince(date) {
        this.since = dateString(date);
    }

    /** Open a row: its attempts, the provider's message and what can be done about it. */
    @task({ drop: true }) *open(row) {
        try {
            const job = yield this.accountingSync.loadJob(row.job.id);

            this.modalsManager.show('modals/accounting-sync-job', {
                title: this.intl.t('accounting-sync.job-title', { record: job.record?.label ?? row.record }),
                hideAcceptButton: true,
                declineButtonText: this.intl.t('accounting-sync.close'),
                declineButtonIcon: 'check',
                job,
                provider: this.args.provider,
                canManage: this.canManage,
                labels: { state: this.stateLabel(job.state), action: this.actionLabel(job.action), colour: colourFor(JOB_COLOURS, job.state) },
                retry: () => this.retry.perform(job),
                resolve: (resolution) => this.resolve.perform(job, resolution),
                openRecord: () => this.openRecord(job),
            });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *retry(job) {
        try {
            yield this.accountingSync.retryJob(job);
            this.notifications.success(this.intl.t('accounting-sync.retry-queued'));
            yield this.reload(this.page);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *retryFailed() {
        try {
            const { queued = 0 } = yield this.accountingSync.retryFailed(this.args.connection);

            this.notifications.success(this.intl.t('accounting-sync.retry-all-queued', { count: queued }));
            yield this.reload();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Settle a record that was changed or deleted in the accounting system. */
    @task({ drop: true }) *resolve(job, resolution) {
        try {
            yield this.accountingSync.resolveLink(job.link, resolution);
            this.notifications.success(this.intl.t(`accounting-sync.resolved-${resolution}`));
            yield this.reload(this.page);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** "Sync invoices since": count them, ask, then queue them. */
    @task({ drop: true }) *backfill() {
        const { connection, provider } = this.args;
        const since = this.since;

        if (!since) {
            return;
        }

        try {
            const count = yield this.accountingSync.backfillCount(connection, since);

            if (!count) {
                this.notifications.info(this.intl.t('accounting-sync.backfill-none', { since }));
                return;
            }

            this.modalsManager.confirm({
                title: this.intl.t('accounting-sync.backfill-title', { label: provider?.label }),
                body: this.intl.t('accounting-sync.backfill-body', { count, since, label: provider?.label }),
                acceptButtonText: this.intl.t('accounting-sync.backfill-confirm', { count }),
                confirm: async (modal) => {
                    modal.startLoading();

                    try {
                        const { queued = count } = await this.accountingSync.backfill(connection, since);

                        this.notifications.success(this.intl.t('accounting-sync.backfill-queued', { count: queued }));
                        modal.done();
                        this.reload();
                    } catch (error) {
                        this.notifications.serverError(error);
                        modal.stopLoading();
                    }
                },
            });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Open the Ledger record a job is about, by the id its details route loads it with. */
    openRecord(job) {
        const route = { invoice: 'console.ledger.billing.invoices.index.details', payment: 'console.ledger.payments.transactions.index.details' }[job?.local_type];
        const id = job?.local_uuid ?? job?.record?.id;

        if (route && id) {
            return this.hostRouter.transitionTo(route, id);
        }
    }
}
