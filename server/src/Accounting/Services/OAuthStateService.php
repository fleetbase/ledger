<?php

namespace Fleetbase\Ledger\Accounting\Services;

use Fleetbase\Ledger\Models\AccountingOAuthState;
use Illuminate\Support\Str;

/**
 * One-time state tokens for connecting an accounting system.
 *
 * The provider's callback arrives without a session, so the token is what says which company and
 * user started the authorisation. Only its hash is stored, it lasts ten minutes, and it works once.
 */
class OAuthStateService
{
    public const LIFETIME_MINUTES = 10;

    /**
     * Issue a token to send to the provider as `state`.
     *
     * @param string|null $redirectTo where in the console to send the browser afterwards
     */
    public function issue(string $provider, string $companyUuid, ?string $userUuid = null, ?string $redirectTo = null): string
    {
        $token = Str::random(64);

        AccountingOAuthState::create([
            'token_hash'   => static::hash($token),
            'company_uuid' => $companyUuid,
            'user_uuid'    => $userUuid,
            'provider'     => $provider,
            'redirect_to'  => $redirectTo,
            'expires_at'   => now()->addMinutes(static::LIFETIME_MINUTES),
        ]);

        return $token;
    }

    /**
     * Use a token up. Returns what it carried, or null when it is unknown, expired, already used
     * or was issued for another provider.
     */
    public function consume(?string $token, ?string $provider = null): ?AccountingOAuthState
    {
        if (!is_string($token) || $token === '') {
            return null;
        }

        $query = AccountingOAuthState::query()->where('token_hash', static::hash($token));
        if ($provider !== null) {
            $query->where('provider', $provider);
        }

        // Marking it used and checking it was unused are one statement, so two callbacks carrying
        // the same token cannot both pass.
        $used = (clone $query)->whereNull('consumed_at')->where('expires_at', '>', now())->update(['consumed_at' => now()]);

        return $used === 1 ? $query->first() : null;
    }

    /**
     * Delete tokens that can no longer be used. Returns how many went.
     */
    public function prune(): int
    {
        return AccountingOAuthState::query()
            ->where(fn ($query) => $query->where('expires_at', '<', now())->orWhereNotNull('consumed_at'))
            ->forceDelete();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
