<?php

namespace Fleetbase\Ledger\Accounting\DTO;

/**
 * The tokens a provider hands back from an authorisation or a refresh.
 */
final class TokenSet
{
    /**
     * @param string|null             $refreshToken     null keeps the one already stored
     * @param \DateTimeInterface|null $expiresAt        when the access token stops working
     * @param \DateTimeInterface|null $refreshExpiresAt when the refresh token does, if the provider says
     * @param string[]                $scopes
     * @param string|null             $subject          the provider's id for the user or organisation that authorised
     * @param array<string, mixed>    $meta             anything else worth keeping (never secrets)
     */
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken = null,
        public ?\DateTimeInterface $expiresAt = null,
        public ?\DateTimeInterface $refreshExpiresAt = null,
        public array $scopes = [],
        public ?string $subject = null,
        public array $meta = [],
    ) {
    }
}
