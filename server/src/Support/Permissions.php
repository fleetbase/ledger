<?php

namespace Fleetbase\Ledger\Support;

use Fleetbase\Models\Permission;
use Fleetbase\Support\Auth;

/**
 * Asks Fleetbase's permissions about an invoice action, the way core's AuthorizationGuard does for
 * a route: administrators may, and so may anybody while the permission is not installed at all.
 * For actions the guard cannot name from a route (a credit note is issued by who may refund).
 */
class Permissions
{
    /** What to say to somebody who may not, or null. `$action` is one of the invoice's: `refund`, `create`, `view`… */
    public static function refusal(string $action, string $resource = 'invoice'): ?string
    {
        $user = Auth::getUserFromSession();
        if (!$user || $user->isAdmin()) {
            // nobody behind it is a job or a command, which act for the system
            return null;
        }
        $required = Permission::findByNames(["ledger {$action} {$resource}", "ledger * {$resource}", 'ledger *']);
        if ($required->isNotEmpty() && $user->doesntHavePermissions($required)) {
            return 'You do not have permission to ' . str_replace('-', ' ', $action) . ' ' . str_replace('-', ' ', $resource) . 's in Ledger. An administrator can give it to you in IAM.';
        }

        return null;
    }
}
