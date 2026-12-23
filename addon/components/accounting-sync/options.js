import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { TRIGGERS, dateString, supports } from '../../utils/accounting-sync';

const DEFAULTS = { trigger: 'on_send', start_date: null, push_payments: true, pull_payments: true, update_contacts: false };

/**
 * Settings › Accounting sync › Options: when invoices are sent, from which
 * date, and what happens to payments and contacts. The provider's own options
 * follow, drawn by the `optionsForm` component its engine registered.
 *
 * That component receives `@providerOptions` and `@onChange`, which takes
 * the whole new options object, or a key and a value. Changing
 * `@providerOptions` in place and calling `@onChange()` works too.
 */
export default class AccountingSyncOptionsComponent extends Component {
    @service accountingSync;
    @service notifications;
    @service intl;

    @tracked settings = { ...DEFAULTS, ...(this.args.connection?.settings ?? {}) };
    @tracked providerOptions = { ...(this.args.connection?.provider_options ?? {}) };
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

    get triggers() {
        return TRIGGERS.map((value) => ({ value, label: this.intl.t(`accounting-sync.trigger-${value}`) }));
    }

    get canPushPayments() {
        return supports(this.args.provider, 'push_payments');
    }

    get canPullPayments() {
        return supports(this.args.provider, 'pull_payments');
    }

    @task({ restartable: true }) *load() {
        try {
            this.accept(yield this.accountingSync.loadSettings(this.args.connection));
            this.loaded = true;
            this.isDirty = false;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *save() {
        try {
            const response = yield this.accountingSync.saveSettings(this.args.connection, { settings: this.settings, providerOptions: this.providerOptions });

            this.accept(response);
            this.isDirty = false;
            this.notifications.success(this.intl.t('accounting-sync.options-saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    accept({ settings = null, provider_options: providerOptions = null } = {}) {
        if (settings) {
            this.settings = { ...DEFAULTS, ...settings };
        }

        if (providerOptions) {
            this.providerOptions = { ...providerOptions };
        }
    }

    @action set(key, value) {
        this.settings = { ...this.settings, [key]: value };
        this.isDirty = true;
    }

    @action setTrigger(event) {
        this.set('trigger', event.target.value);
    }

    @action setStartDate(date) {
        this.set('start_date', dateString(date));
        // A day picked on the calendar fires no event in the page: tell the settings bar.
        this.startDateField?.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /** The start date's field, noted when it is focused (before a day can be picked). */
    @action rememberStartDateField(event) {
        this.startDateField = event.currentTarget;
    }

    @action changeProviderOptions(...args) {
        const [first, value] = args;

        if (typeof first === 'string') {
            this.providerOptions = { ...this.providerOptions, [first]: value };
        } else if (first && typeof first === 'object' && !(first instanceof Event)) {
            this.providerOptions = { ...first };
        } else {
            // The component wrote to the object it was given.
            this.providerOptions = { ...this.providerOptions };
        }

        this.isDirty = true;
    }
}
