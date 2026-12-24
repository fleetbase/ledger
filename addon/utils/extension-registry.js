import { isArray } from '@ember/array';
import { CANVAS_PAGES_FLAG } from './ledger-pages';

/**
 * The registry other extensions add Ledger sidebar items and panels to, e.g.
 * `menuService.registerMenuItem('engine:ledger', new MenuItem({ title, slug, section, component }))`.
 */
export const MENU_REGISTRY = 'engine:ledger';

/**
 * The sidebar sections a registered item can name in `section`. An item with
 * no section, or one Ledger does not have, is listed under "Extensions".
 */
export const MENU_SECTIONS = ['billing', 'payments', 'accounting', 'reports', 'settings'];

/**
 * The URL segment an item with no section is opened under: `/ledger/extensions/<slug>`.
 * The virtual route path is `/:section/:slug`, so every item needs one.
 */
export const UNSECTIONED = 'extensions';

/**
 * The tabs other extensions registered for a details view. A tab with neither
 * a route nor a component has nothing to open, so it is left out; a tab with
 * only a component is routed to the details view's `virtual` route. Copies, so
 * the shared registry items are not changed.
 */
export function registeredTabs(menuService, registry, virtualRoute = null) {
    const tabs = menuService?.getMenuItems?.(registry);

    return (isArray(tabs) ? tabs : []).filter((tab) => tab && (tab.route || tab.component)).map((tab) => ({ ...tab, route: tab.route ?? virtualRoute }));
}

/**
 * The tabs other extensions registered for a details view that can render
 * inside a context panel. Route-only tabs have nothing to render there.
 */
export function registeredPanelTabs(menuService, registry) {
    const tabs = menuService?.getMenuItems?.(registry);

    return (isArray(tabs) ? tabs : []).filter((tab) => tab && tab.component).map((tab) => ({ ...tab, key: tab.key ?? tab.id ?? tab.slug, label: tab.label ?? tab.title }));
}

/**
 * The menu panels other extensions registered. Ledger's own page tree, registered in
 * the same registry for the canvas dock (`registerLedgerPages`), is left out: the
 * sidebar lists those pages itself.
 */
export function registeredMenuPanels(menuService) {
    const menuPanels = menuService?.getMenuPanels?.(MENU_REGISTRY);

    return (isArray(menuPanels) ? menuPanels : []).filter((panel) => panel && !panel[CANVAS_PAGES_FLAG]);
}

/**
 * The slug a registered menu panel is opened under.
 */
export function panelSlug(panel) {
    return panel?.slug ?? panel?.id ?? panel?.title;
}

/**
 * Find the registered sidebar item a `/:section/:slug` URL points at: an item
 * registered with that section, an item with no section under `extensions`, or
 * an item of a registered menu panel under the panel's slug.
 */
export function lookupVirtualMenuItem(menuService, slug, view = null, section = null) {
    const menuItem = menuService.lookupMenuItem(MENU_REGISTRY, slug, view, section);

    if (menuItem) {
        return menuItem;
    }

    const matches = (item) => item?.slug === slug && (!view || item.view === view);
    const menuItems = menuService.getMenuItems(MENU_REGISTRY);

    if (section === UNSECTIONED) {
        const unsectioned = (isArray(menuItems) ? menuItems : []).find((item) => !item.section && matches(item));

        if (unsectioned) {
            return unsectioned;
        }
    }

    for (const panel of registeredMenuPanels(menuService)) {
        const panelItem = (panel.items ?? []).find((item) => matches(item) && (item.section ?? panelSlug(panel)) === section);

        if (panelItem) {
            return panelItem;
        }
    }

    return undefined;
}
