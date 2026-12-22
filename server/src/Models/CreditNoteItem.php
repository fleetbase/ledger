<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One line of a credit note. Amounts are plain integers in the smallest currency unit and may be
 * below zero (a fee kept back), which core's Money cast would strip the sign from.
 */
class CreditNoteItem extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'ledger_credit_note_items';

    protected $payloadKey = 'credit_note_item';

    protected $fillable = ['credit_note_uuid', 'invoice_item_uuid', 'description', 'quantity', 'unit_price', 'amount', 'tax_rate', 'tax_amount', 'meta'];

    protected $casts = [
        'quantity'   => 'integer',
        'unit_price' => 'integer',
        'amount'     => 'integer',
        'tax_rate'   => 'float',
        'tax_amount' => 'integer',
        'meta'       => Json::class,
    ];

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class, 'credit_note_uuid', 'uuid');
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class, 'invoice_item_uuid', 'uuid');
    }
}
