<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Support\Auth;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

/**
 * What the accounting sync controllers share: who may call what, how a refusal reads, and
 * finding the company's connection.
 *
 * Core's authorisation guard cannot work these routes out (they are not resource routes), so the
 * check is made here, before any action runs: an action listed in `READS` needs
 * `ledger view accounting-sync`, every other one needs `ledger manage accounting-sync`, and one
 * in `ADMIN_ONLY` needs an administrator of the instance. An action nobody listed is therefore
 * treated as one that changes things.
 */
abstract class AccountingSyncBaseController extends Controller
{
    /** Actions that only read. */
    protected const READS = [];

    /** Actions for an administrator of the instance only (they are not about one company). */
    protected const ADMIN_ONLY = [];

    /**
     * Check the caller before the action, and turn what the services throw into a sentence.
     *
     * @param string $method
     * @param array  $parameters
     */
    public function callAction($method, $parameters)
    {
        if (in_array($method, static::ADMIN_ONLY, true)) {
            if (!Auth::getUserFromSession()?->isAdmin()) {
                return $this->refuse('Only an administrator of this instance can do that.', 403);
            }
        } elseif (Auth::cannotUnlessAdmin('ledger ' . (in_array($method, static::READS, true) ? 'view' : 'manage') . ' accounting-sync')) {
            return $this->refuse('You are not allowed to ' . (in_array($method, static::READS, true) ? 'view' : 'manage') . ' accounting sync.', 403);
        }

        try {
            return parent::callAction($method, $parameters);
        } catch (ModelNotFoundException) {
            return $this->refuse('Not found.', 404);
        } catch (AccountingSyncException|\InvalidArgumentException $e) {
            return $this->refuse($e->getMessage(), 422);
        }
    }

    protected function refuse(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['error' => $message], $status);
    }

    /**
     * The session company's connection, by its public id or uuid.
     *
     * @throws ModelNotFoundException
     */
    protected function connection(string $id): AccountingConnection
    {
        return AccountingConnection::query()
            ->where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('public_id', $id)->orWhere('uuid', $id))
            ->firstOrFail();
    }
}
