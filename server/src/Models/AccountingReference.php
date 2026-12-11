<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;

/**
 * Accounting sync: one cached row of a provider's list (see `Fleetbase\Ledger\Accounting\ReferenceKind`).
 *
 * @property string              $uuid
 * @property string              $company_uuid
 * @property string              $connection_uuid
 * @property string              $kind
 * @property string              $external_id
 * @property string|null         $code
 * @property string|null         $name
 * @property string|null         $type
 * @property array|null          $data
 * @property bool                $active
 * @property \Carbon\Carbon|null $fetched_at
 */
class AccountingReference extends Model
{
    use HasUuid;

    protected $table = 'ledger_accounting_reference';

    protected $fillable = ['uuid', 'company_uuid', 'connection_uuid', 'kind', 'external_id', 'code', 'name', 'type', 'data', 'active', 'fetched_at'];

    protected $casts = [
        'data'       => 'array',
        'active'     => 'boolean',
        'fetched_at' => 'datetime',
    ];
}
