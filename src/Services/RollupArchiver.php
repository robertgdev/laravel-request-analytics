<?php

declare(strict_types=1);

namespace MeShaon\RequestAnalytics\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MeShaon\RequestAnalytics\Models\AnalyticsDailyRollup;
use MeShaon\RequestAnalytics\Models\AnalyticsPageDailyRollup;

/**
 * Aggregates raw `request_analytics` rows into daily buckets before they are
 * pruned, so the dashboard keeps long-term history without keeping every raw
 * row.
 *
 * Two rollups are written in one pass:
 *   - the full dimension rollup ({@see AnalyticsDailyRollup}), one row per
 *     date × every dimension, for top-referrers / devices / browsers / etc;
 *   - the per-page rollup ({@see AnalyticsPageDailyRollup}), one row per
 *     date × request_category × path, for the top-pages widget.
 *
 * The flow, per invocation:
 *   1. Work out the cutoff — raw rows visited on or before this moment are
 *      "old enough" to leave raw storage.
 *   2. Group those rows by (date × dimensions) and upsert the counts into the
 *      rollup table, and again by (date × category × path) into the page table.
 *   3. Delete the raw rows that were just aggregated.
 *
 * Step 2 is idempotent: re-running it for a day that is already rolled up
 * overwrites that day's buckets instead of double-counting. The rollup writes
 * and the prune run in one transaction and the prune is bounded to the snapshot
 * the rollup read (by max id), so a row is never deleted without first being
 * rolled up — even if a row with an old date is inserted mid-run.
 */
class RollupArchiver
{
    public function __construct(protected AnalyticsService $analyticsService) {}

    /**
     * Archive raw rows older than the configured cutoff, then prune them.
     *
     * @param  int|null  $olderThanDays  Override for `request-analytics.archive.after_days`.
     * @param  bool  $prune  When false, only roll up and leave the raw rows in place.
     * @return array{days: int, rows_archived: int, rows_pruned: int}
     */
    public function archive(?int $olderThanDays = null, bool $prune = true): array
    {
        $days = $olderThanDays ?? (int) config('request-analytics.archive.after_days', 90);
        $cutoff = Carbon::now()->subDays($days)->endOfDay();

        $connection = config('request-analytics.database.connection');
        $sourceTable = config('request-analytics.database.table', 'request_analytics');

        $hasOldRows = DB::connection($connection)
            ->table($sourceTable)
            ->where('visited_at', '<=', $cutoff)
            ->exists();

        if (! $hasOldRows) {
            return ['days' => 0, 'rows_archived' => 0, 'rows_pruned' => 0];
        }

        $dimensionAggregate = $this->buildAggregateQuery($connection, $sourceTable, $cutoff);
        $pageAggregate = $this->buildPageAggregateQuery($connection, $sourceTable, $cutoff);

        $rowsArchived = 0;
        $rowsPruned = 0;
        $archivedDays = [];

        // Roll up and prune in one transaction, and bound the prune to the rows
        // that existed when the rollup read its snapshot. The upper bound is the
        // max id seen at snapshot time: a row backfilled with an old visited_at
        // during the run gets a higher id and is therefore NOT pruned — it is
        // left for the next run instead of being deleted without ever being
        // rolled up. Matching the delete to `visited_at <= cutoff` alone would
        // remove that row and silently lose it.
        DB::connection($connection)->transaction(function () use ($dimensionAggregate, $pageAggregate, $connection, $sourceTable, $cutoff, $prune, &$rowsArchived, &$rowsPruned, &$archivedDays): void {
            $snapshotMaxId = (int) DB::connection($connection)
                ->table($sourceTable)
                ->where('visited_at', '<=', $cutoff)
                ->max('id');

            // get() rather than cursor(): the result is already grouped, so it is
            // bounded by the number of distinct buckets, not raw rows. Streaming
            // it with cursor() would hold an unbuffered statement open while we
            // issue writes on the same connection, which breaks on MySQL when
            // buffered queries are disabled.
            foreach ($dimensionAggregate->get() as $bucket) {
                $this->upsertBucket($bucket);
                $rowsArchived += (int) $bucket->views;
                $archivedDays[$this->normaliseDate($bucket->date)] = true;
            }

            foreach ($pageAggregate->get() as $page) {
                $this->upsertPageBucket($page);
            }

            if ($prune) {
                $rowsPruned = DB::connection($connection)
                    ->table($sourceTable)
                    ->where('visited_at', '<=', $cutoff)
                    ->where('id', '<=', $snapshotMaxId)
                    ->delete();
            }
        });

        return [
            'days' => count($archivedDays),
            'rows_archived' => $rowsArchived,
            'rows_pruned' => $rowsPruned,
        ];
    }

    /**
     * One grouped query returning every (day × dimension) bucket to archive.
     * The driver-specific date extraction and referrer-domain parsing mirror
     * AnalyticsService so a rollup means the same thing as the live dashboard.
     */
    protected function buildAggregateQuery(?string $connection, string $sourceTable, Carbon $cutoff)
    {
        $dateExpression = $this->dateExpression('visited_at');
        $domainExpression = $this->analyticsService->getDomainExpression('referrer');

        $selects = [
            DB::raw("{$dateExpression} as date"),
            'request_category',
            DB::raw('path as path'),
            DB::raw('country as country'),
            DB::raw('device as device'),
            DB::raw('browser as browser'),
            DB::raw('operating_system as operating_system'),
            DB::raw("{$domainExpression} as referrer_domain"),
            DB::raw('COUNT(*) as views'),
            DB::raw('COUNT(DISTINCT session_id) as unique_visitors'),
        ];

        $groupBy = [
            DB::raw($dateExpression),
            DB::raw('request_category'),
            DB::raw('path'),
            DB::raw('country'),
            DB::raw('device'),
            DB::raw('browser'),
            DB::raw('operating_system'),
            DB::raw($domainExpression),
        ];

        return DB::connection($connection)
            ->table($sourceTable)
            ->select($selects)
            ->where('visited_at', '<=', $cutoff)
            ->groupBy($groupBy);
    }

    /**
     * One grouped query returning every (day × request_category × path) bucket
     * for the per-page rollup.
     */
    protected function buildPageAggregateQuery(?string $connection, string $sourceTable, Carbon $cutoff)
    {
        $dateExpression = $this->dateExpression('visited_at');

        return DB::connection($connection)
            ->table($sourceTable)
            ->select([
                DB::raw("{$dateExpression} as date"),
                'request_category',
                DB::raw('path as path'),
                DB::raw('COUNT(*) as path_views'),
                DB::raw('COUNT(DISTINCT session_id) as unique_visitors'),
            ])
            ->where('visited_at', '<=', $cutoff)
            ->groupBy([
                DB::raw($dateExpression),
                DB::raw('request_category'),
                DB::raw('path'),
            ]);
    }

    /**
     * Insert one dimension bucket, overwriting the same bucket if it already
     * exists so a re-run never double-counts.
     */
    protected function upsertBucket(object $bucket): void
    {
        $attributes = [
            'date' => Carbon::parse($bucket->date)->startOfDay(),
            'request_category' => $this->dimension($bucket->request_category, 32),
            'path' => $this->dimension($bucket->path, 191),
            'country' => $this->dimension($bucket->country, 64),
            'device' => $this->dimension($bucket->device, 32),
            'browser' => $this->dimension($bucket->browser, 32),
            'operating_system' => $this->dimension($bucket->operating_system, 32),
            'referrer_domain' => $this->dimension($bucket->referrer_domain, 100),
        ];

        $values = [
            'views' => (int) $bucket->views,
            'unique_visitors' => (int) $bucket->unique_visitors,
            'last_archived_at' => Carbon::now(),
        ];

        AnalyticsDailyRollup::query()->updateOrCreate($attributes, $values);
    }

    /**
     * Insert one per-page bucket, overwriting the same bucket if it already
     * exists so a re-run never double-counts.
     */
    protected function upsertPageBucket(object $page): void
    {
        $attributes = [
            'date' => Carbon::parse($page->date)->startOfDay(),
            'request_category' => $this->dimension($page->request_category, 32),
            'path' => $this->dimension($page->path, 191),
        ];

        $values = [
            'path_views' => (int) $page->path_views,
            'unique_visitors' => (int) $page->unique_visitors,
            'last_archived_at' => Carbon::now(),
        ];

        AnalyticsPageDailyRollup::query()->updateOrCreate($attributes, $values);
    }

    /**
     * Normalise a dimension value for storage. A NULL in any dimension column
     * would defeat the UNIQUE index that makes a re-run idempotent, because SQL
     * treats NULLs as distinct — so a missing value is stored as the empty
     * string instead. The dashboard already treats NULL and '' as "unknown" /
     * "(direct)" interchangeably.
     *
     * The value is truncated to the column width: the source columns are TEXT
     * (an unbounded path is legal there) while the rollup columns are sized to
     * keep the UNIQUE key under InnoDB's index limit, so a long path must be cut
     * here or MySQL rejects the insert under strict mode.
     */
    protected function dimension(mixed $value, int $maxLength = 191): string
    {
        return mb_substr((string) ($value ?? ''), 0, $maxLength);
    }

    /**
     * Normalise whatever the driver returned for the date column into Y-m-d.
     * SQLite returns a string, Postgres a date object, MySQL a string.
     */
    protected function normaliseDate(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return Carbon::parse((string) $value)->format('Y-m-d');
    }

    protected function dateExpression(string $column): string
    {
        $connection = config('request-analytics.database.connection');
        $driver = DB::connection($connection)->getDriverName();

        return match ($driver) {
            'pgsql' => "{$column}::date",
            default => "DATE({$column})",
        };
    }
}
