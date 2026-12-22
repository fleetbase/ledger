import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { next } from '@ember/runloop';
import { task } from 'ember-concurrency';
import { callbackNotice, pausedUntil } from '../../utils/accounting-sync';

/**
 * Settings › Accounting sync: the connection to an accounting system (Xero,
 * QuickBooks Online, …), what maps to what, the options and the log.
 *
 * Ledger draws every screen; a provider's engine adds its card and a few
 * optional components through the `ledger:accounting-sync` registry. This
 * controller is what those components receive as `@controller`.
 * See docs/accounting-sync.md.
 */
export default class SettingsAccountingSyncController extends Controller {
    @service accountingSync;
    @service notifications;
    @service modalsManager;
    @service hostRouter;
    @service intl;

    // What the public OAuth callback sends the browser back with.
    queryParams = ['provider', 'status', 'message'];
    @tracked provider = null;
    @tracked status = null;
    @tracked message = null;

    @tracked tab = 'connection';
    @tracked selectedKey = null;
    /** What the callback said, kept so the provider's card can show it after the query params are gone. */
    @tracked notice = null;
    @tracked loadFailed = false;
    /** The tabs opened so far. A form tab (Mapping, Options) stays drawn once opened, so its edits outlive a switch of tab. */
    @tracked visitedTabs = ['connection'];

    /** The forms drawn (Mapping, Options), which the settings bar saves and discards through `saveSettings` and `discardSettings`. */
    forms = new Set();

    get tabs() {
        return ['connection', 'mapping', 'options', 'log'].map((id) => ({
            id,
            label: this.intl.t(`accounting-sync.tab-${id}`),
            badge: id === 'mapping' ? this.missingMappings.length : 0,
        }));
    }

    get providers() {
        return this.accountingSync.providers;
    }

    get linkedProviders() {
        return this.accountingSync.linkedProviders;
    }

    /** The connected provider Mapping, Options and Log act on. */
    get selectedProvider() {
        return this.linkedProviders.find((provider) => provider.key === this.selectedKey) ?? this.linkedProviders[0] ?? null;
    }

    /** The connected providers as the provider choice's options. */
    get providerChoices() {
        return this.linkedProviders.map((provider) => ({ label: provider.label, value: provider.key }));
    }

    get mappingOpened() {
        return this.visitedTabs.includes('mapping');
    }

    get optionsOpened() {
        return this.visitedTabs.includes('options');
    }

    get connection() {
        return this.selectedProvider?.connection ?? null;
    }

    get canManage() {
        return this.accountingSync.canManage;
    }

    get isAdmin() {
        return this.accountingSync.isAdmin;
    }

    get isLoaded() {
        return this.accountingSync.isLoaded;
    }

    get needsReconnect() {
        return this.connection?.status === 'needs_reconnect';
    }

    get pausedUntil() {
        return pausedUntil(this.connection);
    }

    get missingMappings() {
        return this.accountingSync.missingFor(this.connection);
    }

    /** Where the provider sends the browser back to after its consent screen. */
    get redirectTo() {
        return this.hostRouter.urlFor('console.ledger.settings.accounting-sync');
    }

    /**
     * Called each time the page is entered: say what the OAuth callback
     * reported, once, drop its query params, and load the providers.
     */
    arrive() {
        const notice = callbackNotice({ provider: this.provider, status: this.status, message: this.message });

        if (notice) {
            this.notice = notice;
            this.tab = 'connection';
            this.selectedKey = notice.provider ?? this.selectedKey;
            this.announce(notice);
            next(() => {
                this.provider = null;
                this.status = null;
                this.message = null;
            });
        }

        this.load.perform({ force: Boolean(notice) });
    }

    announce(notice) {
        const label = this.accountingSync.labelFor(notice.provider);

        if (notice.status === 'connected') {
            this.notifications.success(this.intl.t('accounting-sync.connected-notice', { label }));
        } else if (notice.status === 'pending') {
            this.notifications.info(this.intl.t('accounting-sync.pending-notice', { label }));
        } else {
            this.notifications.error(notice.message ?? this.intl.t('accounting-sync.error-notice', { label }));
        }
    }

    @task({ restartable: true }) *load({ force = false } = {}) {
        try {
            yield this.accountingSync.loadProviders({ force });
            this.loadFailed = false;
        } catch (error) {
            this.loadFailed = true;
            this.notifications.serverError(error);
            return;
        }

        yield this.loadMissing.perform();
    }

    /** What is still unmapped for the selected connection, for the banner and the tab's count. */
    @task({ restartable: true }) *loadMissing() {
        if (!this.connection) {
            return;
        }

        try {
            yield this.accountingSync.loadMappings(this.connection);
        } catch {
            // The Mapping tab reports its own errors.
        }
    }

    @action reload() {
        return this.load.perform({ force: true });
    }

    @action selectTab(tab) {
        this.tab = tab?.id ?? tab;

        if (!this.visitedTabs.includes(this.tab)) {
            this.visitedTabs = [...this.visitedTabs, this.tab];
        }
    }

    /** A form tab says it is drawn (`@controller.registerForm(this)`), so the settings bar can save it. */
    registerForm(form) {
        this.forms.add(form);
    }

    unregisterForm(form) {
        this.forms.delete(form);
    }

    get editedForms() {
        return [...this.forms].filter((form) => form.isDirty);
    }

    /**
     * The settings bar's Save (and ⌘S): save every form with edits. A form reports its
     * own errors through the notifications service, which keeps the changes in the bar.
     */
    @task({ drop: true }) *saveSettings() {
        for (const form of this.editedForms) {
            yield form.save.perform();
        }
    }

    /** The settings bar's Discard: read the edited forms' saved values again. */
    @task({ drop: true }) *discardSettings() {
        yield Promise.all(this.editedForms.map((form) => form.load.perform()));
    }

    @action selectProvider(provider) {
        this.selectedKey = provider.key;
        this.loadMissing.perform();
    }

    @action selectProviderKey(key) {
        const provider = this.linkedProviders.find((candidate) => candidate.key === key);

        if (provider) {
            this.selectProvider(provider);
        }
    }

    /** Connect or reconnect: ask for the consent address and go there. */
    @task({ drop: true }) *connect(provider) {
        try {
            const url = yield this.accountingSync.connect(provider, this.redirectTo);

            if (url) {
                this.accountingSync.leaveFor(url);
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *selectTenant(provider, tenantId) {
        try {
            yield this.accountingSync.selectTenant(provider.connection, tenantId);
            this.notice = null;
            this.selectedKey = provider.key;
            this.notifications.success(this.intl.t('accounting-sync.connected-notice', { label: provider.label }));
            yield this.loadMissing.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *pause(provider) {
        try {
            yield this.accountingSync.pause(provider.connection);
            this.notifications.success(this.intl.t('accounting-sync.paused-notice', { label: provider.label }));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *resume(provider) {
        try {
            yield this.accountingSync.resume(provider.connection);
            this.notifications.success(this.intl.t('accounting-sync.resumed-notice', { label: provider.label }));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Forget the organisation a disconnected provider was linked to (its links,
     * mappings and cached lists), so a different one can be connected.
     */
    @action reset(provider) {
        this.modalsManager.confirm({
            title: this.intl.t('accounting-sync.reset-title', { label: provider.label }),
            body: this.intl.t('accounting-sync.reset-body', { label: provider.label, organisation: provider.connection?.external_name ?? provider.label }),
            acceptButtonText: this.intl.t('accounting-sync.reset'),
            acceptButtonScheme: 'danger',
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await this.accountingSync.disconnect(provider.connection, { reset: true });
                    this.notifications.success(this.intl.t('accounting-sync.reset-notice', { label: provider.label }));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /** An instance administrator enters the provider's own app credentials. */
    @task({ drop: true }) *editCredentials(provider) {
        try {
            const { fields = [], values = {}, source = 'none' } = yield this.accountingSync.loadAppCredentials(provider);
            const entered = { ...values };

            this.modalsManager.show('modals/accounting-sync-credentials', {
                title: this.intl.t('accounting-sync.credentials-title', { label: provider.label }),
                acceptButtonText: this.intl.t('accounting-sync.save'),
                acceptButtonIcon: 'save',
                help: this.intl.t('accounting-sync.credentials-help', { label: provider.label }),
                note: source === 'env' ? this.intl.t('accounting-sync.credentials-env', { label: provider.label }) : null,
                fields: fields.map((field) => ({ ...field, value: values[field.key] ?? '' })),
                setValue: (key, event) => {
                    entered[key] = event.target.value;
                },
                confirm: async (modal) => {
                    modal.startLoading();

                    try {
                        await this.accountingSync.saveAppCredentials(provider, entered);
                        this.notifications.success(this.intl.t('accounting-sync.credentials-saved', { label: provider.label }));
                        modal.done();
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

    @action disconnect(provider) {
        this.modalsManager.confirm({
            title: this.intl.t('accounting-sync.disconnect-title', { label: provider.label }),
            body: this.intl.t('accounting-sync.disconnect-body', { label: provider.label }),
            acceptButtonText: this.intl.t('accounting-sync.disconnect'),
            acceptButtonScheme: 'danger',
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await this.accountingSync.disconnect(provider.connection);
                    this.notifications.success(this.intl.t('accounting-sync.disconnected-notice', { label: provider.label }));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }
}
