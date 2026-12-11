<?php

namespace Fleetbase\Ledger\Accounting;

use Fleetbase\Ledger\Accounting\Contracts\AccountingProvider;
use Illuminate\Contracts\Container\Container;

/**
 * The accounting systems installed on this instance. A container singleton: an extension adds
 * its provider once the registry resolves, so the order packages load in does not matter.
 *
 *     $this->app->afterResolving(AccountingProviderRegistry::class, function (AccountingProviderRegistry $registry) {
 *         $registry->register('xero', XeroProvider::class);
 *     });
 */
class AccountingProviderRegistry
{
    /**
     * @var array<string, class-string<AccountingProvider>|AccountingProvider>
     */
    protected array $providers = [];

    public function __construct(protected Container $container)
    {
    }

    /**
     * Add a provider under its key. A class name is built by the container when first used.
     *
     * @param class-string<AccountingProvider>|AccountingProvider $provider
     *
     * @throws \InvalidArgumentException when the class does not implement AccountingProvider
     */
    public function register(string $key, string|AccountingProvider $provider): static
    {
        if (is_string($provider) && !is_subclass_of($provider, AccountingProvider::class)) {
            throw new \InvalidArgumentException("Accounting provider [{$provider}] must implement " . AccountingProvider::class . '.');
        }

        $this->providers[$key] = $provider;

        return $this;
    }

    public function has(string $key): bool
    {
        return isset($this->providers[$key]);
    }

    /**
     * @throws \InvalidArgumentException when nothing is registered under the key
     */
    public function get(string $key): AccountingProvider
    {
        if (!$this->has($key)) {
            throw new \InvalidArgumentException("No accounting provider is registered as [{$key}].");
        }

        if (is_string($this->providers[$key])) {
            $this->providers[$key] = $this->container->make($this->providers[$key]);
        }

        return $this->providers[$key];
    }

    /**
     * @return string[]
     */
    public function keys(): array
    {
        return array_keys($this->providers);
    }

    /**
     * @return array<string, AccountingProvider>
     */
    public function all(): array
    {
        $providers = [];
        foreach ($this->keys() as $key) {
            $providers[$key] = $this->get($key);
        }

        return $providers;
    }

    /**
     * What the console needs to list the providers: key, label, capabilities and whether each
     * has its app credentials.
     *
     * @return array<int, array{key: string, label: string, capabilities: array<string, bool>, configured: bool, credential_fields: array<int, array<string, mixed>>}>
     */
    public function describe(): array
    {
        $described = [];
        foreach ($this->all() as $key => $provider) {
            $described[] = [
                'key'               => $key,
                'label'             => $provider->label(),
                'capabilities'      => array_merge(array_fill_keys(Capability::ALL, false), array_map('boolval', $provider->capabilities())),
                'configured'        => $provider->isConfigured(),
                'credential_fields' => $provider->credentialFields(),
            ];
        }

        return $described;
    }
}
