# Accounting sync

Ledger can keep an accounting system (Xero, QuickBooks Online, ...) in step with its invoices and
payments. Ledger owns everything that is the same for every system: the connection and its
tokens, the queue and its retries, the mapping, options and log screens. An extension adds one
**provider** that talks to its own API, and a few console components.

This page is the contract between Ledger and a provider extension.

## What syncs

| Record | Direction | When |
|---|---|---|
| Customer → contact | Ledger → provider | Before its first invoice. Linked to an existing contact when one matches; not updated afterwards unless `update_contacts` is on. |
| Invoice | Ledger → provider | When it is sent in Ledger (`trigger: on_send`), or when a person clicks Sync. Updated while the provider still allows it. Voided there when voided here. |
| Payment recorded in Ledger | Ledger → provider | When recorded, if the invoice is linked and the payment did not come from that provider. Payments already on an invoice when it is first sent are queued right after that first push. A payment whose invoice is still on its way waits 10 minutes and tries again. |
| Payment recorded in the provider | provider → Ledger | Polled every 15 minutes; recorded on the invoice with `origin` = the provider key, and never sent back. |
| Accounts, tax rates, currencies, organisation | provider → Ledger | Cached for the mapping screens; refreshed when a connection is made, daily and on demand. |

Refunds are not synced. When an invoice that is linked is refunded in Ledger, a warning is written
to the sync log ("… was refunded … Refunds are not synced: handle it manually in …").

An invoice is only sent again when what would be sent has changed: Ledger keeps a hash of the
invoice's number, dates, currency, customer, notes, terms, totals and lines on the link (status
and payments are left out), and a save that leaves them as they were calls nobody and writes
nothing to the log.

## Server: writing a provider

Implement `Fleetbase\Ledger\Accounting\Contracts\AccountingProvider` (extend
`Fleetbase\Ledger\Accounting\AbstractAccountingProvider` for the defaults) and register it:

```php
$this->app->afterResolving(AccountingProviderRegistry::class, function (AccountingProviderRegistry $registry) {
    $registry->register('xero', XeroProvider::class);
});
```

| Method | Ledger calls it |
|---|---|
| `key()`, `label()`, `capabilities()`, `credentialFields()`, `isConfigured()` | To list providers. Capabilities are the constants in `Accounting\Capability`. |
| `authorizeUrl($state, $redirectUri)` | When a user clicks Connect. |
| `handleCallback($query, $redirectUri): AuthorizationResult` | In the public callback. Returns a `TokenSet` and the `Tenant`s it reaches. |
| `refresh($credential): TokenSet` | Before a call when the access token is about to expire, under a lock. |
| `disconnect($connection)` | When the user disconnects. |
| `fetchReferenceData($connection, $kind): ReferenceItem[]` | Daily and on "Refresh". Kinds are in `Accounting\ReferenceKind`. A tax rate carries its percentage as `attributes['rate']`. |
| `pushContact`, `pushInvoice`, `voidInvoice`, `pushPayment`: `PushResult` | From the queue, one connection at a time. |
| `pullPayments($connection, $since): PulledPayment[]` | Every 15 minutes when `pull_payments` is on and the provider has `Capability::PULL_PAYMENTS`. `$since` is the last pull less 5 minutes. |
| `classify($exception): SyncError` | When a push or pull throws anything but `AccountingSyncException`. |
| `deepLink($connection, $link)` | For "View in provider". |

Rules a provider can rely on:

- Amounts are integers in the currency's smallest unit. Convert for the API.
- `$connection->credential` holds a token that is fresh when a push or pull starts
  (`access_token`, `refresh_token` are decrypted by the model). The provider's app credentials
  come from its own config, or from `AccountingCredentials::app($providerKey)` when the instance
  administrator saved them.
- `$connection->external_id` is the organisation (tenant, realm). `$connection->option('x')` reads
  the provider's own options; `$connection->setting('x')` the shared ones.
- `$connection->state('x')` reads, and `$connection->rememberState('x', $value)` keeps, something
  the provider needs to find again on this connection: the id of an item it created for invoice
  lines, a cursor. It is the `provider_state` column; only that column is written, at once and
  without model events, so it is safe in the middle of a push. It is not a user option, never
  appears in API output, and is cleared by a disconnect with reset.
- Mappings: `AccountingMappings::for($connection)->salesAccount()`, `->paymentAccount($method)`,
  `->taxRate($percentage)` each return an `AccountingMapping` (with `external_id`,
  `external_code`) or throw `AccountingSyncException::fixMapping(...)`. A mapping that points at
  something the provider no longer lists throws the same way.
- A provider that can say when payments change implements `Accounting\Contracts\ReceivesWebhooks`
  too. `webhookReady(): bool` says whether it can verify deliveries (its secret is set);
  `verifyWebhook($request): bool` checks a delivery's signature against the raw body; and
  `webhookTenants($request): array` returns the organisations (`external_id`s) whose payments
  changed. Ledger receives the delivery at `POST ledger/accounting/{provider}/webhook` and queues a
  `pull_payments` job (`triggered_by` `webhook`) for each connection to those organisations; the
  pull itself is the provider's usual `pullPayments`. While `webhookReady()` is true, the 15-minute
  schedule skips its connections that were pulled in the last 24 hours, so a lost delivery is
  caught within a day.
- A provider that does not need every kind of mapping on every connection implements
  `Accounting\Contracts\DescribesMappingNeeds` too: `mappingNeeds($connection): array` returns any of
  `['sales_account' => bool, 'payment_accounts' => bool, 'tax_rates' => bool]` (a missing key means
  true; a provider without the interface needs all three). For a kind that is false the mapping
  screen asks for nothing, `missing` never lists it, and the `AccountingMappings` method returns
  null instead of throwing.
- App credentials: a provider reads its own config (the environment) first and
  `AccountingCredentials::app($key)` (what an administrator saved) only when the environment has
  nothing. A provider that does so implements `Accounting\Contracts\DescribesCredentialSource` too
  (`credentialSource(): string` returning `env`, `saved` or `none`), so the admin screen says which
  is in use; without it, saved credentials are reported as in use whenever there are any.
- The idempotency key for the current job is `AccountingSync::idempotencyKey()` while a push runs:
  at most 40 characters, `[a-f0-9]` only, the same on every retry of the same payload and different
  once the payload changes. It is null outside a push. `AccountingSync::job()` is the queue row.
- A `PushResult`'s `attributes` are kept on the link (`$link->stored('line_ids')`) for later updates.
  A `PushResult` without an `externalId` is treated as a failure (`fix_record`, code `no_external_id`).
- Throw `AccountingSyncException::fixRecord('…')`, `::fixMapping('…')`, `::giveUp('…')` or
  `::reauthorise('…')` when the provider already knows what is wrong.
- A provider that finds the record changed, deleted or locked on its side says so with the error's
  code, whatever its class: `SyncError::CODE_CHANGED_THERE` (the link becomes `needs_attention`),
  `CODE_DELETED_THERE` (`deleted_there`) or `CODE_LOCKED_THERE` (`out_of_sync`). Ledger does not
  compare versions itself. A person settles it with `links/{id}/resolve`: `overwrite` sends
  Ledger's version again, `recreate` forgets the external record and sends a new one, `stop` marks
  the link `skipped`.
- `refresh()` may return a `TokenSet` with `refreshExpiresAt`. When it does, the daily token
  refresh uses it (see Scheduled below).
- Nothing a provider throws reaches the browser or the log with a token in it only if the provider
  keeps tokens out of its exception messages: Ledger stores the message as it is.

What the queue does with each error class:

| Class | Then |
|---|---|
| `retry` | Backoff of 1, 5, 15 and 60 minutes, then every 6 hours; failed after 8 attempts. |
| `wait` | Rescheduled to `retryAt` (15 minutes when none is given); the whole connection waits until then. Not an attempt. |
| `reauthorise` | The connection becomes `needs_reconnect`; its open jobs are held and resume after reconnecting. |
| `fix_mapping` | The job is `blocked`; it resumes when mappings are saved. |
| `fix_record` | The job is `failed` with the provider's message. Queued again when the record changes or someone clicks Retry. |
| `give_up` | The job is `skipped` with the message. Never retried by itself. |

One job runs per connection at a time (a cache lock, `ledger:accounting:connection:{uuid}`, 300
seconds); a job that finds it taken stays queued for the next sweep. While a connection is paused
or waiting, its jobs stay queued; while it needs reconnecting they are `held`. A job that ends
`failed` writes an error to the log and notifies the people subscribed to "Accounting Sync Needs
Attention" (at most once a day per connection); so does a connection that needs reconnecting. The
reason a job was skipped, blocked or failed is the row's `error_message`.

A reconnect, or a choice of organisation, that does not reach the organisation a connection's
records are linked to is refused, and the connection stays as it was: "This connection is linked
to {name}. Connect that organisation again, or disconnect and reset to use a different one."
Disconnecting keeps links, mappings and cached lists, so the same organisation carries on where it
stopped. Disconnecting with `reset` deletes the connection's links, mappings, cached lists, open
jobs and provider state and forgets the organisation, so a different one can be connected.

## Tables

All are scoped by `company_uuid`, and all have `deleted_at` (core's model soft-deletes; rows that
must really go, such as tokens and pruned logs, are force-deleted).

| Table | Model | Holds |
|---|---|---|
| `ledger_accounting_connections` | `AccountingConnection` | One per company and provider: status, organisation, `settings`, `provider_options`, `provider_state` (the provider's own, see above). Public id `accounting_…`. |
| `ledger_accounting_credentials` | `AccountingCredential` | Token sets (kind `token`) and a self-hosted instance's app credentials (kind `app`). Encrypted, hidden. |
| `ledger_accounting_oauth_states` | `AccountingOAuthState` | One-time state tokens (hashed, 10 minutes). |
| `ledger_accounting_links` | `AccountingLink` | Local record ↔ external record, payload hash, state. `local_type`: `customer`, `invoice`, `payment` (a payment's `local_uuid` is its transaction's uuid). |
| `ledger_accounting_mappings` | `AccountingMapping` | `sales_account` (key `''`), `payment_account` (key = payment method, `''` = default), `tax_rate` (key = percentage). |
| `ledger_accounting_reference` | `AccountingReference` | Cached provider lists. |
| `ledger_accounting_sync_jobs` | `AccountingSyncJob` | The queue: one open row per connection, action and record. Public id `sync_…`. |
| `ledger_accounting_sync_logs` | `AccountingSyncLog` | Every attempt. Pruned after 90 days. |

## Events Ledger fires

All are dispatched after the database transaction commits.

| Event | When |
|---|---|
| `InvoiceSaved($invoice, $created)` | Lines and totals are saved (create and edit). |
| `InvoiceSent($invoice)` | Status becomes `sent` from draft. |
| `InvoiceStatusChanged($invoice, $previousStatus, $reason)` | Any status change, including the quiet ones. |
| `InvoicePaid($invoice)` | Fully paid. |
| `InvoiceVoided($invoice, $previousStatus, $reason)` | Status becomes `void`, `voided`, `cancelled` or `canceled`. |
| `InvoiceDeleted($invoice)` | Soft deleted. |
| `InvoicePaymentRecorded($invoice, $transaction, $origin)` | Every payment, part or full. `origin` is `manual`, `gateway`, `driver-cash`, `public` or a provider key. |
| `JournalPosted($journal)` | Every journal entry. |

Webhook endpoints can subscribe to `invoice.created`, `invoice.updated`, `invoice.deleted`,
`invoice.sent`, `invoice.paid`, `invoice.voided` and `invoice.payment_recorded`.

Other server extension points: `PaymentMethods::register($key, $label, $options)`,
`PaymentGatewayManager::extend($code, $factory)` (listed in the gateway catalogue), and core's
`ResourceTransformerRegistry` for adding fields to Ledger's API resources.

## API

Internal routes under `ledger/int/v1/accounting`. Reading needs `ledger view accounting-sync`;
anything that changes state needs `ledger manage accounting-sync` (an administrator passes both).
Everything is scoped to the session's company; `{id}` is a public id or a uuid. Errors are
`{ error: '…' }` with 403 (not allowed), 404 (not found, or another company's) or 422 (a sentence
for the user).

| Route | Does | Returns |
|---|---|---|
| `GET providers` | Installed providers, each with its connection for this company | `{ providers: [{ key, label, capabilities, configured, credential_fields, connection }] }`; `capabilities` is a map of every `Capability` to true or false |
| `POST connections/{provider}/connect` `{ redirect_to? }` | Starts an authorisation | `{ authorize_url }` |
| `POST connections/{id}/select-tenant` `{ tenant_id }` | Picks the organisation when several came back | `{ connection }` |
| `POST connections/{id}/disconnect` `{ reset? }`, `pause`, `resume` | `reset: true` also deletes links, mappings, cached lists and open jobs, so a different organisation can be connected | `{ connection }` |
| `GET connections/{id}/settings`, `PUT` `{ settings, provider_options }` | Options. `settings` are `trigger` (`on_send` \| `manual`), `start_date`, `push_payments`, `pull_payments`, `update_contacts`; only the ones sent change. `provider_options` is stored as sent. | `{ settings, provider_options }` |
| `GET connections/{id}/mappings`, `PUT` `{ mappings: [{ kind, local_key, external_id, external_code, label }] }` | Mapping. An entry with an empty `external_id` clears that mapping; `external_code` and `label` are filled from the cached list when left out. | `{ mappings, needed: { sales_account: true, payment_methods: [{ key, label }], tax_rates: ['0', '7.5'] }, missing: [{ kind, local_key, message }] }` |
| `GET connections/{id}/reference?kind=` , `POST connections/{id}/reference/refresh` `{ kind? }` | Cached provider lists | `{ reference: [{ kind, external_id, code, name, type, active, data }], fetched_at }` |
| `GET connections/{id}/jobs?state=&local_type=&from=&to=&page=&limit=` | The log | `{ jobs: [...], meta: { total, page, limit }, counts: { failed, blocked, held, queued } }` |
| `GET jobs/{id}` | One job with its attempts | `{ job: { ..., logs: [{ level, summary, attempt, provider_status, provider_body, correlation_id, duration_ms, created_at }], link, record: { type, id, label } } }` |
| `POST jobs/{id}/retry`, `POST connections/{id}/retry-failed` | | `{ job }`, `{ queued }` |
| `GET connections/{id}/backfill?since=YYYY-MM-DD`, `POST` `{ since }` | Count, then queue, invoices since a date | `{ count }`, `{ queued }` |
| `POST sync` `{ local_type: 'invoice' \| 'payment', id, provider? }` | Sync one record now, on every connection of the company (or the one named). 422 when none is connected. | `{ jobs }` |
| `GET links?local_type=invoice&ids[]=` | Status for a page of records; `ids` are uuids or, for invoices, public ids | `{ links: [{ id, local_type, local_uuid, provider, connection_id, state, state_reason, external_id, external_number, external_url, last_synced_at }] }` |
| `POST links/{id}/resolve` `{ action: overwrite \| stop \| recreate }` | Settles a record changed or deleted there | `{ link }` |
| `GET providers/{provider}/app-credentials`, `PUT` `{ values: { key: value } }` | Instance admin only: the provider's own app credentials (secrets come back masked; sending the mask back keeps the saved secret) | `{ fields, values, source: env \| saved \| none }` |

A job is `{ id, action, local_type, local_uuid, state, attempts, next_attempt_at, error_class, error_code, error_message, triggered_by, started_at, finished_at, created_at, updated_at, record }`.

A connection is `{ id, provider, status, external_id, external_name, country, currency, settings, provider_options, pending_tenants, connected_by, connected_at, last_synced_at, last_pulled_at, paused_until, last_error, last_error_at }`. Tokens and `provider_state` never appear.

Public route: `GET ledger/accounting/{provider}/callback`. The redirect URI a provider registers is
`{base}/ledger/accounting/{provider}/callback`, where base is the `oauth.redirect_base` setting,
then `OAUTH_REDIRECT_BASE`, then `APP_URL`. After handling, the browser goes to the console at
`redirect_to` (default `/ledger/settings/accounting-sync`) with `?provider=xero&status=connected|pending|error&message=…`.

Public route: `POST ledger/accounting/{provider}/webhook`, for a provider that implements
`ReceivesWebhooks` and whose `webhookReady()` is true; 404 for any other. A body over 1 MB (by its
`Content-Length` or its size) is answered 413, a delivery that fails verification 400 (and a
warning in the log). Anything after verification that goes wrong is logged and answered 200, so
the provider does not resend it; the daily safety-net pull catches up. A connection pulled less
than a minute ago gets its pull once the minute is up (the sweep starts it), so a burst or a
replay of deliveries costs at most one pull a minute. A connection that is paused keeps the queued
pull until it resumes; one that needs reconnecting holds it.

Scheduled:

| Command | When | Does |
|---|---|---|
| `ledger:accounting:sweep` | Every minute | Dispatches every queue row that is due, and queues again a row left running for 15 minutes. The table is the queue: a lost worker job costs a minute. |
| `ledger:accounting:pull-payments` | Every 15 minutes | Queues one `pull_payments` job per connected connection, so pulls take their turn with pushes. A connection whose provider lacks `Capability::PULL_PAYMENTS`, or with `pull_payments` off, is skipped without a word in the log. When the provider's webhooks are ready (`ReceivesWebhooks::webhookReady()`), a connection pulled in the last 24 hours is skipped too. |
| `ledger:accounting:refresh-reference` | Daily | Fetches the provider lists of every connected connection again. |
| `ledger:accounting:refresh-tokens` | Daily | Keeps refresh tokens alive on quiet connections: refreshes when the access token expires within 24 hours, when the provider gave a `refreshExpiresAt` that is within 14 days, or when the last refresh is 30 days old. A refresh the provider refuses marks the connection `needs_reconnect`. |
| `ledger:accounting:prune-logs` | Daily | Deletes log lines and finished jobs older than 90 days, and expired connection requests. |

## Server: what Ledger's own services offer

All in `Fleetbase\Ledger\Accounting`; resolve them from the container. A provider rarely needs
them; another extension that wants to queue or inspect sync does.

| Class | Methods |
|---|---|
| `AccountingProviderRegistry` (singleton) | `register($key, $provider)`, `has($key)`, `get($key)`, `keys()`, `all()` |
| `Services\ConnectionManager` (singleton) | `startAuthorization($provider, $companyUuid, $userUuid, $redirectTo): string`, `completeAuthorization($provider, $query, &$redirectTo): AccountingConnection`, `selectTenant($connection, $tenantId)`, `disconnect($connection, $reset = false)`, `pause`, `resume`, `markNeedsReconnect($connection, $message)`, `freshCredential($connection)`, `refreshCredential($connection)`, `classify($connection, $e): SyncError`, `failed($connection, $e): SyncError` (classifies, then applies what the class means for the connection), `notify($connection, $reason, $message): bool`, `redirectUri($provider)`, `redirectBase()` |
| `Services\SyncQueue` (singleton) | `enqueue($connection, $action, $localType, $localUuid, $triggeredBy, $userUuid): AccountingSyncJob`, `enqueueNotBefore($notBefore, ...the same)` (a new or finished row does not run before then), `syncNow($connection, $localType, $localUuid, $userUuid)`, `retry($job, $userUuid)`, `retryFailed($connection, $userUuid): int`, `backfillCount($connection, $since): int`, `backfill($connection, $since, $userUuid): int`, `resolve($link, $action, $userUuid): AccountingLink`, `due($limit)`, `sweep(): int`, `dispatch($job)`, `hasOpen(...)`, `hold`, `releaseHeld`, `releaseBlocked`, `cancelOpen`, `backoff($attempts)` |
| `Services\SyncProcessor` | `process(AccountingSyncJob $job): AccountingSyncJob`, what the queued `Jobs\ProcessAccountingSyncJob` runs |
| `Services\PaymentPuller` | `wanted($connection): bool`, `pull($connection): ['recorded' => n, 'skipped' => n, 'flagged' => n]` |
| `Services\MappingService` | `list`, `save($connection, $mappings)`, `needed`, `missing` |
| `Services\ReferenceService` | `refresh($connection, $kind = null): int`, `list`, `fetchedAt` |
| `AccountingCredentials` (static) | `app($providerKey): ?array`, `saveApp`, `masked`, `source($provider)`, `tokens($companyUuid, $providerKey)`, `storeTokens`, `forgetTokens` |

`Listeners\QueueAccountingSync` listens to `InvoiceSent`, `InvoiceSaved`, `InvoiceVoided` and
`InvoicePaymentRecorded` and never throws: a failure to queue is logged, and never undoes what the
user did. It queues for connections that are connected, paused or waiting to be reconnected (the
rows wait or are held) whose provider has the capability. `InvoiceSent` sends an invoice when the
trigger is `on_send`; `InvoiceSaved` only sends one that is already linked; `InvoiceVoided` only
voids one that exists there; a payment is queued when its invoice is there or on its way,
`push_payments` is on and the payment did not come from that provider.

What the processor will not send, whoever asked, each with the reason on the job row: an invoice
dated before `start_date`, a void invoice, a draft nobody clicked Sync on, an invoice without a
customer, a record whose link a person stopped, and anything the provider has no capability for.

## Console: what a provider's engine registers

Ledger's "Accounting sync" page (Settings) draws one card per provider from a registry. From the
provider's `extension.js`:

```js
import { ExtensionComponent } from '@fleetbase/ember-core/contracts';

export default {
    setupExtension(app, universe) {
        const registry = universe.getService('registry');
        registry.register('ledger:accounting-sync', 'providers', 'xero', {
            key: 'xero',
            label: 'Xero',
            description: 'Send invoices and payments to Xero.',
            logo: '/engines-dist/assets/images/xero.svg',
            // All optional. Each receives @connection, @provider and @controller.
            connectButton: new ExtensionComponent('@fleetbase/xero-engine', 'xero/connect-button'),
            optionsForm: new ExtensionComponent('@fleetbase/xero-engine', 'xero/options-form'),
            tenantPicker: new ExtensionComponent('@fleetbase/xero-engine', 'xero/tenant-picker'),
        });
    },
};
```

- `connectButton` replaces Ledger's own Connect button (a brand-compliant one, for example), for
  connecting and for reconnecting. It calls `@onConnect()`, which asks the API for the consent
  address and sends the browser there. It also receives `@isLoading` and `@disabled` (the user may
  not manage accounting sync).
- `optionsForm` is drawn in the Options tab, under Ledger's own options, and saved by the tab's Save
  button with them. It reads `@providerOptions` and reports a change with `@onChange(key, value)` or
  `@onChange(wholeObject)`; a form that wrote to the object it was given calls `@onChange()`. It also
  receives `@disabled`.
- `tenantPicker` replaces Ledger's own list when a connection is `pending`; it reads `@tenants`
  (the connection's `pending_tenants`) and calls `@onSelect(tenantId)`. It also receives `@disabled`.

`@provider` is the API's provider (`key`, `capabilities`, `configured`, `connection`, …) with the
registered entry merged in; `@connection` is its connection, or null before one exists; `@controller`
is the page's controller (`providers`, `selectedProvider`, `connection`, `canManage`, `reload()`,
`selectTab(id)`). The entry is optional: a provider the API lists and no engine registered still gets
a card, with the API's label and Ledger's own button and list.

Ledger's card also draws, with no component from the provider: the form for the provider's app
credentials (`credential_fields`, read and saved through `providers/{provider}/app-credentials`),
offered to an instance administrator only; and, on a disconnected connection that still names its
organisation, "Reset" (`disconnect` with `{ reset: true }`), so a different one can be connected.

Slots (`<RegistryYield>`): `ledger:template:settings:accounting-sync` (page, `@controller`),
`ledger:component:accounting-sync:connection` (inside each card), `ledger:component:accounting-sync:mapping`
and `ledger:component:accounting-sync:log` (each `@connection`, `@provider`, `@controller`).

The invoice list and details get a sync status column, "Sync now" and "View in …" from Ledger
itself once any provider is connected, through the same `ledger:invoice:table` and
`ledger:invoice:details` registries an extension would use (ids `accounting-sync-status`,
`accounting-sync-now`, `accounting-sync-view-<provider>`). The console asks the API for the providers
once per session, and not at all while no provider is registered here, so register the entry in
`setupExtension` for invoices to show their status without a visit to the settings page first.
Everything else Ledger's console offers to extensions is in `EXTENDING.md`.
