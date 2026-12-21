<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Models\User;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;

/**
 * Something done with an invoice that its own dates do not say: an email of it, a reminder, or a
 * mark that it was handed over some other way. Without a user it was automatic.
 */
class InvoiceActivity extends Model
{
    use HasUuid;

    public const SENT        = 'sent';
    public const REMINDED    = 'reminded';
    public const MARKED_SENT = 'marked_sent';
    public const RECEIPT     = 'receipt';
    public const STATEMENT   = 'statement';
    public const CREDIT_USED = 'credit_used';

    protected $table = 'ledger_invoice_activities';

    protected $payloadKey = 'invoice_activity';

    protected $fillable = ['company_uuid', 'invoice_uuid', 'user_uuid', 'event', 'meta'];

    protected $casts = ['meta' => Json::class];

    /** Keep a note of it. The thing itself has happened: a history that cannot be written does not undo it. */
    public static function note(Invoice $invoice, string $event, array $meta = [], ?string $userUuid = null): ?self
    {
        try {
            return static::create([
                'company_uuid' => $invoice->company_uuid,
                'invoice_uuid' => $invoice->uuid,
                'user_uuid'    => $userUuid,
                'event'        => $event,
                'meta'         => array_filter($meta),
            ]);
        } catch (\Throwable $e) {
            Log::channel('ledger')->warning('[Ledger] Invoice activity was not recorded.', ['invoice' => $invoice->uuid, 'event' => $event, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uuid', 'uuid');
    }
}
