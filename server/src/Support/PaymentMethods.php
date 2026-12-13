<?php

namespace Fleetbase\Ledger\Support;

/**
 * The ways a payment recorded by hand can have been made: what the console's Record Payment
 * form offers, and what `payment_method` holds on the payment's transaction.
 *
 * An extension adds its own from its service provider's `boot()`:
 *
 *     PaymentMethods::register('mobile_money', 'Mobile Money', ['icon' => 'mobile-screen']);
 *
 * Payment gateways are not listed here: a gateway payment records its own method.
 */
class PaymentMethods
{
    /**
     * The methods Ledger ships with, in the order the form lists them.
     */
    protected const DEFAULTS = [
        'bank_transfer' => 'Bank Transfer',
        'cash'          => 'Cash',
        'cheque'        => 'Cheque',
        'credit_card'   => 'Credit Card',
        'debit_card'    => 'Debit Card',
        'paypal'        => 'PayPal',
        'stripe'        => 'Stripe',
        'other'         => 'Other',
    ];

    /**
     * Methods registered by extensions, by key.
     *
     * @var array<string, array{key: string, label: string, icon: ?string, description: ?string}>
     */
    protected static array $registered = [];

    /**
     * Add a payment method, or replace the label of one that exists.
     *
     * @param string $key     what `payment_method` will hold, e.g. `mobile_money`
     * @param string $label   what the form shows
     * @param array  $options `icon` and `description`, both optional
     */
    public static function register(string $key, string $label, array $options = []): void
    {
        static::$registered[$key] = static::entry($key, $label, $options);
    }

    /**
     * Remove a method an extension registered. Ledger's own stay.
     */
    public static function forget(string $key): void
    {
        unset(static::$registered[$key]);
    }

    public static function has(string $key): bool
    {
        return isset(static::$registered[$key]) || isset(static::DEFAULTS[$key]);
    }

    /**
     * The label for a method, or the key made readable when nothing registered it.
     */
    public static function label(string $key): string
    {
        return static::all()[$key]['label'] ?? ucwords(str_replace(['_', '-'], ' ', $key));
    }

    /**
     * Every method, by key: Ledger's own first, with `other` kept last.
     *
     * @return array<string, array{key: string, label: string, icon: ?string, description: ?string}>
     */
    public static function all(): array
    {
        $methods = [];
        foreach (static::DEFAULTS as $key => $label) {
            $methods[$key] = static::entry($key, $label);
        }

        $methods = array_merge($methods, static::$registered);

        if (isset($methods['other'])) {
            $other = $methods['other'];
            unset($methods['other']);
            $methods['other'] = $other;
        }

        return $methods;
    }

    /**
     * @return array{key: string, label: string, icon: ?string, description: ?string}
     */
    protected static function entry(string $key, string $label, array $options = []): array
    {
        return [
            'key'         => $key,
            'label'       => $label,
            'icon'        => $options['icon'] ?? null,
            'description' => $options['description'] ?? null,
        ];
    }
}
