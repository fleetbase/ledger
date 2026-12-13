<?php

namespace Fleetbase\Ledger\Accounting\Contracts;

use Fleetbase\Ledger\Accounting\DTO\AuthorizationResult;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Illuminate\Database\Eloquent\Model;

/**
 * An accounting system Ledger can sync with (Xero, QuickBooks Online, ...).
 *
 * An extension implements this once and registers it from its service provider:
 *
 *     $this->app->afterResolving(AccountingProviderRegistry::class, function (AccountingProviderRegistry $registry) {
 *         $registry->register('xero', XeroProvider::class);
 *     });
 *
 * Ledger owns everything around it: the connection and its tokens, the queue and its retries,
 * the mapping and log screens. The provider only talks to its own API. Amounts it is handed are
 * integers in the currency's smallest unit; it converts them for its API.
 *
 * `Fleetbase\Ledger\Accounting\AbstractAccountingProvider` implements the optional parts.
 */
interface AccountingProvider
{
    // -- Identity ---------------------------------------------------------------------------

    /** The key it is registered under and stored with: lowercase, no spaces (`xero`). */
    public function key(): string;

    /** The name people see (`Xero`). */
    public function label(): string;

    /**
     * What it can do, by capability constant in `Capability` => true. A missing one is false.
     *
     * @return array<string, bool>
     */
    public function capabilities(): array;

    /**
     * The app credentials a self-hosted instance's administrator enters, for the admin screen:
     * `[['key' => 'client_id', 'label' => 'Client ID', 'secret' => false], ...]`.
     *
     * @return array<int, array{key: string, label: string, secret?: bool, help?: string}>
     */
    public function credentialFields(): array;

    /** Whether the app credentials it needs exist (from the environment or the admin screen). */
    public function isConfigured(): bool;

    // -- Connection -------------------------------------------------------------------------

    /** The URL the user's browser is sent to, to authorise. `$state` must come back unchanged. */
    public function authorizeUrl(string $state, string $redirectUri): string;

    /**
     * Exchange what the provider sent to the callback for tokens, and list the organisations the
     * authorisation covers.
     *
     * @param array<string, mixed> $query the callback's query parameters
     *
     * @throws \Throwable when the provider refused or the exchange failed; the message is shown to the user
     */
    public function handleCallback(array $query, string $redirectUri): AuthorizationResult;

    /** Get a new token set from the credential's refresh token. Ledger stores what is returned. */
    public function refresh(AccountingCredential $credential): TokenSet;

    /** Tell the provider the connection is over (revoke, or remove the organisation). */
    public function disconnect(AccountingConnection $connection): void;

    // -- Reference data ---------------------------------------------------------------------

    /**
     * The provider's list of one kind (`ReferenceKind`), for the mapping screens.
     *
     * @return \Fleetbase\Ledger\Accounting\DTO\ReferenceItem[]
     */
    public function fetchReferenceData(AccountingConnection $connection, string $kind): array;

    // -- Push -------------------------------------------------------------------------------

    /**
     * Find or create the customer in the accounting system.
     *
     * @param Model               $customer the invoice's customer (a Fleet-Ops contact or vendor)
     * @param AccountingLink|null $link     the existing link, when it was sent before
     */
    public function pushContact(AccountingConnection $connection, Model $customer, ?AccountingLink $link = null): PushResult;

    /**
     * Create the invoice, or update it when `$link` says it is already there.
     *
     * @param AccountingLink      $contact the invoice customer's link (always synced first)
     * @param AccountingLink|null $link    the invoice's own link, when it was sent before
     */
    public function pushInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $contact, ?AccountingLink $link = null): PushResult;

    /** Void (or delete, for a draft) an invoice that was sent before. */
    public function voidInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $link): PushResult;

    /**
     * Record a payment taken in Ledger against an invoice that is already there.
     *
     * @param Transaction    $payment     the payment's transaction (amount, settled_at, payment_method, reference)
     * @param AccountingLink $invoiceLink the invoice's link
     */
    public function pushPayment(AccountingConnection $connection, Transaction $payment, Invoice $invoice, AccountingLink $invoiceLink): PushResult;

    // -- Pull -------------------------------------------------------------------------------

    /**
     * Payments recorded in the accounting system since a time. Ledger matches them to linked
     * invoices and records the new ones; the provider only reports them.
     *
     * @return \Fleetbase\Ledger\Accounting\DTO\PulledPayment[]
     */
    public function pullPayments(AccountingConnection $connection, ?\DateTimeInterface $since = null): array;

    // -- Errors and links -------------------------------------------------------------------

    /** Say what kind of failure this is, so the queue knows whether to retry, wait, hold or stop. */
    public function classify(\Throwable $exception): SyncError;

    /** The record's page in the accounting system, when the link's stored URL is not enough. */
    public function deepLink(AccountingConnection $connection, AccountingLink $link): ?string;
}
