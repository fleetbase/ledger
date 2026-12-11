> v0.1.2 ~ "Extension points and accounting sync"

---
## Highlights

- **Ledger is extensible like Fleet-Ops.** Other extensions can add sidebar items and whole pages (`engine:ledger`), tabs and sections on details views, fields in forms, the Record Payment form and settings pages, and table columns and actions. `docs/EXTENDING.md` lists every registry, slot and event.
- **Invoice events for integrations.** After-commit events for an invoice being saved, sent, paid, voided and deleted, for every payment recorded, and for every journal entry posted. Webhook endpoints can subscribe to `invoice.sent`, `invoice.paid`, `invoice.voided` and `invoice.payment_recorded`.
- **Void an invoice from the API.** `POST invoices/{id}/void` exists (the console already called it), with its own permission. An invoice with payments is refused: refund it instead.
- **Payments carry a date and an origin.** A payment can be recorded with the day it was received, and says where it came from (a person, a gateway, driver cash, the public invoice page, another system).
- **Payment methods and gateways from extensions.** `PaymentMethods::register()` adds a method to Record Payment, and a gateway added with `extend()` shows in the gateway catalogue.
- **Accounting sync.** Settings > Accounting sync connects an accounting system through a provider extension: connection, mapping, options and a sync log, with a sync status on invoices. Ledger owns the queue, retries, tokens and screens; a provider extension only talks to its own API. Nothing changes for an organization until a provider extension is installed and connected. `docs/accounting-sync.md` is the contract for provider extensions.

---
## Upgrading

- **Requires** fleetbase/core-api ^2.0 and fleetbase/fleetops-api ^0.7.5 (was ^0.7.0): driver cash now uses Fleet-Ops' own cash hand-overs.
- Run `php artisan migrate` after upgrading (eight `ledger_accounting_*` tables).
- New permissions: `ledger void invoice`, `ledger view accounting-sync`, `ledger manage accounting-sync`. The Ledger roles are updated; custom roles need them granted.
- Accounting sync adds five scheduled commands (`ledger:accounting:*`). They do nothing until a provider extension is connected, and need the scheduler and a queue worker running, as the rest of Fleetbase does.
