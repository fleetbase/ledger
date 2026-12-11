<?php

namespace Fleetbase\Ledger\Accounting\DTO;

/**
 * What a provider's callback produced: tokens, and the organisations they reach. One tenant
 * connects at once; several leave the connection pending until the user picks.
 */
final class AuthorizationResult
{
    /**
     * @param Tenant[] $tenants
     */
    public function __construct(public TokenSet $tokens, public array $tenants = [])
    {
    }
}
