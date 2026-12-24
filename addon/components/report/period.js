import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { PRESETS, AS_OF_PRESETS, presetRange, asOfDay, rangeLabel, dayLabel } from '../../utils/statement-period';

export const PRESET_LABELS = {
    'this-month': 'This month',
    'last-month': 'Last month',
    'this-quarter': 'This quarter',
    'last-quarter': 'Last quarter',
    'year-to-date': 'Year to date',
    'last-year': 'Last year',
    today: 'Today',
    'end-of-last-month': 'End of last month',
    'end-of-last-quarter': 'End of last quarter',
    'end-of-last-year': 'End of last year',
};

/**
 * `Report::Period` — the period button of a statement window (H6): presets,
 * a custom range or day, and, when `@compareModes` is given, what to compare
 * with.
 *
 * `@mode` is `range` (a period: P&L, cash flow, wallets) or `as-of` (a day:
 * balance sheet, trial balance, AR aging). `@onChoose(preset, value)` gets the
 * preset id (`custom` for typed dates) and `{ start, end }` or the day.
 */
export default class ReportPeriodComponent extends Component {
    @tracked customStart = null;
    @tracked customEnd = null;

    get isAsOf() {
        return this.args.mode === 'as-of';
    }

    get label() {
        if (this.isAsOf) {
            return this.args.day ? `As of ${dayLabel(this.args.day)}` : 'As of today';
        }
        return this.args.range ? rangeLabel(this.args.range) : 'All time';
    }

    get presets() {
        return (this.isAsOf ? AS_OF_PRESETS : PRESETS).map((id) => ({ id, label: PRESET_LABELS[id], selected: id === this.args.preset }));
    }

    get start() {
        return this.customStart ?? this.args.range?.start ?? '';
    }

    get end() {
        return this.customEnd ?? this.args.range?.end ?? '';
    }

    get canApply() {
        return Boolean(this.start && this.end && this.start <= this.end);
    }

    @action choosePreset(id, dd) {
        this.customStart = null;
        this.customEnd = null;
        this.args.onChoose?.(id, this.isAsOf ? asOfDay(id) : presetRange(id));
        dd?.actions?.close();
    }

    @action setStart(event) {
        this.customStart = event.target.value || null;
    }

    @action setEnd(event) {
        this.customEnd = event.target.value || null;
    }

    @action applyRange(dd) {
        if (!this.canApply) return;
        this.args.onChoose?.('custom', { start: this.start, end: this.end });
        this.customStart = null;
        this.customEnd = null;
        dd?.actions?.close();
    }

    @action chooseDay(dd, event) {
        const day = event.target.value;
        if (!day) return;
        this.args.onChoose?.('custom', day);
        dd?.actions?.close();
    }
}
