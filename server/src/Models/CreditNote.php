<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Casts\PolymorphicType;
use Fleetbase\Models\Model;
use Fleetbase\Models\Setting;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;

/**
 * A credit note: issued against one invoice, for all of it or part of it, with a number of its own.
 *
 * `total_amount` is what it takes back. Of that, `applied_amount` took down what the invoice still
 * asked for, `refund_amount` is owed back because it was paid already (`refunded_amount` of it has
 * gone back), and whatever is left is credit the customer keeps with the company.
 */
class CreditNote extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    public const STATUS_ISSUED = 'issued';

    public const REFUND_PENDING  = 'pending';
    public const REFUND_REFUNDED = 'refunded';
    public const REFUND_FAILED   = 'failed';

    protected $table = 'ledger_credit_notes';

    protected $publicIdType = 'credit_note';

    protected $payloadKey = 'credit_note';

    protected $fillable = [
        '_key', 'public_id', 'company_uuid', 'created_by_uuid', 'invoice_uuid', 'customer_uuid', 'customer_type', 'number', 'date', 'currency', 'subtotal', 'tax', 'total_amount',
        'applied_amount', 'refund_amount', 'refunded_amount', 'refund_status', 'refund_method', 'status', 'reason', 'notes', 'source_key', 'meta',
    ];

    protected $casts = [
        'date'            => 'date',
        'subtotal'        => 'integer',
        'tax'             => 'integer',
        'total_amount'    => 'integer',
        'applied_amount'  => 'integer',
        'refund_amount'   => 'integer',
        'refunded_amount' => 'integer',
        'customer_type'   => PolymorphicType::class,
        'meta'            => Json::class,
    ];

    protected $attributes = ['status' => self::STATUS_ISSUED];

    /** Whether the tables are there: until the migration has run, nothing of credit notes is used. */
    protected static ?bool $ready = null;

    public static function ready(): bool
    {
        if (static::$ready === null) {
            try {
                static::$ready = Schema::connection((new static())->getConnectionName())->hasTable('ledger_credit_notes');
            } catch (\Throwable) {
                return false;
            }
        }

        return static::$ready;
    }

    /** For tests, and after a migration within one process. */
    public static function forgetReady(): void
    {
        static::$ready = null;
    }

    public static function boot(): void
    {
        parent::boot();

        static::creating(function (CreditNote $note): void {
            if (empty($note->number)) {
                $settings     = Setting::lookupForCompany($note->company_uuid ?? session('company'), 'ledger.invoice-settings', []);
                $note->number = static::generateNumber((string) (data_get(is_array($settings) ? $settings : [], 'credit_note_prefix') ?: 'CN'));
            }
            if (empty($note->date)) {
                $note->date = now();
            }
        });
    }

    /** A number nobody has yet, as an invoice gets one: `CN-004821`. */
    public static function generateNumber(string $prefix = 'CN', int $length = 6): string
    {
        do {
            $number = $prefix . '-' . str_pad((string) mt_rand(1, pow(10, $length) - 1), $length, '0', STR_PAD_LEFT);
        } while (static::withTrashed()->where('number', $number)->exists());

        return $number;
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_uuid', 'uuid');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CreditNoteItem::class, 'credit_note_uuid', 'uuid');
    }

    /** What is still owed back to the customer through a refund. */
    public function refundDue(): int
    {
        return max(0, (int) $this->refund_amount - (int) $this->refunded_amount);
    }

    /** Credit the customer keeps: neither taken off the invoice nor refunded, and not used on another since. */
    public function unapplied(): int
    {
        $kept = max(0, (int) $this->total_amount - (int) $this->applied_amount - (int) $this->refund_amount);

        return $kept > 0 ? max(0, $kept - CreditApplication::usedOn('credit_note_uuid', $this->uuid)) : 0;
    }
}
