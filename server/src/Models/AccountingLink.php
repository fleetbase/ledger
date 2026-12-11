<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Accounting sync: a Ledger record and the record it is in the accounting system.
 *
 * @property string              $uuid
 * @property string              $company_uuid
 * @property string              $connection_uuid
 * @property string              $local_type
 * @property string              $local_uuid
 * @property string|null         $external_type
 * @property string|null         $external_id
 * @property string|null         $external_number
 * @property string|null         $external_url
 * @property string|null         $payload_hash
 * @property \Carbon\Carbon|null $external_updated_at
 * @property string              $origin
 * @property string              $state
 * @property string|null         $state_reason
 * @property array|null          $data
 * @property \Carbon\Carbon|null $last_synced_at
 */
class AccountingLink extends Model
{
    use HasUuid;

    public const TYPE_CUSTOMER = 'customer';
    public const TYPE_INVOICE  = 'invoice';
    public const TYPE_PAYMENT  = 'payment';

    public const ORIGIN_LOCAL    = 'local';
    public const ORIGIN_PROVIDER = 'provider';

    public const STATE_PENDING = 'pending';
    public const STATE_SYNCED  = 'synced';
    public const STATE_FAILED  = 'failed';
    /** Sent, but a person should look: totals differ, several contacts matched. */
    public const STATE_NEEDS_ATTENTION = 'needs_attention';
    /** Changed in Ledger after it could no longer be updated there (paid, or in a locked period). */
    public const STATE_OUT_OF_SYNC = 'out_of_sync';
    /** Deliberately not sent (already paid there, user stopped syncing it). */
    public const STATE_SKIPPED = 'skipped';
    public const STATE_VOIDED  = 'voided';
    /** The record was deleted in the accounting system. */
    public const STATE_DELETED_THERE = 'deleted_there';

    protected $table = 'ledger_accounting_links';

    protected $fillable = [
        'uuid', 'company_uuid', 'connection_uuid', 'local_type', 'local_uuid', 'external_type', 'external_id', 'external_number',
        'external_url', 'payload_hash', 'external_updated_at', 'origin', 'state', 'state_reason', 'data', 'last_synced_at',
    ];

    protected $casts = [
        'data'                => 'array',
        'external_updated_at' => 'datetime',
        'last_synced_at'      => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(AccountingConnection::class, 'connection_uuid', 'uuid');
    }

    /**
     * Whether the record exists in the accounting system (it has an id there and was not voided or deleted).
     */
    public function existsThere(): bool
    {
        return !empty($this->external_id) && !in_array($this->state, [static::STATE_VOIDED, static::STATE_DELETED_THERE], true);
    }

    /**
     * Something the provider kept on the link for later updates (a `PushResult`'s attributes).
     */
    public function stored(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key, $default);
    }
}
