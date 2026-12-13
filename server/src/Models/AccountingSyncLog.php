<?php

namespace Fleetbase\Ledger\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Support\Str;

/**
 * Accounting sync: one line of the log a user reads (an attempt, or a note about a connection).
 *
 * @property string      $uuid
 * @property string      $company_uuid
 * @property string      $connection_uuid
 * @property string|null $sync_job_uuid
 * @property string      $level
 * @property string      $summary
 * @property int|null    $attempt
 * @property int|null    $provider_status
 * @property string|null $provider_body
 * @property string|null $correlation_id
 * @property int|null    $duration_ms
 */
class AccountingSyncLog extends Model
{
    use HasUuid;

    public const LEVEL_INFO    = 'info';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_ERROR   = 'error';

    /** The provider's response is trimmed to this many characters before it is stored. */
    public const BODY_LIMIT = 2000;

    /** The summary column's width. */
    public const SUMMARY_LIMIT = 500;

    protected $table = 'ledger_accounting_sync_logs';

    protected $fillable = ['uuid', 'company_uuid', 'connection_uuid', 'sync_job_uuid', 'level', 'summary', 'attempt', 'provider_status', 'provider_body', 'correlation_id', 'duration_ms'];

    protected $casts = [
        'attempt'         => 'integer',
        'provider_status' => 'integer',
        'duration_ms'     => 'integer',
    ];

    /**
     * Write a line to a connection's log.
     *
     * @param array<string, mixed> $attributes sync_job_uuid, attempt, provider_status, provider_body, correlation_id, duration_ms
     * @param bool                 $daily      skip it when the same line was written for this connection in the last
     *                                         day: for something a poll would otherwise repeat every time it runs
     */
    public static function note(AccountingConnection $connection, string $level, string $summary, array $attributes = [], bool $daily = false): ?static
    {
        $summary = Str::limit($summary, static::SUMMARY_LIMIT - 3);

        if ($daily && static::query()->where('connection_uuid', $connection->uuid)->where('summary', $summary)->where('created_at', '>', now()->subDay())->exists()) {
            return null;
        }

        if (isset($attributes['provider_body'])) {
            $attributes['provider_body'] = mb_substr((string) $attributes['provider_body'], 0, static::BODY_LIMIT);
        }

        return static::create(array_merge($attributes, [
            'company_uuid'    => $connection->company_uuid,
            'connection_uuid' => $connection->uuid,
            'level'           => $level,
            'summary'         => $summary,
        ]));
    }
}
