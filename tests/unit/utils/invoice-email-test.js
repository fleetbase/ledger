import InvoiceEmail, { addressesIn, isAddress } from '@fleetbase/ledger-engine/utils/invoice-email';
import { module, test } from 'qunit';

const intl = { t: (key, options = {}) => [key.split('.').pop(), ...Object.values(options)].join(' ') };
const invoice = (more) => ({
    number: 'INV-1',
    status: 'draft',
    currency: 'USD',
    balance: 1200,
    customer_uuid: 'c1',
    customerEmail: 'books@example.test',
    due_date: new Date(2099, 0, 17),
    ...more,
});
const emailOf = (more) => new InvoiceEmail(invoice(more), { intl, company: 'Acme' });

module('Unit | Utility | invoice-email', function () {
    test('addresses are read from what was typed', function (assert) {
        assert.deepEqual(addressesIn('a@x.com, b@y.com;c@z.com '), ['a@x.com', 'b@y.com', 'c@z.com']);
        assert.true(isAddress(' a@x.com '));
        assert.false(isAddress('a@x'));
        assert.false(isAddress(null));
    });

    test('a draft is sent and follows the settings for reminders until somebody chooses', function (assert) {
        const email = emailOf();
        assert.false(email.isReminder);
        assert.true(email.canRemind);
        assert.ok(email.subject.startsWith('subject INV-1 Acme'));
        assert.ok(email.message.includes('about-due'));
        assert.notOk('remind' in email.payload);
        email.hasChosenReminds = true;
        assert.false(email.payload.remind);
        assert.notOk('save_email' in email.payload);
    });

    test('one that is out gets a reminder that says whether it is late', function (assert) {
        assert.ok(emailOf({ status: 'sent' }).message.includes('reminder-due'));
        const late = emailOf({ status: 'viewed', due_date: new Date(2020, 0, 1) });
        assert.ok(late.message.includes('reminder-late'));
        assert.false(late.canRemind);
    });

    test('it goes nowhere without a whole address, except a test', function (assert) {
        const email = emailOf({ customerEmail: null });
        assert.false(email.isBadTo, 'not a mistake until somebody tries');
        assert.true(email.check({ isTest: true }));
        assert.false(email.check());
        assert.true(email.isBadTo);
        email.to = 'new@example.test';
        email.hasCc = true;
        email.cc = 'boss';
        assert.false(email.check());
        assert.true(email.isBadCc);
        email.cc = 'boss@example.test';
        assert.true(email.check());
        assert.true(email.payload.save_email, 'the customer keeps it');
        assert.deepEqual(email.payload.cc, ['boss@example.test']);
    });
});
