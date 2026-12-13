import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { LINK_COLOURS, colourFor } from '../../../utils/accounting-sync';

/**
 * The "Sync" column of the invoice list: one badge per accounting system the
 * invoice was sent to, with the reason as its tooltip. The rows of a page ask
 * for their status together, in one request.
 */
export default class TableCellAccountingSyncStatusComponent extends Component {
    @service accountingSync;
    @service intl;

    constructor() {
        super(...arguments);
        // A row drawn again (another page, a refresh) reads its status again.
        this.accountingSync.requestLinks(this.args.row);
    }

    get badges() {
        const several = this.accountingSync.linkedProviders.length > 1;

        return this.accountingSync.linksFor(this.args.row).map((link) => {
            const state = this.intl.t(`accounting-sync.link-${link.state}`);

            return {
                provider: link.provider,
                text: several ? `${this.accountingSync.labelFor(link.provider)}: ${state}` : state,
                colour: colourFor(LINK_COLOURS, link.state),
                reason: link.state_reason,
            };
        });
    }
}
