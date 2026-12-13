<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;

/**
 * Accounting sync: one mapping choice (see `Fleetbase\Ledger\Accounting\MappingKind`).
 *
 * @property string      $uuid
 * @property string      $company_uuid
 * @property string      $connection_uuid
 * @property string      $kind
 * @property string      $local_key
 * @property string|null $external_id
 * @property string|null $external_code
 * @property string|null $label
 * @property bool        $is_default
 * @property array|null  $data
 */
class AccountingMapping extends Model
{
    use HasUuid;

    protected $table = 'ledger_accounting_mappings';

    protected $fillable = ['uuid', 'company_uuid', 'connection_uuid', 'kind', 'local_key', 'external_id', 'external_code', 'label', 'is_default', 'data'];

    protected $casts = [
        'is_default' => 'boolean',
        'data'       => 'array',
    ];
}
