import Component from '@glimmer/component';

/** The statements and books one report window moves between (H6). */
export const REPORT_TABS = [
    { route: 'reports.income-statement', label: 'Profit & loss' },
    { route: 'reports.balance-sheet', label: 'Balance sheet' },
    { route: 'reports.cash-flow', label: 'Cash flow' },
    { route: 'reports.trial-balance', label: 'Trial balance' },
    { route: 'reports.ar-aging', label: 'AR aging' },
    { route: 'reports.wallet-summary', label: 'Wallets' },
    { route: 'accounting.general-ledger', label: 'General ledger' },
];

/**
 * `Report::Frame` — the report window on the canvas (H6): the report tabs,
 * the report's own controls (`<:controls>`, its period) and its currency in a
 * 56px header, the report below. It claims a window, so every report opens in
 * the same frame and its tabs move between them in place.
 */
export default class ReportFrameComponent extends Component {
    tabs = REPORT_TABS;
}
