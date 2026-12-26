<?php

namespace MeShaon\RequestAnalytics\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A daily bucket of already-pruned request rows.
 *
 * One row per (date × request_category × path × country × device × browser ×
 * operating_system × referrer_domain). Rollups are what survives after the raw
 * `request_analytics` rows are deleted, so the dashboard can still answer
 * top-pages / top-referrers / device / country / browser questions for periods
 * older than the raw retention window.
 */
class AnalyticsDailyRollup extends Model
{
    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = [
        'date' => 'date',
        'views' => 'integer',
        'unique_visitors' => 'integer',
        'last_archived_at' => 'datetime',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('request-analytics.archive.table', 'analytics_daily_rollups'));

        if ($connection = config('request-analytics.database.connection')) {
            $this->setConnection($connection);
        }
    }

    public function scopeForDateRange(Builder $query, $start, $end): Builder
    {
        return $query->whereBetween('date', [
            Carbon::parse($start)->startOfDay(),
            Carbon::parse($end)->endOfDay(),
        ]);
    }

    public function scopeForCategory(Builder $query, ?string $category): Builder
    {
        return $query->when($category, fn (Builder $q, string $c) => $q->where('request_category', $c));
    }
}
