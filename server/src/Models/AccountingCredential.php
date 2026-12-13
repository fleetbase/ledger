<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;

/**
 * Accounting sync: a company's token set for one provider, or (kind `app`, no company) a
 * self-hosted instance's own app credentials. Everything secret is encrypted at rest and hidden
 * from every array or JSON form of the model.
 *
 * @property string              $uuid
 * @property string|null         $company_uuid
 * @property string              $provider
 * @property string              $kind
 * @property string|null         $subject
 * @property string|null         $access_token
 * @property string|null         $refresh_token
 * @property array|null          $secrets
 * @property \Carbon\Carbon|null $expires_at
 * @property \Carbon\Carbon|null $refresh_expires_at
 * @property \Carbon\Carbon|null $refreshed_at
 * @property array|null          $scopes
 * @property array|null          $meta
 */
class AccountingCredential extends Model
{
    use HasUuid;

    public const KIND_TOKEN = 'token';
    public const KIND_APP   = 'app';

    protected $table = 'ledger_accounting_credentials';

    protected $fillable = [
        'uuid', 'company_uuid', 'provider', 'kind', 'subject', 'access_token', 'refresh_token', 'secrets',
        'expires_at', 'refresh_expires_at', 'refreshed_at', 'scopes', 'meta',
    ];

    protected $casts = [
        'access_token'       => 'encrypted',
        'refresh_token'      => 'encrypted',
        'secrets'            => 'encrypted:array',
        'expires_at'         => 'datetime',
        'refresh_expires_at' => 'datetime',
        'refreshed_at'       => 'datetime',
        'scopes'             => 'array',
        'meta'               => 'array',
    ];

    protected $hidden = ['access_token', 'refresh_token', 'secrets'];

    /**
     * Whether the access token has run out, or will within the margin.
     */
    public function isExpiring(int $marginSeconds = 120): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte(now()->addSeconds($marginSeconds));
    }

    /**
     * Take a provider's new tokens. A refresh that returns no refresh token keeps the old one.
     */
    public function applyTokenSet(TokenSet $tokens): static
    {
        $this->access_token = $tokens->accessToken;
        if ($tokens->refreshToken !== null) {
            $this->refresh_token = $tokens->refreshToken;
        }
        $this->expires_at   = $tokens->expiresAt;
        $this->refreshed_at = now();
        if ($tokens->refreshExpiresAt !== null) {
            $this->refresh_expires_at = $tokens->refreshExpiresAt;
        }
        if ($tokens->scopes !== []) {
            $this->scopes = $tokens->scopes;
        }
        if ($tokens->subject !== null) {
            $this->subject = $tokens->subject;
        }
        if ($tokens->meta !== []) {
            $this->meta = array_merge((array) $this->meta, $tokens->meta);
        }

        return $this;
    }
}
