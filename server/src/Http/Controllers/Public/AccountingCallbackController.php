<?php

namespace Fleetbase\Ledger\Http\Controllers\Public;

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Support\Utils;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

/**
 * Where an accounting system sends the browser back after the user authorises (or refuses).
 *
 *   GET ledger/accounting/{provider}/callback
 *
 * Public: the browser arrives from the provider with no Fleetbase session, and the one-time
 * `state` token says which company and user started it. Whatever happens, the browser is sent on
 * to the console with `?provider=…&status=connected|pending|error&message=…`; it never sees an
 * error page or a stack trace.
 */
class AccountingCallbackController extends Controller
{
    public function __construct(protected ConnectionManager $connections)
    {
    }

    public function handle(Request $request, string $provider): RedirectResponse
    {
        $redirectTo = null;
        $message    = null;

        try {
            $connection = $this->connections->completeAuthorization($provider, $request->query(), $redirectTo);
            $status     = $connection->status === AccountingConnection::STATUS_PENDING ? 'pending' : 'connected';
        } catch (AccountingSyncException $e) {
            // Written for the user: the provider's refusal, an expired link, the wrong organisation.
            $status  = 'error';
            $message = $e->getMessage();
        } catch (\Throwable $e) {
            Log::channel('ledger')->error('[Accounting sync] The connection callback failed.', ['provider' => $provider, 'error' => $e->getMessage()]);
            $status  = 'error';
            $message = 'The connection could not be completed. Try again.';
        }

        $url   = Utils::consoleUrl(ConnectionManager::consolePath($redirectTo) ?? ConnectionManager::DEFAULT_REDIRECT);
        $query = http_build_query(array_filter(['provider' => preg_replace('/[^A-Za-z0-9_-]/', '', $provider), 'status' => $status, 'message' => $message], fn ($value) => $value !== null));

        return new RedirectResponse($url . (str_contains($url, '?') ? '&' : '?') . $query);
    }
}
