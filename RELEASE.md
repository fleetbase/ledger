> v0.2.0 ~ "Invoices redesigned, credit notes and billing in the window UI"

---
## New

**Invoices, redesigned.**
- **One sheet per invoice** with its lines, customer, order, payments, credit notes and every action. The form shows the page the customer gets beside it. An invoice can be changed until a payment arrives, and an issued one can be corrected.
- **Figures and a To do view** over the list: delivered orders without an invoice (bill one, or all at once) and late customers to remind together.
- **Bill orders and saved charges.** The form adds lines from delivered orders (several from one customer) and from saved charges.
- **Email.** Write the email an invoice goes out with: another address, Cc, a test send, the PDF attached. Reminders are off until turned on, and each invoice keeps a history of what was emailed.
- **Payments and receipts.** Recording a payment shows what is left and can email a receipt; a paid invoice sends one too.
- **Aging by customer** shows what each customer owes by how late it is, with a statement by email.
- **The customer's page** shows the amount, the PDF, the ways to pay and credit notes above the invoice.
- PDFs render without a template and without a browser on the server.

**Credit notes.** Issue one against an invoice, by line or for another amount, with its own number (CN-…). It reverses the invoice's revenue, comes off the balance first, and what was paid beyond that is refunded through the gateway, recorded as a manual refund, or kept as the customer's credit. Kept credit pays a later invoice. An invoice credited in full is "credited"; one with credit notes cannot be voided.

**Customers in Fleet-Ops.** A customer's record in Fleet-Ops gets an Invoices tab with its count, the unpaid amount among its figures and overview, and a pill by the name.

**Pallet (optional).** When Pallet is installed, a shipment that ships is invoiced for its units (one invoice per shipment, never twice), "Create invoice" on a sales order bills what is not billed yet, and a return credited in Pallet makes a credit note. Orders sold through Storefront are not invoiced again. Pallet has no Ledger code and works without it.

**Ledger in the window UI.**
- **Reports** in one window with tabs for Profit & loss, Balance sheet, Cash flow, Trial balance, AR aging, Wallets and General ledger, a period picker with presets, custom ranges and compare-to for the P&L, and as-of days where they apply.
- Gateways, the cash desk, driver cash and extension pages open in their own windows.
- **Settings** (Invoices, Payments, Accounting, Accounting sync) use the console's settings layout with one save bar.
- Dashboard KPI tiles match the home dashboard, and every text field says what goes in it.

---
## Faster

- The dashboard's KPI tiles share one summary request, kept for a minute per company and period.

---
## Fixed

- Amounts are shown in their currency's own decimals, so JPY and MNT are no longer divided by a hundred (spreadsheets too).
- Aging says so when nobody owes anything instead of loading forever; a list that fails to load shows an error.
- Dashboard widgets follow the Today, Week and Month toggle.
- Statuses and types read as words (Refund pending, Storefront sale), and status pills follow the dark theme.
- An unbalanced balance sheet or trial balance shows its total in red.
- Leaving an untouched new invoice template no longer asks to discard changes.
- A refused payment, void or credit note keeps its dialog open; an order's uuid never shows on an invoice, and a deleted order keeps its tracking number.

---
## Upgrading

- **Run the migrations** (`php artisan migrate`):
  - `create_ledger_credit_notes_tables` — credit notes and their lines
  - `create_ledger_invoice_activities_table` — the invoice email and activity history
  - `bill_orders_and_use_credit` — orders on invoice lines, invoice reminders and credit applied to invoices
- **New settings** under Invoices: `auto_remind` (reminders, off by default) and `pallet_auto_invoice` (on by default, used only with Pallet).
- **Requires** fleetbase/core-api **^2.1.0**, `@fleetbase/ember-core` and `@fleetbase/ember-ui` **^0.5.0**, and console **>=0.10.0**. Works with Fleet-Ops 0.8.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
