import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { LINK_COLOURS, colourFor, resolveActions } from '../../utils/accounting-sync';

/**
 * The accounting sync status of an invoice, at the top of its details: one
 * line per accounting system with the state, the reason, a link to the record
 * there and "Sync now". Draws nothing until a provider is connected.
 *
 * Registered by the `accounting-sync` service in the
 * `ledger:component:invoice:details:start` slot, the way another extension
 * would add a section.
 */
export default class AccountingSyncInvoiceStatusComponent extends Component {
    @service accountingSync;
    @service notifications;
    @service intl;

    constructor() {
        super(...arguments);
        this.accountingSync.requestLinks(this.invoice);
    }

    get invoice() {
        return this.args.resource ?? this.args.invoice ?? this.args.params?.resource;
    }

    get isVisible() {
        return this.accountingSync.canView && this.accountingSync.hasLinkedProvider && Boolean(this.invoice);
    }

    get canManage() {
        return this.accountingSync.canManage;
    }

    get rows() {
        return this.accountingSync.linkedProviders.map((provider) => {
            const link = this.accountingSync.linkFor(this.invoice, provider.key);

            return {
                provider,
                link,
                state: this.intl.t(link ? `accounting-sync.link-${link.state}` : 'accounting-sync.link-none'),
                colour: link ? colourFor(LINK_COLOURS, link.state) : 'gray',
                resolutions: link?.id ? resolveActions(link.state).map((id) => ({ id, label: this.intl.t(`accounting-sync.resolve-${id}`) })) : [],
            };
        });
    }

    @task({ drop: true }) *syncNow(provider) {
        yield this.accountingSync.syncNow(this.invoice, provider.key);
    }

    @task({ drop: true }) *resolve(link, resolution) {
        try {
            yield this.accountingSync.resolveLink(link, resolution.id);
            this.notifications.success(this.intl.t(`accounting-sync.resolved-${resolution.id}`));
            this.accountingSync.requestLinks(this.invoice);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action viewThere(link) {
        this.accountingSync.openExternal(link.external_url);
    }
}
