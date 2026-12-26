<?php

namespace MeShaon\RequestAnalytics\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Per-page, per-day rollup of already-pruned request rows.
 *
 * One row per (date × request_category × path). This is the page-centric view
 * of the archive: where {@see AnalyticsDailyRollup} keeps the full dimension
 * cross-product, this keeps a compact row per page so the dashboard's
 * top-pages widget can be answered for periods older than the raw retention
 * window without scanning every dimension combination.
 */
class AnalyticsPageDailyRollup extends Model
{
    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = [
        'date' => 'date',
        'path_views' => 'integer',
        'unique_visitors' => 'integer',
        'last_archived_at' => 'datetime',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('request-analytics.archive.page_table', 'analytics_page_daily_rollups'));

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

    /**
     * Sum the per-day rows up to one row per path, ordered by views desc — the
     * shape the dashboard's top-pages widget consumes (`path` + `views`), and
     * the same shape as AnalyticsService::getTopPages().
     *
     * Note: this deliberately does not expose a unique-visitor total. Uniqueness
     * is only meaningful per day (the value stored on each row); a visitor who
     * returns on a second day appears in two rows, so summing the per-day
     * counts would overstate the range total.
     */
    public function scopeTopPages(Builder $query, int $limit = 10): Builder
    {
        return $query
            ->select('path')
            ->selectRaw('SUM(path_views) as views')
            ->groupBy('path')
            ->orderByDesc('views')
            ->limit($limit);
    }
}
