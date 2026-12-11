<?php

namespace Fleetbase\Ledger\Accounting;

use Fleetbase\Ledger\Accounting\Contracts\AccountingProvider;
use Fleetbase\Ledger\Accounting\Contracts\DescribesCredentialSource;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Models\AccountingCredential;

/**
 * Where accounting sync keeps its secrets: a company's tokens for a provider, and the app
 * credentials (client id and secret) an administrator of a self-hosted instance saved.
 *
 * Both are rows of `ledger_accounting_credentials`, encrypted by the model. Nothing here returns
 * a secret to the API: `masked()` is what the admin screen shows.
 */
class AccountingCredentials
{
    /** What a saved secret looks like on the admin screen. */
    public const MASK = '••••••••';

    /**
     * The app credentials saved for a provider, decrypted, or null when none were saved.
     * A provider reads this when its own config (the environment) has nothing.
     *
     * @return array<string, mixed>|null
     */
    public static function app(string $providerKey): ?array
    {
        $values = array_filter((array) static::appRow($providerKey)?->secrets, fn ($value) => $value !== null && $value !== '');

        return $values === [] ? null : $values;
    }

    /**
     * Save a provider's app credentials. A secret field left empty, or sent back as its mask,
     * keeps the value already stored; any other field left empty is cleared.
     *
     * @param array<string, mixed>             $values by field key
     * @param array<int, array<string, mixed>> $fields the provider's `credentialFields()`
     */
    public static function saveApp(string $providerKey, array $values, array $fields = []): AccountingCredential
    {
        $row    = static::appRow($providerKey) ?? new AccountingCredential(['provider' => $providerKey, 'kind' => AccountingCredential::KIND_APP]);
        $stored = (array) $row->secrets;
        $keys   = $fields === [] ? array_keys($values) : array_column($fields, 'key');
        $secret = array_column(array_filter($fields, fn (array $field) => !empty($field['secret'])), 'key');

        foreach ($keys as $key) {
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $value = is_string($values[$key]) ? trim($values[$key]) : $values[$key];
            if (in_array($key, $secret, true) && ($value === null || $value === '' || $value === static::MASK)) {
                continue;
            }
            if ($value === null || $value === '') {
                unset($stored[$key]);
            } else {
                $stored[$key] = $value;
            }
        }

        $row->secrets = $stored;
        $row->save();

        return $row;
    }

    /**
     * The saved app credentials as the admin screen shows them: secrets replaced by a mask.
     *
     * @param array<int, array<string, mixed>> $fields the provider's `credentialFields()`
     *
     * @return array<string, mixed> by field key; null where nothing is saved
     */
    public static function masked(string $providerKey, array $fields): array
    {
        $stored = static::app($providerKey) ?? [];
        $values = [];
        foreach ($fields as $field) {
            $key          = $field['key'];
            $value        = $stored[$key] ?? null;
            $values[$key] = $value !== null && !empty($field['secret']) ? static::MASK : $value;
        }

        return $values;
    }

    /**
     * Where a provider's app credentials come from: `saved` on the admin screen, `env` when the
     * provider is configured without them, or `none`. A provider that knows better (it prefers
     * its environment over saved ones) says so through `DescribesCredentialSource`.
     */
    public static function source(AccountingProvider $provider): string
    {
        if ($provider instanceof DescribesCredentialSource) {
            return $provider->credentialSource();
        }

        if (static::app($provider->key()) !== null) {
            return 'saved';
        }

        return $provider->isConfigured() ? 'env' : 'none';
    }

    /**
     * A company's token credential for a provider, if it has one.
     */
    public static function tokens(string $companyUuid, string $providerKey): ?AccountingCredential
    {
        return AccountingCredential::query()
            ->where('company_uuid', $companyUuid)
            ->where('provider', $providerKey)
            ->where('kind', AccountingCredential::KIND_TOKEN)
            ->first();
    }

    /**
     * Keep the tokens an authorisation returned: one row per company and provider, replaced on
     * reconnecting.
     */
    public static function storeTokens(string $companyUuid, string $providerKey, TokenSet $tokens): AccountingCredential
    {
        $credential = static::tokens($companyUuid, $providerKey)
            ?? new AccountingCredential(['company_uuid' => $companyUuid, 'provider' => $providerKey, 'kind' => AccountingCredential::KIND_TOKEN]);

        // A new authorisation stands on its own: nothing of the old token set is carried over.
        $credential->refresh_token      = null;
        $credential->refresh_expires_at = null;
        $credential->scopes             = null;
        $credential->subject            = null;
        $credential->meta               = null;
        $credential->applyTokenSet($tokens)->save();

        return $credential;
    }

    /**
     * Remove a company's tokens for a provider (on disconnect).
     */
    public static function forgetTokens(string $companyUuid, string $providerKey): void
    {
        AccountingCredential::query()
            ->where('company_uuid', $companyUuid)
            ->where('provider', $providerKey)
            ->where('kind', AccountingCredential::KIND_TOKEN)
            ->forceDelete();
    }

    protected static function appRow(string $providerKey): ?AccountingCredential
    {
        return AccountingCredential::query()
            ->whereNull('company_uuid')
            ->where('provider', $providerKey)
            ->where('kind', AccountingCredential::KIND_APP)
            ->first();
    }
}
