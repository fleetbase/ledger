# Extending the Ledger console

Another extension can add to Ledger's console from its own `addon/extension.js`, without changing Ledger. Everything below is registered in `setupExtension(app, universe)`.

## Example

```js
import { MenuItem, ExtensionComponent, TableColumn } from '@fleetbase/ember-core/contracts';

export default {
    setupExtension(app, universe) {
        const menuService = universe.getService('universe/menu-service');
        const component = (name) => new ExtensionComponent('@acme/sync-engine', name);

        // A page in the sidebar under Settings, at /ledger/settings/accounting-sync
        menuService.registerMenuItem('engine:ledger', new MenuItem({ title: 'Accounting Sync', slug: 'accounting-sync', section: 'settings', icon: 'rotate', component: component('sync-settings') }));
        // A tab on the invoice details view
        menuService.registerMenuItem('ledger:component:invoice:details', new MenuItem({ title: 'Sync', slug: 'sync', component: component('invoice-sync') }));
        // A column on the invoice list
        universe.registerTableColumn('ledger', 'invoice', new TableColumn({ id: 'sync-status', label: 'Sync', valuePath: 'meta.sync_status' }));
    },
};
```

## Sidebar items and pages: `engine:ledger`

Register a `MenuItem` with a `component`. Clicking it opens the component as a page on Ledger's `virtual` route, at `/ledger/<section>/<slug>`. The component receives `@params` (the item's `componentParams`).

| Property | Use |
|---|---|
| `section` | `billing`, `payments`, `accounting`, `reports` or `settings`. With no section the item is listed in an "Extensions" group at the end, at `/ledger/extensions/<slug>`. |
| `priority` | Position within the section. Ledger's own items are 0, 1, 2… in the order shown; a registered item defaults to 9 (last). `0.5` puts it second. |
| `permission` | The item is hidden, and its page refused, unless the user has this permission. `visible: false` hides it. |
| `renderComponentInPlace` | Render the component in the sidebar footer while that section is open, instead of adding a menu item. |

A menu panel registered in the same registry (`registryService.register('engine:ledger', 'menu-panel', slug, new MenuPanel({ title, slug, items }).toObject())`) becomes a sidebar group of its own; its items open at `/ledger/<panel slug>/<item slug>`.

## Tabs on details views: `ledger:component:<resource>:details`

Resources: `invoice`, `account`, `journal`, `transaction`, `wallet`, `gateway`. Register a `MenuItem` with a `slug` and a `component`. It opens at `<details URL>/<slug>` on the details view's `virtual` route (set `route` only to send the tab somewhere else). The component receives `@resource` (the record, also under its own name, e.g. `@invoice`) and `@params`.

`universe.getService('universe/resource-view-service').registerDetailsTab('ledger', 'invoice', menuItem)` does the same.

## Sections inside views (components)

Register with `universe.getService('universe/registry-service').registerRenderableComponent(registry, new ExtensionComponent(engine, name))`.

| Registry | Rendered | Receives |
|---|---|---|
| `ledger:component:<resource>:details` | In the details body, before "Record Info" (gateway: end of Overview). Same resources as the tabs. | `@resource`, `@controller`, `@permission` |
| `ledger:component:invoice:details:start`, `…:end` | Top and bottom of the invoice details body. | `@resource`, `@controller`, `@permission` |
| `ledger:component:<resource>:form` | A section of its own in the form. Resources: `invoice`, `account`, `journal`, `transaction`, `wallet`, `gateway`. | `@resource`, `@controller`, `@permission` (gateway: also `@step`) |
| `ledger:component:<resource>:form:details` | Among the form's main fields. | same |
| `ledger:component:invoice:form:start`, `…:end` | Top and bottom of the invoice form. | same |
| `ledger:component:record-payment:form` | In the Record Payment modal, after Reference. | `@resource` / `@invoice`, `@options`, `@controller` |
| `ledger:template:settings:invoice`, `…:payment`, `…:accounting` | End of each settings page. | `@controller` (the page's controller, with its settings and save task) |
| `@fleetbase/ledger-engine` | On every Ledger page. | `@controller` |

`@permission` is the permission needed to change the record. In the Record Payment modal, what a component puts in `@options.extra` is sent with the payment and passed to the `ledger.invoice.payment_recorded` event.

`ledger:component:invoice-template:details` is created but nothing renders it: invoice templates open in the template builder, not a details view.

## Table columns, row actions, buttons

Every list and details view passes a registry prefix to the shared resource views, so the ember-core helpers work with extension `ledger` and resource `account`, `gateway`, `invoice`, `invoice-template`, `journal`, `transaction` or `wallet`:

`universe.registerTableColumn`, `registerRowAction`, `registerBulkAction`, `registerTableAction`, `registerDetailsAction`, `registerDetailsMenuItem`. A column registered with `.withFilter(param)` has its param declared as a query param on the list's controller; register it in `setupExtension`, before the list is first opened.

## Payment methods

The Record Payment form lists what `GET ledger/int/v1/payment-methods` returns. Add one on the API side with `PaymentMethods::register('mobile_money', 'Mobile Money')`.

## Payment gateways

A gateway driver implements `GatewayDriverInterface` (extend `AbstractGatewayDriver`) and is registered on the API side with `PaymentGatewayManager::extend()`; no subclass of the manager is needed:

```php
$this->callAfterResolving(PaymentGatewayManager::class, function (PaymentGatewayManager $manager) {
    $manager->extend('acme-pay', fn ($app) => $app->make(AcmePayDriver::class));
});
```

The driver is then in `GET ledger/int/v1/gateways/drivers` and the console's gateway catalogue, and takes webhooks at `/ledger/webhooks/acme-pay`. The setup form draws `getConfigSchema()`; a field's `hint` is the help text under it (`description` is read when there is no `hint`). A driver that also has `testCredentials()`, `registerWebhook()` or `createTestOrder()` gets those actions on the gateway's Diagnostics tab; the interface's doc comment has their signatures.

## Accounting sync

An accounting provider (Xero, QuickBooks Online, …) adds its card to Settings › Accounting sync with `registry.register('ledger:accounting-sync', 'providers', key, { ... })`, and sections to `ledger:template:settings:accounting-sync`, `ledger:component:accounting-sync:connection`, `ledger:component:accounting-sync:mapping` and `ledger:component:accounting-sync:log`. Ledger draws the screens and owns the sync; what an entry holds, what its components receive and the API behind the page are in [accounting-sync.md](accounting-sync.md).

## Events

Listen with `universe.on(name, handler)`. Each fires after the request succeeded.

| Event | Arguments |
|---|---|
| `ledger.invoice.created` | invoice |
| `ledger.invoice.updated` | invoice |
| `ledger.invoice.deleted` | invoice (once per invoice on a bulk delete) |
| `ledger.invoice.sent` | invoice |
| `ledger.invoice.voided` | invoice |
| `ledger.invoice.payment_recorded` | invoice, payment (`{ amount, payment_method, reference, …extra }`) |

Creating, updating and deleting any Ledger record also fires ember-core's generic `resource.created` / `resource.updated` / `resource.deleted` and `<model>.created` etc. (e.g. `ledger-invoice.created`, `ledger-journal.deleted`, `template.updated`).
