import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

export default class PaymentsTransactionsIndexDetailsVirtualController extends Controller {
    @tracked view;
    @tracked resource;
    queryParams = ['view'];
}
