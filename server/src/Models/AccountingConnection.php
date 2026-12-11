<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Accounting sync: a company's connection to one accounting system.
 *
 * @property string              $uuid
 * @property string              $public_id
 * @property string              $company_uuid
 * @property string              $provider
 * @property string              $status
 * @property string|null         $credential_uuid
 * @property string|null         $external_id
 * @property string|null         $external_name
 * @property string|null         $country
 * @property string|null         $currency
 * @property array|null          $settings
 * @property array|null          $provider_options
 * @property array|null          $provider_state
 * @property array|null          $pending_tenants
 * @property string|null         $connected_by_uuid
 * @property \Carbon\Carbon|null $connected_at
 * @property \Carbon\Carbon|null $last_synced_at
 * @property \Carbon\Carbon|null $last_pulled_at
 * @property \Carbon\Carbon|null $paused_until
 * @property string|null         $last_error
 * @property \Carbon\Carbon|null $last_error_at
 * @property \Carbon\Carbon|null $last_notified_at
 */
class AccountingConnection extends Model
{
    use HasUuid;
    use HasPublicId;

    /** Authorised, but the user has yet to pick which organisation. */
    public const STATUS_PENDING   = 'pending';
    public const STATUS_CONNECTED = 'connected';
    /** The token was revoked or expired: nothing is sent until the user reconnects. */
    public const STATUS_NEEDS_RECONNECT = 'needs_reconnect';
    /** Paused by the user. */
    public const STATUS_PAUSED       = 'paused';
    public const STATUS_DISCONNECTED = 'disconnected';

    /** Send an invoice when it is sent in Ledger (the default), or only when a person asks. */
    public const TRIGGER_ON_SEND = 'on_send';
    public const TRIGGER_MANUAL  = 'manual';

    /**
     * The provider-independent options and their defaults.
     */
    public const DEFAULT_SETTINGS = [
        'trigger'         => self::TRIGGER_ON_SEND,
        // Invoices dated before this (Y-m-d) are left alone. Null sends any.
        'start_date'      => null,
        // Send payments recorded in Ledger, and record in Ledger the ones made there.
        'push_payments'   => true,
        'pull_payments'   => true,
        // Overwrite the contact there with Ledger's details after it is linked.
        'update_contacts' => false,
    ];

    protected $table = 'ledger_accounting_connections';

    protected $publicIdType = 'accounting';

    protected $fillable = [
        'uuid', 'public_id', 'company_uuid', 'provider', 'status', 'credential_uuid', 'external_id', 'external_name',
        'country', 'currency', 'settings', 'provider_options', 'provider_state', 'pending_tenants', 'connected_by_uuid', 'connected_at',
        'last_synced_at', 'last_pulled_at', 'paused_until', 'last_error', 'last_error_at', 'last_notified_at',
    ];

    protected $casts = [
        'settings'         => 'array',
        'provider_options' => 'array',
        'provider_state'   => 'array',
        'pending_tenants'  => 'array',
        'connected_at'     => 'datetime',
        'last_synced_at'   => 'datetime',
        'last_pulled_at'   => 'datetime',
        'paused_until'     => 'datetime',
        'last_error_at'    => 'datetime',
        'last_notified_at' => 'datetime',
    ];

    public function credential(): BelongsTo
    {
        return $this->belongsTo(AccountingCredential::class, 'credential_uuid', 'uuid');
    }

    public function links(): HasMany
    {
        return $this->hasMany(AccountingLink::class, 'connection_uuid', 'uuid');
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(AccountingMapping::class, 'connection_uuid', 'uuid');
    }

    public function syncJobs(): HasMany
    {
        return $this->hasMany(AccountingSyncJob::class, 'connection_uuid', 'uuid');
    }

    /**
     * One option, with its default when the user has not set it.
     */
    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key) ?? (static::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * Every provider-independent option, defaults filled in.
     *
     * @return array<string, mixed>
     */
    public function allSettings(): array
    {
        return array_merge(static::DEFAULT_SETTINGS, array_filter((array) $this->settings, fn ($value) => $value !== null));
    }

    /**
     * One of the provider's own options.
     */
    public function option(string $key, mixed $default = null): mixed
    {
        return data_get($this->provider_options, $key, $default);
    }

    /**
     * Something the provider keeps for itself on the connection: an id it created in the
     * accounting system and must find again (an item it made for invoice lines, for example).
     * Not a user option, and never part of API output.
     */
    public function state(string $key, mixed $default = null): mixed
    {
        return data_get($this->provider_state, $key, $default);
    }

    /**
     * Keep a value for `state()`. Only this column is written, without model events, so a
     * provider can call it in the middle of a push without saving anything else on the connection.
     */
    public function rememberState(string $key, mixed $value): static
    {
        $state = (array) $this->provider_state;
        data_set($state, $key, $value);
        $this->provider_state = $state;

        if ($this->exists) {
            // Straight to the table: no model events, and nothing else that is dirty goes with it.
            $this->newQueryWithoutScopes()->toBase()->where($this->getKeyName(), $this->getKey())->update([
                'provider_state' => $this->getAttributes()['provider_state'],
            ]);
            $this->syncOriginalAttribute('provider_state');
        }

        return $this;
    }

    public function isConnected(): bool
    {
        return $this->status === static::STATUS_CONNECTED;
    }

    /**
     * Whether work can be sent right now: connected, and not told by the provider to wait.
     */
    public function canSync(): bool
    {
        return $this->isConnected() && ($this->paused_until === null || $this->paused_until->isPast());
    }
}
