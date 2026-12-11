import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

export default class PaymentsWalletsIndexDetailsVirtualController extends Controller {
    @tracked view;
    @tracked resource;
    queryParams = ['view'];
}
