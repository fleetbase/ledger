import { getOwner } from '@ember/application';
import { isDestroying, registerDestructor } from '@ember/destroyable';
import { schedule } from '@ember/runloop';

const RECORD_ROUTE = /\.(details|edit)$/;

/** The crumbs each component set, to tell them from a page's own. */
const named = new WeakMap();

/** An older console has none. */
function contextBarOf(component) {
    try {
        return getOwner(component).lookup('service:context-bar') ?? null;
    } catch {
        return null;
    }
}

function apply(component, label) {
    const contextBar = contextBarOf(component);
    if (isDestroying(component) || !label || typeof contextBar?.setCrumbs !== 'function') {
        return;
    }
    if (contextBar.hasCustomCrumbs && contextBar.crumbs !== named.get(component)) {
        return;
    }

    const crumbs = contextBar.defaultCrumbs ?? [];
    const last = crumbs.at(-1);
    if (!RECORD_ROUTE.test(String(last?.route ?? ''))) {
        return;
    }

    if (!named.has(component)) {
        registerDestructor(component, () => {
            if (contextBar.crumbs === named.get(component)) {
                contextBar.setCrumbs(null);
            }
        });
    }
    contextBar.setCrumbs([...crumbs.slice(0, -1), { ...last, label }]);
    named.set(component, contextBar.crumbs);
}

/**
 * Names the record a component shows in the context bar, and so its window, by `label` instead of
 * its id, until the component goes. Call it after render: the bar is drawn in the same pass.
 */
export default function nameCrumb(component, label) {
    schedule('afterRender', null, apply, component, label);
}
