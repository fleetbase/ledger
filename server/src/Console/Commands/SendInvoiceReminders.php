<?php

namespace Fleetbase\Ledger\Console\Commands;

use Carbon\Carbon;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceActivity;
use Fleetbase\Ledger\Services\InvoiceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Reminds customers of invoices they have not paid: before the due date, on it and after it. Only
 * for invoices that ask for it, or of a company that turned it on: it is off until then.
 */
class SendInvoiceReminders extends Command
{
    /** Days from the due date. */
    public const DAYS = [-3, 0, 7];

    protected $signature = 'ledger:send-invoice-reminders';

    protected $description = 'Emails customers about unpaid invoices that are followed by automatic reminders';

    public function handle(InvoiceService $invoices): int
    {
        $sent = 0;
        foreach (self::DAYS as $days) {
            Invoice::query()
                ->whereIn('status', Invoice::OPEN_STATUSES)
                ->whereNotNull('sent_at')
                ->where('balance', '>', 0)
                ->whereDate('due_date', Carbon::now()->subDays($days)->toDateString())
                ->with('customer')
                ->get()
                ->each(function (Invoice $invoice) use ($invoices, &$sent) {
                    if (!$invoice->isFollowedByReminders() || $this->wasEmailedToday($invoice)) {
                        return;
                    }
                    try {
                        $invoices->send($invoice);
                        $sent++;
                    } catch (\Throwable $e) {
                        // One without an address does not keep the others from theirs.
                        Log::channel('ledger')->warning('[Ledger] Invoice reminder was not sent.', ['invoice' => $invoice->uuid, 'error' => $e->getMessage()]);
                    }
                });
        }

        $this->info("Sent {$sent} invoice reminders.");

        return self::SUCCESS;
    }

    private function wasEmailedToday(Invoice $invoice): bool
    {
        return InvoiceActivity::where('invoice_uuid', $invoice->uuid)
            ->whereIn('event', [InvoiceActivity::SENT, InvoiceActivity::REMINDED])
            ->where('created_at', '>=', Carbon::now()->startOfDay())
            ->exists();
    }
}
