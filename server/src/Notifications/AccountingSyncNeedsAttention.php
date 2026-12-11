<?php

namespace Fleetbase\Ledger\Notifications;

use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Support\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the people who look after the books that an accounting sync connection needs a person:
 * it has to be reconnected, or records have started failing. Sent at most once a day per
 * connection. The people it reaches are chosen in the console's notification settings.
 */
class AccountingSyncNeedsAttention extends Notification implements ShouldQueue
{
    use Queueable;

    /** The provider stopped accepting the tokens: nothing syncs until someone connects again. */
    public const REASON_RECONNECT = 'needs_reconnect';
    /** A record could not be sent and will not be retried by itself. */
    public const REASON_FAILING = 'records_failing';

    public static string $name        = 'Accounting Sync Needs Attention';
    public static string $description = 'Notify when an accounting sync connection needs reconnecting or records start failing.';
    public static string $package     = 'ledger';

    /**
     * @param AccountingConnection $accountingConnection the connection that needs a look (not `$connection`:
     *                                                   that name is the queue connection of a queued notification)
     * @param array                $context              reason, message, provider (its label)
     */
    public function __construct(public AccountingConnection $accountingConnection, public array $context = [])
    {
    }

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject($this->subject())
            ->line($this->sentence())
            ->action('Open Accounting sync', Utils::consoleUrl(ConnectionManager::DEFAULT_REDIRECT));
    }

    public function toArray($notifiable): array
    {
        return [
            'event'         => 'accounting_sync.needs_attention',
            'connection_id' => $this->accountingConnection->public_id,
            'provider'      => $this->accountingConnection->provider,
            'reason'        => $this->reason(),
            'message'       => $this->sentence(),
        ];
    }

    protected function reason(): string
    {
        return ($this->context['reason'] ?? null) === static::REASON_RECONNECT ? static::REASON_RECONNECT : static::REASON_FAILING;
    }

    protected function label(): string
    {
        return (string) ($this->context['provider'] ?? $this->accountingConnection->provider);
    }

    protected function subject(): string
    {
        return $this->reason() === static::REASON_RECONNECT
            ? $this->label() . ' needs reconnecting'
            : 'Records are failing to sync to ' . $this->label();
    }

    protected function sentence(): string
    {
        $organisation = $this->accountingConnection->external_name ? ' (' . $this->accountingConnection->external_name . ')' : '';
        $detail       = trim((string) ($this->context['message'] ?? ''));
        $lead         = $this->reason() === static::REASON_RECONNECT
            ? 'The connection to ' . $this->label() . $organisation . ' has stopped working and nothing is syncing. Connect it again to carry on.'
            : 'A record could not be sent to ' . $this->label() . $organisation . '. Open the sync log to see why and retry.';

        return $detail === '' ? $lead : $lead . ' ' . $detail;
    }
}
