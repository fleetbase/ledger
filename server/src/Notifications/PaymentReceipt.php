<?php

namespace Fleetbase\Ledger\Notifications;

use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Support\InvoicePdf;
use Fleetbase\Models\Company;
use Fleetbase\Support\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** Tells a customer their payment arrived, and what is left of the invoice. */
class PaymentReceipt extends Notification implements ShouldQueue
{
    use Queueable;

    protected ?Company $company = null;

    /** @param array $payment `paid_at`, `method` and `reference`, each if known */
    public function __construct(protected Invoice $invoice, protected int $amount, protected array $payment = [])
    {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $number   = $this->invoice->number ?: $this->invoice->public_id;
        $currency = $this->invoice->currency;
        $balance  = (int) $this->invoice->balance;
        $paidAt   = data_get($this->payment, 'paid_at');
        $method   = str_replace('_', ' ', (string) data_get($this->payment, 'method'));

        $mail = (new MailMessage())
            ->from(config('mail.from.address'), $this->companyName())
            ->subject("Receipt for invoice {$number} from {$this->companyName()}")
            ->view('ledger::mail.notice', [
                'companyName'    => $this->companyName(),
                'companyLogoUrl' => $this->company()?->logo_url,
                'kind'           => 'Receipt',
                'title'          => $this->money($this->amount, $currency) . ' received',
                'text'           => 'Thank you. ' . ($balance > 0 ? "Your payment for invoice {$number} arrived." : "Your payment for invoice {$number} arrived, and it is paid in full."),
                'columns'        => [],
                'facts'          => array_filter([
                    'Invoice'      => $number,
                    'Received on'  => $paidAt ? Carbon::parse($paidAt)->format('j M Y') : null,
                    'Paid by'      => $method && $method !== 'manual' ? ucfirst($method) : null,
                    'Reference'    => data_get($this->payment, 'reference'),
                    'Left to pay'  => $this->money($balance, $currency),
                ]),
                'button' => ['View invoice', Utils::consoleUrl('~/invoice', ['id' => $this->invoice->public_id])],
            ]);

        try {
            $mail->attachData(InvoicePdf::make($this->invoice)->output(), InvoicePdf::filename($this->invoice), ['mime' => 'application/pdf']);
        } catch (\Throwable $e) {
            // The email has a button to the same invoice, so it goes without the file.
            report($e);
        }

        return $mail;
    }

    protected function companyName(): string
    {
        return $this->company()?->name ?: 'Your service provider';
    }

    protected function company(): ?Company
    {
        return $this->company ??= Company::where('uuid', $this->invoice->company_uuid)->first();
    }

    protected function money($amount, ?string $currency): string
    {
        // As an invoice's own email writes it
        return strtoupper((string) ($currency ?: 'USD')) . ' ' . number_format(((int) $amount) / 100, 2);
    }
}
