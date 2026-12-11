<?php

namespace Fleetbase\Ledger;

use Fleetbase\Ledger\Contracts\GatewayDriverInterface;
use Fleetbase\Ledger\Gateways\CashDriver;
use Fleetbase\Ledger\Gateways\QPayDriver;
use Fleetbase\Ledger\Gateways\StripeDriver;
use Fleetbase\Ledger\Gateways\TalerDriver;
use Fleetbase\Ledger\Models\Gateway;
use Fleetbase\Support\Utils;
use Illuminate\Support\Manager;

/**
 * PaymentGatewayManager.
 *
 * The central orchestrator for all payment gateway operations.
 * Extends Laravel's Manager class to provide a unified, driver-based API
 * for working with multiple payment gateways.
 *
 * Usage:
 *   // Resolve a driver by gateway UUID or driver code:
 *   $driver = $manager->gateway('stripe');
 *   $driver = $manager->gateway($gatewayUuid);
 *
 *   // Use the driver:
 *   $response = $driver->purchase($purchaseRequest);
 *
 * Extensions add a gateway from their service provider. The driver then shows in the
 * console's gateway catalogue with its own config form, and takes webhooks at
 * /ledger/webhooks/{code}:
 *
 *   $this->callAfterResolving(PaymentGatewayManager::class, function (PaymentGatewayManager $manager) {
 *       $manager->extend('paypal', fn ($app) => $app->make(\MyCompany\PaypalDriver::class));
 *   });
 */
class PaymentGatewayManager extends Manager
{
    /**
     * The optional diagnostic methods a driver may implement, keyed by the console action
     * (and the POST gateways/{id}/<action> endpoint) that calls each one.
     *
     * @var array<string, string>
     */
    public const DIAGNOSTIC_ACTIONS = [
        'test-credentials'  => 'testCredentials',
        'register-webhook'  => 'registerWebhook',
        'create-test-order' => 'createTestOrder',
    ];

    /**
     * Resolve and initialize a gateway driver from a persisted Gateway model.
     *
     * Accepts either a Gateway UUID, a public_id (e.g., 'gateway_abc123'),
     * or a driver code (e.g., 'stripe'). The resolved driver is initialized
     * with the decrypted configuration from the Gateway model.
     *
     * @param string $gatewayIdentifier UUID, public_id, or driver code
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException if no active gateway is found
     */
    public function gateway(string $gatewayIdentifier): GatewayDriverInterface
    {
        $companyUuid = session('company');

        $gateway = Gateway::query()
            ->when($companyUuid, fn ($q) => $q->where('company_uuid', $companyUuid))
            ->where(function ($q) use ($gatewayIdentifier) {
                $q->where('uuid', $gatewayIdentifier)
                  ->orWhere('public_id', $gatewayIdentifier)
                  ->orWhere('driver', $gatewayIdentifier);
            })
            ->where('status', 'active')
            ->firstOrFail();

        return $this->driver($gateway->driver)
                    ->initialize($gateway->decryptedConfig(), $gateway->is_sandbox);
    }

    /**
     * Resolve a driver by code without loading from the database.
     * Useful for webhook handling where the gateway is identified by URL segment.
     *
     * @param string $driverCode The driver code (e.g., 'stripe', 'qpay')
     */
    public function driverForWebhook(string $driverCode, string $companyUuid): GatewayDriverInterface
    {
        $gateway = Gateway::query()
            ->where('company_uuid', $companyUuid)
            ->where('driver', $driverCode)
            ->where('status', 'active')
            ->firstOrFail();

        return $this->driver($gateway->driver)
                    ->initialize($gateway->decryptedConfig(), $gateway->is_sandbox);
    }

    /**
     * Return a list of all registered driver codes.
     * Used by the /drivers endpoint to populate the gateway configuration UI.
     *
     * @return string[]
     */
    public function getRegisteredDriverCodes(): array
    {
        // Ledger's own, then the ones extensions added with extend().
        return array_values(array_unique(array_merge(['stripe', 'qpay', 'cash', 'taler'], array_keys($this->customCreators))));
    }

    /**
     * Return a list of all registered drivers with their metadata.
     * Used by the frontend to render the "Add Gateway" form dynamically.
     *
     * @return array<string, array>
     */
    public function getDriverManifest(): array
    {
        $manifest = [];

        foreach ($this->getRegisteredDriverCodes() as $code) {
            try {
                $driver       = $this->driver($code);
                $manifest[]   = [
                    'code'               => $driver->getCode(),
                    'name'               => $driver->getName(),
                    'capabilities'       => $driver->getCapabilities(),
                    'config_schema'      => static::normalizeConfigSchema($driver->getConfigSchema()),
                    'diagnostic_actions' => static::diagnosticActionsFor($driver),
                    'webhook_url'        => Utils::apiUrl('/ledger/webhooks/' . $driver->getCode()),
                ];
            } catch (\Throwable $e) {
                // Skip drivers that fail to instantiate
            }
        }

        return $manifest;
    }

    /**
     * The diagnostic actions the driver registered under this code implements, e.g.
     * ['test-credentials', 'register-webhook']. Empty when the driver cannot be resolved.
     *
     * @return string[]
     */
    public function getDiagnosticActions(string $driverCode): array
    {
        try {
            return static::diagnosticActionsFor($this->driver($driverCode));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The diagnostic actions a driver implements, in the order the console shows them.
     *
     * @return string[]
     */
    public static function diagnosticActionsFor(object $driver): array
    {
        return array_keys(array_filter(self::DIAGNOSTIC_ACTIONS, fn (string $method) => method_exists($driver, $method)));
    }

    /**
     * Give every config field a 'hint', the helper text the console shows under it. Drivers
     * written against the interface set 'hint'; a field that only sets 'description' keeps
     * it and gets the same text as its hint.
     *
     * @param array<int, array<string, mixed>> $schema
     *
     * @return array<int, array<string, mixed>>
     */
    public static function normalizeConfigSchema(array $schema): array
    {
        return array_map(function ($field) {
            if (is_array($field) && !isset($field['hint']) && isset($field['description'])) {
                $field['hint'] = $field['description'];
            }

            return $field;
        }, $schema);
    }

    /**
     * Return the default driver code.
     */
    public function getDefaultDriver(): string
    {
        return config('ledger.default_gateway', 'cash');
    }

    // -------------------------------------------------------------------------
    // Driver Factory Methods
    // -------------------------------------------------------------------------

    /**
     * Create the Stripe driver instance.
     */
    protected function createStripeDriver(): StripeDriver
    {
        return $this->container->make(StripeDriver::class);
    }

    /**
     * Create the QPay driver instance.
     */
    protected function createQpayDriver(): QPayDriver
    {
        return $this->container->make(QPayDriver::class);
    }

    /**
     * Create the Cash driver instance.
     */
    protected function createCashDriver(): CashDriver
    {
        return $this->container->make(CashDriver::class);
    }

    /**
     * Create the GNU Taler driver instance.
     */
    protected function createTalerDriver(): TalerDriver
    {
        return $this->container->make(TalerDriver::class);
    }
}
