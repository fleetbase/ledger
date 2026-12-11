<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;

/**
 * Accounting sync: a one-time OAuth state token (only its hash is stored).
 *
 * @property string              $uuid
 * @property string              $token_hash
 * @property string              $company_uuid
 * @property string|null         $user_uuid
 * @property string              $provider
 * @property string|null         $redirect_to
 * @property \Carbon\Carbon      $expires_at
 * @property \Carbon\Carbon|null $consumed_at
 */
class AccountingOAuthState extends Model
{
    use HasUuid;

    protected $table = 'ledger_accounting_oauth_states';

    protected $fillable = ['uuid', 'token_hash', 'company_uuid', 'user_uuid', 'provider', 'redirect_to', 'expires_at', 'consumed_at'];

    protected $casts = [
        'expires_at'  => 'datetime',
        'consumed_at' => 'datetime',
    ];

    protected $hidden = ['token_hash'];

    public function isUsable(): bool
    {
        return $this->consumed_at === null && $this->expires_at->isFuture();
    }
}
