<?php

namespace Fleetbase\Ledger\Notifications;

use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Models\Company;
use Fleetbase\Support\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/** Everything a customer still owes, one line for each invoice, each with a link to pay it. */
class CustomerStatement extends Notification implements ShouldQueue
{
    use Queueable;

    protected ?Company $company = null;

    /** @param Collection<int, Invoice> $invoices */
    public function __construct(protected Collection $invoices, protected ?string $message = null)
    {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        // Several currencies are never added up
        $totals = $this->invoices->groupBy('currency')->map(fn ($invoices, $currency) => $this->money($invoices->sum(fn ($invoice) => (int) $invoice->balance), $currency))->implode(' and ');

        return (new MailMessage())
            ->from(config('mail.from.address'), $this->companyName())
            ->subject("Your statement from {$this->companyName()}")
            ->view('ledger::mail.notice', [
                'companyName'    => $this->companyName(),
                'companyLogoUrl' => $this->company()?->logo_url,
                'kind'           => 'Statement, ' . now()->format('j M Y'),
                'title'          => "{$totals} to pay",
                'text'           => $this->message ?: 'These invoices are still open. If you have paid already, please ignore this.',
                'facts'          => [],
                'columns'        => ['Invoice', 'Issued', 'Due', 'Left to pay'],
                'rows'           => $this->invoices->map(fn (Invoice $invoice) => [
                    'url'     => Utils::consoleUrl('~/invoice', ['id' => $invoice->public_id]),
                    'is_late' => $invoice->due_date && $invoice->due_date->lt(now()->startOfDay()),
                    'cells'   => [$invoice->number ?: $invoice->public_id, $invoice->date?->format('j M Y') ?? '', $invoice->due_date?->format('j M Y') ?? '', $this->money($invoice->balance, $invoice->currency)],
                ])->values()->all(),
                'button' => null,
            ]);
    }

    protected function companyName(): string
    {
        return $this->company()?->name ?: 'Your service provider';
    }

    protected function company(): ?Company
    {
        return $this->company ??= Company::where('uuid', $this->invoices->first()?->company_uuid)->first();
    }

    protected function money($amount, ?string $currency): string
    {
        // As an invoice's own email writes it
        return strtoupper((string) ($currency ?: 'USD')) . ' ' . number_format(((int) $amount) / 100, 2);
    }
}
