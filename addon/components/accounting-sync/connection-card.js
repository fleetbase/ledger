import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { CONNECTION_COLOURS, colourFor, connectionState, isLinked, pausedUntil, personName } from '../../utils/accounting-sync';

/**
 * One accounting provider on Settings › Accounting sync › Connection: its
 * name and status, and whatever the status calls for (connect, choose an
 * organisation, reconnect, pause, disconnect).
 *
 * A provider's engine can replace the connect button and the organisation
 * list with its own components; each receives `@connection`, `@provider` and
 * `@controller`, plus `@onConnect` or `@onSelect`. See docs/accounting-sync.md.
 */
export default class AccountingSyncConnectionCardComponent extends Component {
    @service intl;

    get connection() {
        return this.args.provider?.connection ?? null;
    }

    get state() {
        return connectionState(this.args.provider);
    }

    get stateLabel() {
        return this.intl.t(`accounting-sync.state-${this.state}`);
    }

    get stateColour() {
        return colourFor(CONNECTION_COLOURS, this.state);
    }

    get notConfigured() {
        return this.state === 'not_configured';
    }

    get isPending() {
        return this.state === 'pending';
    }

    get isLinked() {
        return isLinked(this.connection);
    }

    get isPaused() {
        return this.connection?.status === 'paused';
    }

    get needsReconnect() {
        return this.connection?.status === 'needs_reconnect';
    }

    get pausedUntil() {
        return pausedUntil(this.connection);
    }

    get tenants() {
        return this.connection?.pending_tenants ?? [];
    }

    get connectedBy() {
        return personName(this.connection?.connected_by);
    }

    get canManage() {
        return Boolean(this.args.controller?.canManage);
    }

    /** An instance administrator can enter the provider's app credentials, when it takes any here. */
    get canEditCredentials() {
        return Boolean(this.args.controller?.isAdmin) && (this.args.provider?.credential_fields ?? []).length > 0;
    }

    /** The organisation a disconnected provider is still linked to: only that one can be reconnected, until a reset. */
    get keptOrganisation() {
        if (this.connection?.status !== 'disconnected') {
            return null;
        }

        return this.connection.external_name ?? null;
    }

    /** What the OAuth callback said went wrong for this provider, if it did. */
    get failure() {
        const notice = this.args.notice;

        return notice?.status === 'error' && notice.provider === this.args.provider?.key ? notice : null;
    }

    @action connect() {
        return this.args.controller.connect.perform(this.args.provider);
    }

    @action selectTenant(tenantId) {
        return this.args.controller.selectTenant.perform(this.args.provider, tenantId);
    }

    @action pause() {
        return this.args.controller.pause.perform(this.args.provider);
    }

    @action resume() {
        return this.args.controller.resume.perform(this.args.provider);
    }

    @action disconnect() {
        return this.args.controller.disconnect(this.args.provider);
    }

    @action reset() {
        return this.args.controller.reset(this.args.provider);
    }

    @action editCredentials() {
        return this.args.controller.editCredentials.perform(this.args.provider);
    }
}
