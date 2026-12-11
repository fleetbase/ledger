<?php

namespace Fleetbase\Ledger\Accounting;

use Fleetbase\Ledger\Accounting\Contracts\AccountingProvider;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Illuminate\Database\Eloquent\Model;

/**
 * The parts of a provider that have a sensible default: a provider extends this and writes the
 * rest. Anything it does not support refuses with a "give up" error, which the queue records
 * and does not retry.
 */
abstract class AbstractAccountingProvider implements AccountingProvider
{
    public function capabilities(): array
    {
        return [];
    }

    public function credentialFields(): array
    {
        return [];
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function disconnect(AccountingConnection $connection): void
    {
    }

    public function fetchReferenceData(AccountingConnection $connection, string $kind): array
    {
        return [];
    }

    public function pushContact(AccountingConnection $connection, Model $customer, ?AccountingLink $link = null): PushResult
    {
        throw $this->unsupported('customers');
    }

    public function pushInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $contact, ?AccountingLink $link = null): PushResult
    {
        throw $this->unsupported('invoices');
    }

    public function voidInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $link): PushResult
    {
        throw $this->unsupported('voiding invoices');
    }

    public function pushPayment(AccountingConnection $connection, Transaction $payment, Invoice $invoice, AccountingLink $invoiceLink): PushResult
    {
        throw $this->unsupported('payments');
    }

    public function pullPayments(AccountingConnection $connection, ?\DateTimeInterface $since = null): array
    {
        return [];
    }

    public function classify(\Throwable $exception): SyncError
    {
        return SyncError::retry($exception->getMessage() ?: class_basename($exception));
    }

    public function deepLink(AccountingConnection $connection, AccountingLink $link): ?string
    {
        return $link->external_url;
    }

    protected function unsupported(string $what): AccountingSyncException
    {
        return AccountingSyncException::giveUp($this->label() . ' sync does not support ' . $what . '.', 'unsupported');
    }
}
