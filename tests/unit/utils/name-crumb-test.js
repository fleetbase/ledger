import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setOwner } from '@ember/application';
import { destroy } from '@ember/destroyable';
import { settled } from '@ember/test-helpers';
import { run } from '@ember/runloop';
import Service from '@ember/service';
import nameCrumb from '@fleetbase/ledger-engine/utils/name-crumb';

class ContextBar extends Service {
    custom = null;
    route = 'console.ledger.billing.invoices.index.details';

    get defaultCrumbs() {
        return [{ label: 'Invoices' }, { label: 'invoice_abc', route: this.route }];
    }
    get hasCustomCrumbs() {
        return this.custom !== null;
    }
    get crumbs() {
        return this.custom ?? this.defaultCrumbs;
    }
    setCrumbs(crumbs) {
        this.custom = crumbs;
    }
}

module('Unit | Utility | name-crumb', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:context-bar', ContextBar);
        this.bar = this.owner.lookup('service:context-bar');
        this.component = {};
        setOwner(this.component, this.owner);
        this.name = (label) => run(() => nameCrumb(this.component, label));
    });

    test('names the record while its component is there', async function (assert) {
        this.name('INV-1');
        assert.strictEqual(this.bar.crumbs.at(-1).label, 'INV-1');
        this.name('INV-2');
        assert.strictEqual(this.bar.crumbs.at(-1).label, 'INV-2', 'its own crumbs can change');

        run(() => destroy(this.component));
        await settled();
        assert.strictEqual(this.bar.custom, null);
    });

    test("leaves a page's own crumbs, other pages and a missing name alone", function (assert) {
        this.name(null);
        assert.strictEqual(this.bar.custom, null);

        this.bar.route = 'console.ledger.billing.invoices.index';
        this.name('INV-1');
        assert.strictEqual(this.bar.custom, null);

        this.bar.route = 'console.ledger.billing.invoices.index.edit';
        const own = [{ label: 'Mine' }];
        this.bar.setCrumbs(own);
        this.name('INV-1');
        assert.strictEqual(this.bar.crumbs, own);
    });
});
