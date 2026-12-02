<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class Journal extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use HasMetaAttributes;
    use TracksApiCredential;
    use SoftDeletes;

    /**
     * The prefix used when auto-generating public IDs for journal entries.
     *
     * @var string
     */
    public $publicIdPrefix = 'journal';

    /**
     * The response payload key to use.
     */
    protected $payloadKey = 'journal';

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'ledger_journals';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        '_key',
        'public_id',
        'company_uuid',
        'transaction_uuid',
        'debit_account_uuid',
        'credit_account_uuid',
        'number',
        'type',
        'status',
        'reference',
        'memo',
        'is_system_entry',
        'amount',
        'currency',
        'description',
        'entry_date',
        'meta',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'amount'          => 'integer',
        'entry_date'      => 'date',
        'is_system_entry' => 'boolean',
        'meta'            => Json::class,
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = [];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = [];

    /**
     * How many times an insert is tried again with the next number when another entry took the
     * number first.
     */
    public const NUMBER_ATTEMPTS = 5;

    /**
     * Whether this entry's number was generated here (and so may be generated again).
     */
    protected bool $numberGenerated = false;

    /**
     * Auto-generate a sequential journal entry number on creation. Numbers count per
     * organisation: unique on (company_uuid, number).
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function (Journal $journal) {
            if (empty($journal->number)) {
                $journal->number          = static::nextNumber($journal->company_uuid);
                $journal->numberGenerated = true;
            }
            if (empty($journal->status)) {
                $journal->status = 'posted';
            }
            if (empty($journal->type)) {
                $journal->type = 'general';
            }
        });
    }

    /**
     * The organisation's next journal entry number: one past the highest it has used, deleted
     * entries included.
     */
    public static function nextNumber(?string $companyUuid): string
    {
        $highest = (int) static::withTrashed()
            ->where('company_uuid', $companyUuid)
            ->where('number', 'like', 'JE-%')
            ->max(DB::raw('CAST(SUBSTRING(number, 4) AS UNSIGNED)'));

        return 'JE-' . str_pad($highest + 1, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Insert, and when two entries for the same organisation were numbered at the same moment,
     * give the later one the next number and try again.
     */
    protected function performInsert(Builder $query)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return parent::performInsert($query);
            } catch (UniqueConstraintViolationException $e) {
                if (!$this->numberGenerated || $attempt >= static::NUMBER_ATTEMPTS || !str_contains($e->getMessage(), 'company_uuid_number_unique')) {
                    throw $e;
                }
                $this->number = static::nextNumber($this->company_uuid);
            }
        }
    }

    /**
     * The transaction this journal entry belongs to.
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transaction_uuid');
    }

    /**
     * The account being debited.
     */
    public function debitAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'debit_account_uuid');
    }

    /**
     * The account being credited.
     */
    public function creditAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'credit_account_uuid');
    }
}
