<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Accounting sync: one record waiting to be sent or pulled. The table is the queue.
 *
 * @property string              $uuid
 * @property string              $public_id
 * @property string              $company_uuid
 * @property string              $connection_uuid
 * @property string              $action
 * @property string|null         $local_type
 * @property string|null         $local_uuid
 * @property string              $state
 * @property int                 $attempts
 * @property \Carbon\Carbon|null $next_attempt_at
 * @property string|null         $idempotency_key
 * @property string|null         $error_class
 * @property string|null         $error_code
 * @property string|null         $error_message
 * @property string              $triggered_by
 * @property string|null         $triggered_by_uuid
 * @property \Carbon\Carbon|null $started_at
 * @property \Carbon\Carbon|null $finished_at
 */
class AccountingSyncJob extends Model
{
    use HasUuid;
    use HasPublicId;

    public const ACTION_PUSH_CONTACT  = 'push_contact';
    public const ACTION_PUSH_INVOICE  = 'push_invoice';
    public const ACTION_VOID_INVOICE  = 'void_invoice';
    public const ACTION_PUSH_PAYMENT  = 'push_payment';
    public const ACTION_PULL_PAYMENTS = 'pull_payments';

    /** Contacts go before invoices, invoices before payments. */
    public const ACTION_ORDER = [
        self::ACTION_PUSH_CONTACT, self::ACTION_PUSH_INVOICE, self::ACTION_VOID_INVOICE, self::ACTION_PUSH_PAYMENT, self::ACTION_PULL_PAYMENTS,
    ];

    public const STATE_QUEUED  = 'queued';
    public const STATE_RUNNING = 'running';
    /** The provider said when to come back (rate or daily limit). */
    public const STATE_WAITING = 'waiting';
    /** The connection needs reconnecting; resumes when it is. */
    public const STATE_HELD = 'held';
    /** A mapping is missing; resumes when mappings are saved. */
    public const STATE_BLOCKED   = 'blocked';
    public const STATE_SUCCEEDED = 'succeeded';
    public const STATE_SKIPPED   = 'skipped';
    public const STATE_FAILED    = 'failed';
    public const STATE_CANCELLED = 'cancelled';

    /** States in which the row still has work to do. */
    public const OPEN_STATES = [self::STATE_QUEUED, self::STATE_RUNNING, self::STATE_WAITING, self::STATE_HELD, self::STATE_BLOCKED];

    public const TRIGGER_EVENT    = 'event';
    public const TRIGGER_USER     = 'user';
    public const TRIGGER_SCHEDULE = 'schedule';
    public const TRIGGER_BACKFILL = 'backfill';
    public const TRIGGER_WEBHOOK  = 'webhook';

    protected $table = 'ledger_accounting_sync_jobs';

    protected $publicIdType = 'sync';

    protected $fillable = [
        'uuid', 'public_id', 'company_uuid', 'connection_uuid', 'action', 'local_type', 'local_uuid', 'state', 'attempts', 'next_attempt_at',
        'idempotency_key', 'error_class', 'error_code', 'error_message', 'triggered_by', 'triggered_by_uuid', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'attempts'        => 'integer',
        'next_attempt_at' => 'datetime',
        'started_at'      => 'datetime',
        'finished_at'     => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(AccountingConnection::class, 'connection_uuid', 'uuid');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AccountingSyncLog::class, 'sync_job_uuid', 'uuid');
    }

    public function isOpen(): bool
    {
        return in_array($this->state, static::OPEN_STATES, true);
    }
}
