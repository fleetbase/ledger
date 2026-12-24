<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;

/**
 * Credit a customer kept from one invoice's credit note, used on another of their invoices.
 * The books need nothing for it: both sides of it are the same customer's receivable.
 */
class CreditApplication extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'ledger_credit_applications';

    protected $payloadKey = 'credit_application';

    protected $fillable = ['company_uuid', 'credit_note_uuid', 'invoice_uuid', 'created_by_uuid', 'amount'];

    protected $casts = ['amount' => 'integer'];

    /** Whether the table is there: until the migration has run, no kept credit is used. */
    protected static ?bool $ready = null;

    public static function ready(): bool
    {
        if (static::$ready === null) {
            try {
                static::$ready = Schema::connection((new static())->getConnectionName())->hasTable('ledger_credit_applications');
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

    /** What was used on an invoice, or of a credit note, in the smallest currency unit. */
    public static function usedOn(string $column, ?string $uuid): int
    {
        return $uuid && static::ready() ? (int) static::where($column, $uuid)->sum('amount') : 0;
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class, 'credit_note_uuid', 'uuid');
    }
}
