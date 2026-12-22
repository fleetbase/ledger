<?php

namespace Fleetbase\Ledger\Services;

use Carbon\Carbon;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Ledger\Events\InvoicePaymentRecorded;
use Fleetbase\Ledger\Events\InvoiceSaved;
use Fleetbase\Ledger\Models\Account;
use Fleetbase\Ledger\Models\CreditApplication;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceActivity;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Notifications\CustomerStatement;
use Fleetbase\Ledger\Notifications\InvoiceSent;
use Fleetbase\Ledger\Notifications\PaymentReceipt;
use Fleetbase\Ledger\Support\InvoiceEvents;
use Fleetbase\Ledger\Support\OrderBilling;
use Fleetbase\Models\Setting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class InvoiceService
{
    /**
     * The ledger service instance.
     */
    protected LedgerService $ledgerService;

    /**
     * Create a new InvoiceService instance.
     */
    public function __construct(LedgerService $ledgerService)
    {
        $this->ledgerService = $ledgerService;
    }

    /**
     * Create an invoice from a FleetOps order.
     *
     * Generates a draft invoice with line items derived from the order's purchase
     * rate / service quote breakdown. The invoice is linked to the order via
     * `order_uuid` and to the customer via the order's customer polymorphic
     * relationship.
     *
     * @param Order       $order        the Fleet-Ops order to invoice
     * @param array       $options      Optional overrides (currency, due_date, notes, etc.).
     * @param object|null $purchaseRate The PurchaseRate model instance, if available.
     *                                  When supplied, line items are built from the
     *                                  service quote breakdown rather than order meta.
     */
    public function createFromOrder(Order $order, array $options = [], ?object $purchaseRate = null): Invoice
    {
        $invoice = DB::transaction(function () use ($order, $options, $purchaseRate) {
            // Resolve currency from options, order meta, or company default
            $currency = $options['currency']
                ?? $order->getMeta('currency')
                ?? 'USD';

            // Create the invoice header.
            // NOTE: do NOT pass 'number' here — the Invoice::boot() creating hook
            // reads the company's invoice_prefix from settings and calls
            // generateNumber($prefix) automatically. Passing a pre-generated number
            // would bypass the prefix setting entirely.
            $invoice = Invoice::create([
                'company_uuid'     => $order->company_uuid,
                'customer_uuid'    => $order->customer_uuid,
                'customer_type'    => $order->customer_type,
                'order_uuid'       => $order->uuid,
                // transaction_uuid links this invoice to the Fleet-Ops purchase
                // rate transaction so it appears in the invoice's Transactions tab.
                // PurchaseRateObserver passes this via $options after Fleet-Ops has
                // already created the Transaction record on the purchase rate.
                'transaction_uuid' => $options['transaction_uuid'] ?? null,
                // template_uuid: the boot hook will apply the company's default
                // template from Invoice Settings when this is left null.
                'template_uuid'    => $options['template_uuid'] ?? null,
                'number'           => $options['number'] ?? null,
                'date'             => $options['date'] ?? now(),
                'due_date'         => $options['due_date'] ?? null,
                'currency'         => $currency,
                'status'           => 'draft',
                'notes'            => $options['notes'] ?? null,
                'terms'            => $options['terms'] ?? null,
            ]);

            // Create line items — prefer purchase rate / service quote breakdown,
            // fall back to order payload entities and meta.
            if ($purchaseRate) {
                $this->createItemsFromPurchaseRate($invoice, $purchaseRate, $order);
            } else {
                $this->createItemsFromOrder($invoice, $order);
            }

            // Calculate and persist subtotal, tax, and total
            $invoice->calculateTotals();
            $invoice->save();

            // The invoice now has its lines and totals: tell listeners (after this commits).
            event(new InvoiceSaved($invoice, true));

            return $invoice;
        });

        return $this->autoSendOnCreation($invoice);
    }

    /**
     * What an order would be charged as: its service quote's lines, else its goods and fees.
     *
     * @return array<int, array<string, mixed>>
     */
    public function linesFor(Order $order): array
    {
        $rate = $order->purchaseRate;

        return $rate ? $this->linesFromPurchaseRate($rate, $order) : $this->linesFromOrder($order);
    }

    /** The currency an order was quoted in. */
    public function currencyFor(Order $order): string
    {
        return strtoupper((string) (data_get($order, 'purchaseRate.serviceQuote.currency') ?? $order->getMeta('currency') ?? data_get(Setting::lookupForCompany($order->company_uuid, 'ledger.invoice-settings', []), 'default_currency') ?? 'USD'));
    }

    /**
     * One draft for one or several orders of the same customer, each line under the order it is for.
     *
     * @param iterable<Order> $orders
     *
     * @throws \InvalidArgumentException when they cannot share an invoice, or one is billed already
     */
    public function createFromOrders(iterable $orders): Invoice
    {
        $orders = collect($orders)->values();
        if ($orders->isEmpty()) {
            throw new \InvalidArgumentException('Pick at least one order to bill.');
        }
        if ($orders->pluck('customer_uuid')->unique()->count() > 1) {
            throw new \InvalidArgumentException('One invoice can only bill orders of one customer.');
        }
        if ($orders->map(fn (Order $order) => $this->currencyFor($order))->unique()->count() > 1) {
            throw new \InvalidArgumentException('One invoice can only bill orders in one currency.');
        }

        $invoice = DB::transaction(function () use ($orders) {
            $first = $orders->first();
            // Two people billing the same order at once: the second waits, then finds it billed.
            Order::withoutGlobalScopes()->whereIn('uuid', $orders->pluck('uuid')->all())->lockForUpdate()->pluck('uuid');
            if ($billed = $orders->first(fn (Order $order) => OrderBilling::isBilled($order))) {
                throw new \InvalidArgumentException('Order ' . OrderBilling::label($billed) . ' already has an invoice.');
            }

            $invoice = Invoice::create([
                'company_uuid'     => $first->company_uuid,
                'customer_uuid'    => $first->customer_uuid,
                'customer_type'    => $first->customer_type,
                'order_uuid'       => $orders->count() === 1 ? $first->uuid : null,
                'transaction_uuid' => $orders->count() === 1 ? data_get($first, 'purchaseRate.transaction_uuid') : null,
                'date'             => now(),
                'currency'         => $this->currencyFor($first),
                'status'           => 'draft',
            ]);
            foreach ($orders as $order) {
                $lines = $this->linesFor($order);
                if ($orders->count() > 1) {
                    $lines = array_map(fn ($line) => ['description' => OrderBilling::label($order) . ': ' . $line['description']] + $line, $lines);
                }
                $this->createLines($invoice, $lines, $order->uuid);
            }
            $invoice->calculateTotals();
            $invoice->save();
            $this->recogniseRevenue($invoice);
            event(new InvoiceSaved($invoice, true));

            return $invoice;
        });

        return $this->autoSendOnCreation($invoice);
    }

    /**
     * Email an invoice, or a reminder of one that is already out.
     *
     * @param array $email `to` (the customer when left out), `cc`, `subject`, `message`,
     *                     `attach_pdf`, `remind` (follow it with reminders), `user_uuid` who sends it,
     *                     `save_email` (keep `to` as the customer's address when they have none)
     *                     and `test`: only to `to`, leaving the invoice as it is
     */
    public function send(Invoice $invoice, array $email = []): Invoice
    {
        $invoice->loadMissing(['customer']);

        if (in_array($invoice->status, ['paid', 'void', 'cancelled'], true)) {
            throw new \InvalidArgumentException('Invoice cannot be sent in its current status.');
        }

        $to = data_get($email, 'to') ?: $this->customerEmail($invoice);
        if (!$to) {
            throw new \InvalidArgumentException('Invoice customer does not have a valid email address.');
        }

        $isTest     = (bool) data_get($email, 'test', false);
        $isReminder = $invoice->status !== 'draft';
        $cc         = $isTest ? [] : array_values(array_filter((array) data_get($email, 'cc', [])));

        Notification::route('mail', $to)->notify(new InvoiceSent($invoice->fresh(['customer', 'items', 'template']), [
            'cc'          => $cc,
            'subject'     => data_get($email, 'subject'),
            'message'     => data_get($email, 'message'),
            'attach_pdf'  => (bool) data_get($email, 'attach_pdf', false),
            'is_reminder' => $isReminder,
        ]));

        // Only once the email is on its way: one that failed leaves the invoice as it was.
        if (!$isTest) {
            if (array_key_exists('remind', $email)) {
                $invoice->remind = $email['remind'];
            }
            if (!$isReminder) {
                $invoice->markAsSent();
            } else {
                $invoice->reminded_at = now();
                $invoice->saveQuietly();
            }
            if (data_get($email, 'save_email') && !$this->customerEmail($invoice) && $invoice->customer instanceof Model) {
                $invoice->customer->email = $to;
                $invoice->customer->save();
            }
            InvoiceActivity::note($invoice, $isReminder ? InvoiceActivity::REMINDED : InvoiceActivity::SENT, ['to' => $to, 'cc' => $cc], data_get($email, 'user_uuid'));
        }

        return $invoice->fresh(['customer', 'items', 'template']);
    }

    /**
     * Email a customer that their payment arrived, with the invoice as it now stands.
     *
     * @param Transaction|null $payment the payment it is for; the latest when left out
     */
    public function sendReceipt(Invoice $invoice, ?string $to = null, ?Transaction $payment = null, ?string $userUuid = null): string
    {
        $invoice->loadMissing('customer');
        if ((int) $invoice->amount_paid <= 0) {
            throw new \InvalidArgumentException("Nothing has been paid on invoice {$invoice->number} yet.");
        }
        $to = $to ?: $this->customerEmail($invoice);
        if (!$to) {
            throw new \InvalidArgumentException('This customer has no email address to send a receipt to.');
        }
        $payment ??= Transaction::where('company_uuid', $invoice->company_uuid)->where('context_uuid', $invoice->uuid)->where('type', 'invoice_payment')->latest()->first();

        Notification::route('mail', $to)->notify(new PaymentReceipt($invoice->fresh(['customer', 'items', 'template']), $payment ? (int) $payment->amount : (int) $invoice->amount_paid, [
            'paid_at'   => $payment?->settled_at ?? $invoice->paid_at,
            'method'    => $payment?->payment_method,
            'reference' => $payment?->reference,
        ]));
        InvoiceActivity::note($invoice, InvoiceActivity::RECEIPT, ['to' => $to], $userUuid);

        return $to;
    }

    /**
     * Email a customer everything they still owe, one line for each invoice.
     *
     * @param Collection<int, Invoice> $invoices
     */
    public function sendStatement(Collection $invoices, ?string $to = null, ?string $message = null, ?string $userUuid = null): string
    {
        $first = $invoices->first();
        if (!$first) {
            throw new \InvalidArgumentException('This customer owes nothing right now.');
        }
        $to = $to ?: $this->customerEmail($first);
        if (!$to) {
            throw new \InvalidArgumentException('This customer has no email address to send a statement to.');
        }
        Notification::route('mail', $to)->notify(new CustomerStatement($invoices, $message));
        foreach ($invoices as $invoice) {
            InvoiceActivity::note($invoice, InvoiceActivity::STATEMENT, ['to' => $to], $userUuid);
        }

        return $to;
    }

    /**
     * Void an invoice: it stops asking its customer for money, its recognised revenue is
     * reversed and its unpaid transaction voided (the observer runs the revenue lifecycle).
     *
     * An invoice with money against it cannot be voided: refund it first.
     *
     * @param string|null $reason why, kept on the invoice and passed to `InvoiceVoided`
     *
     * @throws \InvalidArgumentException when the invoice is paid, part-paid, refunded or already void
     */
    public function void(Invoice $invoice, ?string $reason = null): Invoice
    {
        if (InvoiceEvents::isVoidStatus($invoice->status)) {
            throw new \InvalidArgumentException('Invoice is already void.');
        }

        if ((int) $invoice->amount_paid > 0 || in_array($invoice->status, ['paid', 'partial', 'refunded', 'refund_pending', 'partial_refund_pending'], true)) {
            throw new \InvalidArgumentException('An invoice with payments cannot be voided. Refund it instead.');
        }

        // A credit note already took part of it back in the books; voiding would take all of it back again.
        if (\Fleetbase\Ledger\Models\CreditNote::ready() && $invoice->creditNotes()->exists()) {
            throw new \InvalidArgumentException('An invoice with credit notes cannot be voided. Credit what is left of it instead.');
        }

        $previousStatus = (string) $invoice->status;

        DB::transaction(function () use ($invoice, $previousStatus, $reason) {
            $invoice->updateMeta([
                'voided_at'   => now()->toIso8601String(),
                'void_reason' => $reason,
                'voided_from' => $previousStatus,
            ]);

            // Saving through the model runs InvoiceObserver: InvoiceStatusChanged and
            // InvoiceVoided (after commit), and the revenue lifecycle's reversal.
            // Credit used on it goes back to its customer
            if (CreditApplication::ready()) {
                CreditApplication::where('invoice_uuid', $invoice->uuid)->get()->each->delete();
            }
            $invoice->status = 'void';
            $invoice->save();
        });

        return $invoice->fresh(['customer', 'items', 'template']) ?? $invoice;
    }

    /**
     * Automatically send newly-created invoices when enabled in Invoice Settings.
     * Send failures are logged and never abort invoice creation.
     */
    public function autoSendOnCreation(Invoice $invoice): Invoice
    {
        $settings = Setting::lookupCompany('ledger.invoice-settings', []);
        if (!is_array($settings) || !data_get($settings, 'auto_send_on_creation', false)) {
            return $invoice;
        }

        $originalStatus = $invoice->status;
        $originalSentAt = $invoice->sent_at;

        try {
            return $this->send($invoice);
        } catch (\Throwable $e) {
            $attemptedStatus  = $invoice->status;
            $invoice->status  = $originalStatus;
            $invoice->sent_at = $originalSentAt;
            $invoice->saveQuietly();

            // If the send got as far as marking the invoice sent, listeners heard that: tell
            // them it is back in the status it had.
            InvoiceEvents::statusChanged($invoice, $attemptedStatus, 'send_failed');

            Log::channel('ledger')->warning('[Ledger] Invoice auto-send on creation failed.', [
                'invoice_uuid' => $invoice->uuid,
                'error'        => $e->getMessage(),
            ]);

            return $invoice->fresh(['customer', 'items', 'template']);
        }
    }

    /**
     * Resolve the best customer email available on the invoice customer model.
     */
    protected function customerEmail(Invoice $invoice): ?string
    {
        $customer = $invoice->customer;
        if (!$customer) {
            return null;
        }

        return $customer->email
            ?? $customer->contact_email
            ?? $customer->billing_email
            ?? null;
    }

    /**
     * Create invoice line items from a FleetOps order.
     *
     * Resolution order for line items:
     *   1. Order payload entities (goods being transported) — each entity becomes a line item.
     *   2. Order meta `items` array — storefront-style line items stored in meta.
     *   3. Fallback — a single summary line item using the order's total from meta.
     *
     * Delivery fee and service fees stored in order meta are added as separate line items
     * so the invoice accurately reflects the full charge breakdown.
     */
    protected function createItemsFromOrder(Invoice $invoice, Order $order): void
    {
        $this->createLines($invoice, $this->linesFromOrder($order));
    }

    /** @return array<int, array<string, mixed>> what an order's own goods and fees are charged as */
    protected function linesFromOrder(Order $order): array
    {
        $lines = [];

        // --- Strategy 1: Order payload entities (FleetOps native) ---
        // Each entity in the order payload represents a physical item being transported.
        if ($order->relationLoaded('payload') || $order->payload) {
            $payload = $order->payload;
            if ($payload && $payload->entities && $payload->entities->isNotEmpty()) {
                foreach ($payload->entities as $entity) {
                    $unitPrice = (int) ($entity->price ?? $entity->getMeta('price', 0));
                    $quantity  = (int) ($entity->qty ?? $entity->getMeta('qty', 1));
                    $quantity  = max(1, $quantity);

                    $lines[] = [
                        'description'  => $entity->name ?? $entity->description ?? "Item from order {$order->public_id}",
                        'quantity'     => $quantity,
                        'unit_price'   => $unitPrice,
                        'amount'       => $unitPrice * $quantity,
                        'tax_rate'     => 0,
                        'tax_amount'   => 0,
                    ];
                }
            }
        }

        // --- Strategy 2: Order meta `items` array (storefront-style) ---
        // Storefront orders store line items as a JSON array in order meta.
        if (!$lines) {
            $metaItems = $order->getMeta('items', []);
            if (is_array($metaItems) && count($metaItems) > 0) {
                foreach ($metaItems as $item) {
                    $unitPrice = (int) ($item['price'] ?? $item['unit_price'] ?? 0);
                    $quantity  = (int) ($item['quantity'] ?? $item['qty'] ?? 1);
                    $quantity  = max(1, $quantity);

                    $lines[] = [
                        'description'  => $item['name'] ?? $item['description'] ?? 'Order item',
                        'quantity'     => $quantity,
                        'unit_price'   => $unitPrice,
                        'amount'       => $unitPrice * $quantity,
                        'tax_rate'     => (int) ($item['tax_rate'] ?? 0),
                        'tax_amount'   => (int) ($item['tax_amount'] ?? 0),
                    ];
                }
            }
        }

        // --- Strategy 3: Fallback — single summary line item ---
        // If no structured items could be resolved, create a single line item
        // representing the order total so the invoice is never empty.
        if (!$lines) {
            $total = (int) $order->getMeta('total', 0);

            $lines[] = [
                'description'  => 'Delivery service — Order ' . OrderBilling::label($order),
                'quantity'     => 1,
                'unit_price'   => $total,
                'amount'       => $total,
                'tax_rate'     => 0,
                'tax_amount'   => 0,
            ];
        }

        // --- Delivery fee line item ---
        // Add a separate line item for the delivery fee if present in order meta.
        $deliveryFee = (int) $order->getMeta('delivery_fee', 0);
        if ($deliveryFee > 0) {
            $lines[] = [
                'description'  => 'Delivery fee',
                'quantity'     => 1,
                'unit_price'   => $deliveryFee,
                'amount'       => $deliveryFee,
                'tax_rate'     => 0,
                'tax_amount'   => 0,
            ];
        }

        // --- Service fee line item ---
        $serviceFee = (int) $order->getMeta('service_fee', 0);
        if ($serviceFee > 0) {
            $lines[] = [
                'description'  => 'Service fee',
                'quantity'     => 1,
                'unit_price'   => $serviceFee,
                'amount'       => $serviceFee,
                'tax_rate'     => 0,
                'tax_amount'   => 0,
            ];
        }

        return $lines;
    }

    /** Puts lines on an invoice, each under the order it is for when one is given. */
    protected function createLines(Invoice $invoice, array $lines, ?string $orderUuid = null): void
    {
        foreach ($lines as $line) {
            InvoiceItem::create(['invoice_uuid' => $invoice->uuid] + $line + ($orderUuid ? ['order_uuid' => $orderUuid] : []));
        }
    }

    /**
     * Create invoice line items from a Fleet-Ops PurchaseRate / ServiceQuote.
     *
     * Resolution order:
     *   1. ServiceQuote items (base fee, distance fee, COD fee, etc.) — each
     *      ServiceQuoteItem becomes its own line item with the correct amount.
     *   2. Fallback — a single summary line item using serviceQuote->amount when
     *      no structured items are available.
     *
     * All amounts are already stored in the smallest currency unit (cents) by
     * Fleet-Ops, so no conversion is needed.
     */
    protected function createItemsFromPurchaseRate(Invoice $invoice, object $purchaseRate, Order $order): void
    {
        $this->createLines($invoice, $this->linesFromPurchaseRate($purchaseRate, $order));
    }

    /** @return array<int, array<string, mixed>> what an order's service quote charges */
    protected function linesFromPurchaseRate(object $purchaseRate, Order $order): array
    {
        // Ensure the serviceQuote and its items are loaded.
        if (!$purchaseRate->relationLoaded('serviceQuote')) {
            $purchaseRate->load('serviceQuote.items');
        } elseif ($purchaseRate->serviceQuote && !$purchaseRate->serviceQuote->relationLoaded('items')) {
            $purchaseRate->serviceQuote->load('items');
        }

        $serviceQuote = $purchaseRate->serviceQuote;
        $lines        = [];

        // --- Strategy 1: ServiceQuote line items ---
        if ($serviceQuote && $serviceQuote->items && $serviceQuote->items->isNotEmpty()) {
            foreach ($serviceQuote->items as $item) {
                // ServiceQuoteItem stores amount in cents (smallest currency unit).
                $amount = (int) $item->amount;

                $lines[] = [
                    'description'  => $item->details ?? $item->code ?? 'Service charge',
                    'quantity'     => 1,
                    'unit_price'   => $amount,
                    'amount'       => $amount,
                    'tax_rate'     => 0,
                    'tax_amount'   => 0,
                ];
            }
        }

        // --- Strategy 2: ServiceQuote total as a single summary line ---
        // Used when the quote has no individual items (e.g. flat-rate quotes).
        if (!$lines && $serviceQuote) {
            // serviceQuote->amount is the virtual attribute that reads from
            // the serviceQuote's own `amount` column — already in cents.
            $total = (int) ($serviceQuote->amount ?? 0);

            $lines[] = [
                'description'  => 'Delivery service — Order ' . OrderBilling::label($order),
                'quantity'     => 1,
                'unit_price'   => $total,
                'amount'       => $total,
                'tax_rate'     => 0,
                'tax_amount'   => 0,
            ];
        }

        // --- Strategy 3: Absolute fallback ---
        // If neither the quote nor its items could be resolved, fall back to the
        // generic order-based item creation so the invoice is never empty.
        return $lines ?: $this->linesFromOrder($order);
    }

    /**
     * Record a payment against an invoice.
     *
     * Creates the double-entry journal entry (Debit Cash, Credit Accounts Receivable)
     * and updates the invoice's paid amount, balance, and status accordingly.
     *
     * The money is debited to the default Cash account unless `$options['debit_account']` names
     * the account it was received into (cash on delivery a driver collected, for example).
     *
     * Options this method reads (the rest go to the journal entry):
     *   - `payment_method`, `reference`
     *   - `paid_at`: when the money was received, if not now. It dates the transaction, the
     *     journal entry (unless `entry_date` says otherwise) and, when the payment settles the
     *     invoice, the invoice's `paid_at`.
     *   - `origin`: who recorded it (`manual` by default; `gateway`, `driver-cash`, `public`, or the
     *     key of another system). Kept in the transaction's meta and passed to
     *     `InvoicePaymentRecorded`, so a listener that sends payments to that system can skip its own.
     *   - `transaction_meta`: extra meta for the transaction (an id in another system, for example).
     *
     * @param int $amount Amount in smallest currency unit (e.g. cents).
     */
    public function recordPayment(Invoice $invoice, int $amount, array $options = []): Invoice
    {
        return DB::transaction(function () use ($invoice, $amount, $options) {
            $cashAccount = data_get($options, 'debit_account') instanceof Account ? $options['debit_account'] : $this->getCashAccount($invoice->company_uuid);
            $paidAt      = $this->paymentDate($options);
            $origin      = (string) (data_get($options, 'origin') ?: 'manual');
            $meta        = array_merge((array) data_get($options, 'transaction_meta', []), ['origin' => $origin]);
            unset($options['debit_account'], $options['paid_at'], $options['origin'], $options['transaction_meta']);
            $arAccount   = $this->getAccountsReceivableAccount($invoice->company_uuid);

            // Create the authoritative Transaction record first so it appears in the Transactions list.
            // direction = 'credit' — money flows IN to the company (a receipt, not a disbursement).
            // payment_method and reference are forwarded from the controller options if provided.
            $paymentMethod = data_get($options, 'payment_method', 'manual');
            $reference     = data_get($options, 'reference');
            $transaction   = Transaction::create([
                'company_uuid'       => $invoice->company_uuid,
                'owner_uuid'         => $invoice->customer_uuid,
                'owner_type'         => $invoice->customer_type,
                'customer_uuid'      => $invoice->customer_uuid,
                'customer_type'      => $invoice->customer_type,
                // Payer = the customer settling the invoice
                'payer_uuid'         => $invoice->customer_uuid,
                'payer_type'         => $invoice->customer_type,
                // Payee = the company receiving the funds
                'payee_uuid'         => $invoice->company_uuid,
                'payee_type'         => \Fleetbase\Models\Company::class,
                'amount'             => $amount,
                'net_amount'         => $amount,
                'currency'           => $invoice->currency ?? 'USD',
                'description'        => "Payment for invoice {$invoice->number}",
                'type'               => 'invoice_payment',
                // credit = inbound money (company receives funds from the customer)
                'direction'          => 'credit',
                'status'             => Transaction::STATUS_SUCCESS,
                'settlement_status'  => Transaction::SETTLEMENT_STATUS_PAID,
                'payment_method'     => $paymentMethod,
                'reference'          => $reference,
                'settled_at'         => $paidAt,
                'settled_amount'     => $amount,
                'settled_currency'   => $invoice->currency ?? 'USD',
                'subject_uuid'       => $invoice->uuid,
                'subject_type'       => Invoice::class,
                'context_uuid'       => $invoice->uuid,
                'context_type'       => Invoice::class,
                'meta'               => $meta,
            ]);

            // DEBIT Cash (asset increases — money received), CREDIT Accounts Receivable (asset decreases — AR settled)
            $this->ledgerService->createJournalEntry(
                $cashAccount,
                $arAccount,
                $amount,
                "Payment for invoice {$invoice->number}",
                array_merge(['entry_date' => $paidAt], $options, [
                    'company_uuid'     => $invoice->company_uuid,
                    'currency'         => $invoice->currency,
                    'type'             => 'invoice_payment',
                    'transaction_uuid' => $transaction->uuid,
                    'subject_uuid'     => $invoice->uuid,
                    'subject_type'     => Invoice::class,
                ])
            );

            // Update invoice payment tracking
            $invoice->amount_paid += $amount;
            $invoice->balance      = $invoice->total_amount - $invoice->amount_paid - $invoice->creditApplied();

            if ($invoice->balance <= 0) {
                $invoice->markAsPaid($paidAt);
            } elseif ($invoice->amount_paid > 0) {
                $invoice->status = 'partial';
            }

            // Link the transaction to the invoice on first payment
            if (!$invoice->transaction_uuid) {
                $invoice->transaction_uuid = $transaction->uuid;
            }

            $invoice->save();

            // Every payment, in full or in part (InvoicePaid only covers the one that settles it).
            event(new InvoicePaymentRecorded($invoice, $transaction, $origin));

            return $invoice;
        });
    }

    /**
     * When a payment was received: its `paid_at` option, else now.
     */
    protected function paymentDate(array $options): Carbon
    {
        $paidAt = data_get($options, 'paid_at');

        return $paidAt ? Carbon::parse($paidAt) : Carbon::now();
    }

    /**
     * Get or create the default cash account for a company.
     */
    protected function getCashAccount(string $companyUuid): Account
    {
        return Account::updateOrCreate(
            [
                'company_uuid' => $companyUuid,
                'code'         => 'CASH-DEFAULT',
            ],
            [
                'name'              => 'Cash',
                'type'              => 'asset',
                'description'       => 'Default cash account',
                'is_system_account' => true,
                'status'            => 'active',
            ]
        );
    }

    /**
     * Get or create the default accounts receivable account for a company.
     */
    protected function getAccountsReceivableAccount(string $companyUuid): Account
    {
        return Account::updateOrCreate(
            [
                'company_uuid' => $companyUuid,
                'code'         => 'AR-DEFAULT',
            ],
            [
                'name'              => 'Accounts Receivable',
                'type'              => 'asset',
                'description'       => 'Default accounts receivable account',
                'is_system_account' => true,
                'status'            => 'active',
            ]
        );
    }

    /**
     * Get or create the default revenue account for a company.
     */
    protected function getRevenueAccount(string $companyUuid): Account
    {
        return Account::updateOrCreate(
            [
                'company_uuid' => $companyUuid,
                'code'         => 'REV-DEFAULT',
            ],
            [
                'name'              => 'Sales Revenue',
                'type'              => Account::TYPE_REVENUE,
                'description'       => 'Default sales revenue account',
                'is_system_account' => true,
                'status'            => 'active',
            ]
        );
    }

    /**
     * Recognise revenue for an invoice.
     *
     * Creates a double-entry journal entry:
     *   DEBIT  Accounts Receivable  (asset increases — customer owes us)
     *   CREDIT Sales Revenue        (revenue increases — we earned it)
     *
     * This is the standard accrual-basis revenue recognition entry and is what
     * makes revenue appear in the Income Statement.
     */
    public function recogniseRevenue(Invoice $invoice): void
    {
        if ($invoice->total_amount <= 0) {
            return;
        }

        $arAccount      = $this->getAccountsReceivableAccount($invoice->company_uuid);
        $revenueAccount = $this->getRevenueAccount($invoice->company_uuid);

        $this->ledgerService->createJournalEntry(
            $arAccount,
            $revenueAccount,
            (int) $invoice->total_amount,
            "Revenue recognition for invoice {$invoice->number}",
            [
                'company_uuid' => $invoice->company_uuid,
                'currency'     => $invoice->currency,
                'journal_type' => 'revenue_recognition',
                'meta'         => [
                    'invoice_uuid'  => $invoice->uuid,
                    'subject_uuid'  => $invoice->uuid,
                    'subject_type'  => Invoice::class,
                ],
            ]
        );
    }
}
