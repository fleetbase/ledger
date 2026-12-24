import { module, test } from 'qunit';
import { comparisonRange, formatChange, isoDay, parseDay, percentChange, presetRange, rangeLabel } from '@fleetbase/ledger-engine/utils/statement-period';

const today = new Date(2026, 11, 5);

module('Unit | Utility | statement-period (H6)', function () {
    test('days read and write as YYYY-MM-DD', function (assert) {
        assert.strictEqual(isoDay(new Date(2026, 0, 9)), '2026-01-09');
        assert.strictEqual(isoDay(parseDay('2026-07-01')), '2026-07-01');
    });

    test('presets name calendar ranges as of today', function (assert) {
        assert.deepEqual(presetRange('this-month', today), { start: '2026-12-01', end: '2026-12-31' });
        assert.deepEqual(presetRange('last-month', today), { start: '2026-11-01', end: '2026-11-30' });
        assert.deepEqual(presetRange('this-quarter', today), { start: '2026-10-01', end: '2026-12-31' });
        assert.deepEqual(presetRange('last-quarter', today), { start: '2026-07-01', end: '2026-09-30' });
        assert.deepEqual(presetRange('year-to-date', today), { start: '2026-01-01', end: '2026-12-05' });
        assert.deepEqual(presetRange('last-year', today), { start: '2025-01-01', end: '2025-12-31' });
        assert.deepEqual(presetRange('unknown', today), presetRange('this-month', today), 'anything else is this month');
    });

    test('the comparison is the period before, a year before, or none', function (assert) {
        assert.deepEqual(comparisonRange({ start: '2026-07-01', end: '2026-09-30' }), { start: '2026-04-01', end: '2026-06-30' }, 'whole months');
        assert.deepEqual(comparisonRange({ start: '2026-03-01', end: '2026-03-31' }), { start: '2026-02-01', end: '2026-02-28' }, 'a whole month, not 31 days');
        assert.deepEqual(comparisonRange({ start: '2026-01-01', end: '2026-12-05' }), { start: '2025-01-27', end: '2025-12-31' }, 'the same number of days');
        assert.deepEqual(comparisonRange({ start: '2026-07-01', end: '2026-09-30' }, 'last-year'), { start: '2025-07-01', end: '2025-09-30' });
        assert.strictEqual(comparisonRange({ start: '2026-07-01', end: '2026-09-30' }, 'none'), null);
    });

    test('change is a signed percentage, or a dash with nothing to compare', function (assert) {
        assert.strictEqual(percentChange(110, 100), 10);
        assert.strictEqual(percentChange(-50, -100), 50);
        assert.strictEqual(percentChange(0, 0), 0);
        assert.strictEqual(percentChange(5, 0), null);
        assert.strictEqual(formatChange(7.25), '+7.3%');
        assert.strictEqual(formatChange(-5), '−5.0%');
        assert.strictEqual(formatChange(0), '0.0%');
        assert.strictEqual(formatChange(null), '—');
    });

    test('labels name the months of local dates', function (assert) {
        assert.strictEqual(rangeLabel({ start: '2026-10-01', end: '2026-10-31' }), '1 – 31 Oct 2026');
        assert.strictEqual(rangeLabel({ start: '2026-07-01', end: '2026-08-31' }), '1 Jul – 31 Aug 2026');
        assert.strictEqual(rangeLabel({ start: '2025-12-01', end: '2026-01-04' }), '1 Dec 2025 – 4 Jan 2026');
    });
});
