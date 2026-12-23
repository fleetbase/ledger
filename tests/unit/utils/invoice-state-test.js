import { module, test } from 'qunit';
import {
    canCorrect,
    canEdit,
    canRecordPayment,
    canSend,
    canVoid,
    daysLate,
    dueLine,
    hasPayments,
    invoiceSteps,
    methodLabel,
    shownStatus,
    statusPill,
    taxLabel,
} from '@fleetbase/ledger-engine/utils/invoice-state';

const now = new Date(2026, 11, 21, 12);
const invoice = (overrides = {}) => ({ status: 'sent', total_amount: 1000, balance: 1000, amount_paid: 0, due_date: new Date(2027, 0, 17), ...overrides });

module('Unit | Utility | invoice-state', function () {
    test('a sent invoice past its due date reads Overdue; a draft or a paid one does not', function (assert) {
        const late = { due_date: new Date(2026, 11, 5) };
        assert.strictEqual(shownStatus(invoice(late), now), 'overdue');
        assert.strictEqual(daysLate(invoice(late), now), 16);
        assert.deepEqual(dueLine(invoice(late), now), { text: '5 Dec, 16 days late', isLate: true });
        assert.deepEqual(statusPill(invoice(late), now), { status: 'overdue', label: 'Overdue', tone: 'critical' });

        assert.strictEqual(shownStatus(invoice({ ...late, status: 'draft' }), now), 'draft');
        assert.strictEqual(daysLate(invoice({ ...late, status: 'paid' }), now), 0);
        assert.deepEqual(dueLine(invoice(), now), { text: '17 Jan 2027', isLate: false });
        assert.deepEqual(dueLine(invoice({ due_date: null }), now), { text: null, isLate: false });
    });

    test('an invoice can be changed or voided until money or a credit arrives, then it is corrected', function (assert) {
        for (const status of ['draft', 'sent', 'viewed', 'overdue']) {
            assert.true(canEdit(invoice({ status })), `edit ${status}`);
            assert.true(canVoid(invoice({ status })), `void ${status}`);
        }
        const partPaid = invoice({ status: 'partial', amount_paid: 400, balance: 600 });
        const credited = invoice({ balance: 700 });
        for (const settled of [partPaid, credited]) {
            assert.true(hasPayments(settled));
            assert.false(canEdit(settled));
            assert.false(canVoid(settled));
            assert.true(canCorrect(settled));
        }
        assert.false(canEdit(invoice({ status: 'void' })));
        assert.false(canCorrect(invoice({ status: 'draft' })), 'a draft is just edited');
        assert.false(canCorrect(invoice({ status: 'void' })));
        assert.true(canSend(invoice({ status: 'draft' })));
        assert.true(canRecordPayment(invoice()));
        assert.false(canRecordPayment(invoice({ balance: 0 })));
    });

    test('the steps say how far it has come', function (assert) {
        const states = (value) => invoiceSteps(value, { now }).map((step) => step.state);

        assert.deepEqual(states(invoice({ status: 'draft' })), ['now', 'next', 'next', 'next']);
        assert.deepEqual(states(invoice()), ['done', 'now', 'next', 'next']);
        assert.deepEqual(states(invoice({ status: 'viewed' })), ['done', 'done', 'now', 'next']);
        assert.deepEqual(states(invoice({ due_date: new Date(2026, 11, 5) })), ['done', 'done', 'next', 'late']);
        assert.deepEqual(states(invoice({ status: 'void' })), ['done', 'next', 'next', 'next']);
        assert.strictEqual(invoiceSteps(invoice({ status: 'partial', amount_paid: 400 }), { now, money: (cents) => `$${cents}` }).at(-1).note, '$400 so far');
        assert.strictEqual(invoiceSteps(invoice({ status: 'refunded' }), { now }).at(-1).label, 'Refunded');
    });

    test('labels', function (assert) {
        assert.strictEqual(taxLabel([{ tax_rate: 9 }, { tax_rate: '9' }, { tax_rate: 0 }]), 'Tax 9%');
        assert.strictEqual(taxLabel([{ tax_rate: 9 }, { tax_rate: 7 }]), 'Tax');
        assert.strictEqual(methodLabel('bank_transfer'), 'Bank transfer');
        assert.strictEqual(methodLabel(null), null);
    });
});
