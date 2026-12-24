import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/** What is wrong with an invoice: each choice (`@options.choices`) opens what puts it right. */
export default class ModalsCorrectInvoiceComponent extends Component {
    @service modalsManager;

    @action async choose(choice) {
        await this.modalsManager.done();
        choice.run();
    }
}
