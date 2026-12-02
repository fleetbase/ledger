<?php

namespace Fleetbase\Ledger\Notifications;

use Fleetbase\Support\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells dispatch a driver holds more cash than the organisation allows (Ledger › Settings ›
 * Payment Settings › Driver cash, "When a driver goes over: Tell dispatch"). Sent once each
 * time the driver goes over. The people it reaches are chosen in the console's notification
 * settings.
 */
class DriverCashLimitReached extends Notification implements ShouldQueue
{
    use Queueable;

    public static string $name        = 'Driver Over Cash Limit';
    public static string $description = 'Notify when a driver holds more cash on delivery than the organisation allows.';
    public static string $package     = 'ledger';

    /**
     * @param mixed $driver  a Fleet-Ops driver
     * @param array $context holding, limit, currency, stop_cod_offers
     */
    public function __construct(public $driver, public array $context = [])
    {
    }

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject(($this->driver->name ?? 'A driver') . ' is over the cash limit')
            ->line($this->sentence())
            ->line($this->consequence());
    }

    public function toArray($notifiable): array
    {
        return [
            'event'       => 'driver.cash_limit_reached',
            'driver_id'   => $this->driver->public_id ?? null,
            'driver_uuid' => $this->driver->uuid ?? null,
            'context'     => $this->context,
            'message'     => $this->sentence() . ' ' . $this->consequence(),
        ];
    }

    protected function sentence(): string
    {
        $currency = $this->context['currency'] ?? 'USD';
        $name     = $this->driver->name ?? $this->driver->public_id ?? 'A driver';

        return $name . ' holds ' . Utils::moneyFormat((int) ($this->context['holding'] ?? 0), $currency) . ', over the ' . Utils::moneyFormat((int) ($this->context['limit'] ?? 0), $currency) . ' limit.';
    }

    protected function consequence(): string
    {
        return !empty($this->context['stop_cod_offers'])
            ? 'New cash-on-delivery orders are not offered to them until they hand in.'
            : 'Ask them to hand in at the depot.';
    }
}
