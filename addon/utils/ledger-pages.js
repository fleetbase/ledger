// The page tree lives in extension.js: the console copies that file verbatim into the
// host app, so it cannot import engine modules. The engine reads it from there.
export { LEDGER_PAGE_SECTIONS, LEDGER_PAGES_REGISTRY, CANVAS_PAGES_FLAG, buildLedgerPagePanels, registerLedgerPages } from '../extension';
