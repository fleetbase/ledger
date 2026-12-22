import InvoicePayment from '@fleetbase/ledger-engine/utils/invoice-payment';
import InvoiceNotice from '@fleetbase/ledger-engine/utils/invoice-notice';
import { module, test } from 'qunit';

module('Unit | Utility | invoice-payment', function () {
    test('it starts as everything that is owed, with a receipt when there is an address', function (assert) {
        const payment = new InvoicePayment({ balance: 3800, customerEmail: 'a@b.co' });
        assert.strictEqual(payment.amount, 3800);
        assert.strictEqual(payment.left, 0);
        assert.true(payment.isReady);
        assert.true(payment.emailsReceipt);

        const without = new InvoicePayment({ balance: 3800 });
        assert.false(without.canEmail);
        assert.false(without.emailsReceipt);
    });

    test('a part leaves the rest, too much or nothing cannot be recorded', function (assert) {
        const payment = new InvoicePayment({ balance: 3800 });
        payment.amount = 1000;
        assert.strictEqual(payment.left, 2800);
        assert.true(payment.isReady);

        payment.amount = 5000;
        assert.true(payment.isTooMuch);
        assert.strictEqual(payment.over, 1200);
        assert.false(payment.isReady);

        payment.amount = 0;
        assert.false(payment.isReady);
    });

    test('a notice needs an address; only a statement has a message', function (assert) {
        const receipt = new InvoiceNotice({ to: 'nobody' });
        assert.false(receipt.isBadTo, 'nothing is wrong before it is sent');
        assert.false(receipt.check());
        assert.true(receipt.isBadTo);
        receipt.to = ' a@b.co ';
        assert.true(receipt.check());
        assert.deepEqual(receipt.payload, { to: 'a@b.co' });

        const statement = new InvoiceNotice({ to: 'a@b.co', message: ' ' });
        assert.deepEqual(statement.payload, { to: 'a@b.co', message: null });
    });
});
