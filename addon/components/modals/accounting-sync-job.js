import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { LINK_COLOURS, canRetry, colourFor, resolveActions } from '../../utils/accounting-sync';

/**
 * One row of the accounting sync log, opened: what was tried and when, the
 * provider's message, the record on both sides, and what can be done about
 * it (retry, or settle a record that was changed or deleted there).
 */
export default class ModalsAccountingSyncJobComponent extends Component {
    @service intl;

    get job() {
        return this.args.options.job ?? {};
    }

    get link() {
        return this.job.link ?? null;
    }

    get record() {
        return this.job.record ?? null;
    }

    get providerLabel() {
        return this.args.options.provider?.label ?? this.intl.t('accounting-sync.accounting-system');
    }

    get attempts() {
        return this.job.logs ?? [];
    }

    get canManage() {
        return Boolean(this.args.options.canManage);
    }

    get canRetry() {
        return canRetry(this.job);
    }

    get canOpenRecord() {
        return ['invoice', 'payment'].includes(this.job.local_type) && Boolean(this.job.local_uuid ?? this.record?.id);
    }

    get linkColour() {
        return colourFor(LINK_COLOURS, this.link?.state);
    }

    get linkState() {
        return this.link?.state ? this.intl.t(`accounting-sync.link-${this.link.state}`) : null;
    }

    /** "Overwrite", "Stop syncing" or "Recreate", for a record changed or deleted there. */
    get resolutions() {
        if (!this.link?.id) {
            return [];
        }

        return resolveActions(this.link.state).map((id) => ({ id, label: this.intl.t(`accounting-sync.resolve-${id}`), type: id === 'stop' ? 'default' : 'primary' }));
    }

    @action retry(modal) {
        modal.close();
        return this.args.options.retry?.();
    }

    @action resolve(resolution, modal) {
        modal.close();
        return this.args.options.resolve?.(resolution.id);
    }

    @action openRecord(modal) {
        modal.close();
        return this.args.options.openRecord?.();
    }
}
