import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { registeredTabs } from '../../../../utils/extension-registry';

export default class AccountingJournalIndexDetailsController extends Controller {
    @service('universe/menu-service') menuService;
    @service notifications;
    @service modalsManager;
    @service hostRouter;
    @service events;

    @tracked overlay = null;

    get tabs() {
        return [
            { label: 'Overview', route: 'accounting.journal.index.details.index' },
            ...registeredTabs(this.menuService, 'ledger:component:journal:details', 'accounting.journal.index.details.virtual'),
        ];
    }

    get actionButtons() {
        const entry = this.model;
        if (entry?.is_system_entry) return [];
        return [
            {
                id: 'delete-entry',
                label: 'Delete',
                icon: 'trash',
                type: 'danger',
                helpText: 'Permanently delete this journal entry. System entries cannot be deleted.',
                onClick: this.deleteEntry,
            },
        ];
    }

    @action async deleteEntry() {
        const entry = this.model;
        this.modalsManager.confirm({
            title: 'Delete Journal Entry?',
            body: 'This action cannot be undone.',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await entry.destroyRecord();
                    this.events.trackResourceDeleted(entry);
                    this.notifications.success('Journal entry deleted.');
                    this.hostRouter.transitionTo('accounting.journal.index');
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }
}
