<?php

namespace Fleetbase\Ledger\Accounting\Contracts;

/**
 * Optional, for a provider that knows which of its app credentials are in use: the ones in its
 * own config (the environment) or the ones an administrator saved.
 *
 * A provider that does not implement this is taken to use saved credentials whenever there are
 * any. One that prefers its environment (as the docs advise) says so here, so the admin screen
 * does not claim the saved ones are in use.
 */
interface DescribesCredentialSource
{
    /**
     * `env`, `saved` or `none`.
     */
    public function credentialSource(): string;
}
