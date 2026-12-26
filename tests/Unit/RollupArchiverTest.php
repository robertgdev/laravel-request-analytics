<?php

declare(strict_types=1);

namespace MeShaon\RequestAnalytics\Tests\Unit;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MeShaon\RequestAnalytics\Models\AnalyticsDailyRollup;
use MeShaon\RequestAnalytics\Models\AnalyticsPageDailyRollup as PageRollup;
use MeShaon\RequestAnalytics\Models\RequestAnalytics;
use MeShaon\RequestAnalytics\Services\AnalyticsService;
use MeShaon\RequestAnalytics\Services\RollupArchiver;
use MeShaon\RequestAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class RollupArchiverTest extends TestCase
{
    use RefreshDatabase;

    private RollupArchiver $archiver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->archiver = app(RollupArchiver::class);

        config()->set('request-analytics.archive.after_days', 90);
        config()->set('request-analytics.archive.table', 'analytics_daily_rollups');
    }

    #[Test]
    public function it_archives_raw_rows_older_than_the_cutoff_and_prunes_them(): void
    {
        // Old rows (should be archived) and recent rows (should stay raw).
        $this->makeRow(['path' => '/old-a', 'visited_at' => now()->subDays(120), 'session_id' => 's1']);
        $this->makeRow(['path' => '/old-a', 'visited_at' => now()->subDays(120), 'session_id' => 's2']);
        $this->makeRow(['path' => '/old-b', 'visited_at' => now()->subDays(100), 'session_id' => 's1']);
        $this->makeRow(['path' => '/recent', 'visited_at' => now()->subDays(10), 'session_id' => 's3']);

        $result = $this->archiver->archive(90, true);

        $this->assertSame(3, $result['rows_archived']);
        $this->assertSame(3, $result['rows_pruned']);

        // Only the recent raw row survives.
        $this->assertSame(1, RequestAnalytics::count());
        $this->assertSame('/recent', RequestAnalytics::first()->path);

        // The rollups hold the archived volume.
        $this->assertSame(3, (int) AnalyticsDailyRollup::sum('views'));
    }

    #[Test]
    public function it_groups_views_per_path_per_day_and_counts_unique_sessions(): void
    {
        $day = now()->subDays(120)->startOfDay();

        // Same path, same day, two sessions (one repeated) => 3 views, 2 unique.
        $this->makeRow(['path' => '/page', 'session_id' => 's1', 'visited_at' => $day->copy()->addHour()]);
        $this->makeRow(['path' => '/page', 'session_id' => 's2', 'visited_at' => $day->copy()->addHours(2)]);
        $this->makeRow(['path' => '/page', 'session_id' => 's1', 'visited_at' => $day->copy()->addHours(3)]);

        // Second day, another path.
        $this->makeRow(['path' => '/other', 'session_id' => 's9', 'visited_at' => $day->copy()->addDay()]);

        $this->archiver->archive(90, true);

        $page = AnalyticsDailyRollup::where('path', '/page')->sole();
        $this->assertSame(3, $page->views);
        $this->assertSame(2, $page->unique_visitors);
        $this->assertSame($day->format('Y-m-d'), $page->date->format('Y-m-d'));

        $other = AnalyticsDailyRollup::where('path', '/other')->sole();
        $this->assertSame(1, $other->views);
        $this->assertSame(1, $other->unique_visitors);
    }

    #[Test]
    public function it_keeps_different_dimension_combinations_apart(): void
    {
        $visitedAt = now()->subDays(120);
        $base = [
            'path' => '/page',
            'session_id' => 's1',
            'visited_at' => $visitedAt,
        ];

        $this->makeRow($base + ['country' => 'US', 'device' => 'Desktop', 'browser' => 'Chrome']);
        $this->makeRow($base + ['country' => 'DE', 'device' => 'Mobile', 'browser' => 'Firefox']);
        $this->makeRow($base + ['country' => 'US', 'device' => 'Desktop', 'browser' => 'Chrome']);

        $this->archiver->archive(90, true);

        $this->assertSame(2, AnalyticsDailyRollup::count());

        $us = AnalyticsDailyRollup::where('country', 'US')->sole();
        $this->assertSame(2, $us->views);

        $de = AnalyticsDailyRollup::where('country', 'DE')->sole();
        $this->assertSame(1, $de->views);
    }

    #[Test]
    public function it_extracts_the_referrer_domain_and_stores_direct_traffic_as_empty(): void
    {
        $visitedAt = now()->subDays(120);

        $this->makeRow([
            'path' => '/from-google',
            'session_id' => 's1',
            'visited_at' => $visitedAt,
            'referrer' => 'https://www.google.com/search?q=test',
        ]);
        $this->makeRow([
            'path' => '/direct',
            'session_id' => 's2',
            'visited_at' => $visitedAt,
            'referrer' => null,
        ]);

        $this->archiver->archive(90, true);

        $fromGoogle = AnalyticsDailyRollup::where('path', '/from-google')->sole();
        $this->assertStringContainsString('google.com', (string) $fromGoogle->referrer_domain);
        $this->assertStringNotContainsString('www.', (string) $fromGoogle->referrer_domain);

        // Direct traffic carries no referrer; it is stored as '' (not null) so
        // the unique bucket index stays effective.
        $direct = AnalyticsDailyRollup::where('path', '/direct')->sole();
        $this->assertSame('', $direct->referrer_domain);
    }

    #[Test]
    public function it_is_idempotent_and_does_not_double_count_on_re_run(): void
    {
        $this->makeRow(['path' => '/page', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);
        $this->makeRow(['path' => '/page', 'session_id' => 's2', 'visited_at' => now()->subDays(120)]);

        // First run archives and prunes.
        $this->archiver->archive(90, true);

        // Second run with no raw rows left must be a no-op.
        $second = $this->archiver->archive(90, true);

        $this->assertSame(0, $second['rows_archived']);
        $this->assertSame(0, $second['rows_pruned']);
        $this->assertSame(2, (int) AnalyticsDailyRollup::sum('views'));
        $this->assertSame(1, AnalyticsDailyRollup::count());
    }

    #[Test]
    public function it_overwrites_an_existing_bucket_instead_of_double_counting(): void
    {
        // Pre-seed a rollup for the same day AND the same dimensions, so any
        // counting error shows as an inflated `views`.
        AnalyticsDailyRollup::create([
            'date' => now()->subDays(120)->format('Y-m-d'),
            'request_category' => 'web',
            'path' => '/page',
            'country' => 'US',
            'device' => 'Desktop',
            'browser' => 'Chrome',
            'operating_system' => 'Linux',
            'referrer_domain' => '',
            'views' => 999,
            'unique_visitors' => 999,
        ]);

        $this->makeRow(['path' => '/page', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        $this->archiver->archive(90, true);

        $this->assertSame(1, AnalyticsDailyRollup::count());

        $rollup = AnalyticsDailyRollup::where('path', '/page')->sole();
        $this->assertSame(1, $rollup->views);
        $this->assertSame(1, $rollup->unique_visitors);
    }

    #[Test]
    public function it_does_not_prune_when_pruning_is_disabled(): void
    {
        $this->makeRow(['path' => '/page', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        $result = $this->archiver->archive(90, false);

        $this->assertSame(1, $result['rows_archived']);
        $this->assertSame(0, $result['rows_pruned']);

        // Raw row still present, rollup still written.
        $this->assertSame(1, RequestAnalytics::count());
        $this->assertSame(1, AnalyticsDailyRollup::count());
    }

    #[Test]
    public function it_does_nothing_when_there_are_no_rows_older_than_the_cutoff(): void
    {
        $this->makeRow(['path' => '/recent', 'session_id' => 's1', 'visited_at' => now()->subDays(5)]);

        $result = $this->archiver->archive(90, true);

        $this->assertSame(0, $result['rows_archived']);
        $this->assertSame(0, $result['rows_pruned']);
        $this->assertSame(0, AnalyticsDailyRollup::count());
        $this->assertSame(1, RequestAnalytics::count());
    }

    #[Test]
    public function it_honours_a_custom_cutoff(): void
    {
        $this->makeRow(['path' => '/thirty', 'session_id' => 's1', 'visited_at' => now()->subDays(40)]);
        $this->makeRow(['path' => '/ten', 'session_id' => 's2', 'visited_at' => now()->subDays(20)]);

        // With a 30-day cutoff only the 40-day-old row is archived.
        $result = $this->archiver->archive(30, true);

        $this->assertSame(1, $result['rows_archived']);
        $this->assertSame('/thirty', AnalyticsDailyRollup::sole()->path);
        $this->assertSame(1, RequestAnalytics::count());
        $this->assertSame('/ten', RequestAnalytics::first()->path);
    }

    #[Test]
    public function it_keeps_raw_and_rolled_up_data_consistent_for_the_same_window(): void
    {
        // The essential guarantee: what the rollup reports equals what the raw
        // table held before pruning, for the archived window.
        $visitedAt = now()->subDays(120);
        $sessions = ['a', 'b', 'c', 'a', 'a'];
        foreach ($sessions as $i => $session) {
            $this->makeRow([
                'path' => '/page',
                'session_id' => $session,
                'visited_at' => $visitedAt->copy()->addMinutes($i),
            ]);
        }

        $rawViews = RequestAnalytics::count();
        $rawUnique = RequestAnalytics::distinct()->count('session_id');

        $this->archiver->archive(90, true);

        $rollup = AnalyticsDailyRollup::sole();
        $this->assertSame($rawViews, $rollup->views);
        $this->assertSame($rawUnique, $rollup->unique_visitors);
    }

    #[Test]
    public function it_prunes_exactly_the_rows_it_archived(): void
    {
        // Invariant: no raw row is deleted without being counted into a rollup.
        $this->makeRow(['path' => '/a', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);
        $this->makeRow(['path' => '/a', 'session_id' => 's2', 'visited_at' => now()->subDays(120)]);
        $this->makeRow(['path' => '/b', 'session_id' => 's3', 'visited_at' => now()->subDays(100)]);
        // A recent row must be left alone and not counted.
        $this->makeRow(['path' => '/recent', 'session_id' => 's4', 'visited_at' => now()->subDays(5)]);

        $result = $this->archiver->archive(90, true);

        $this->assertSame($result['rows_archived'], $result['rows_pruned']);
        $this->assertSame(3, $result['rows_pruned']);
        $this->assertSame(1, RequestAnalytics::count());
        $this->assertSame('/recent', RequestAnalytics::first()->path);
    }

    #[Test]
    public function it_leaves_no_partial_state_when_the_transaction_fails(): void
    {
        $this->makeRow(['path' => '/a', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        // Force the rollup write to blow up after the aggregate has been read.
        $archiver = new class(app(AnalyticsService::class)) extends RollupArchiver
        {
            protected function upsertBucket(object $bucket): void
            {
                throw new \RuntimeException('boom');
            }
        };

        try {
            $archiver->archive(90, true);
            $this->fail('Expected the archive to throw.');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        // The transaction rolled back: no rollups and no pruning.
        $this->assertSame(0, AnalyticsDailyRollup::count());
        $this->assertSame(0, PageRollup::count());
        $this->assertSame(1, RequestAnalytics::count());
    }

    #[Test]
    public function it_writes_the_per_page_rollup_in_the_same_pass(): void
    {
        // Same path, two days, different dimensions: the dimension rollup keeps
        // the cross-product, the page rollup collapses it per page per day.
        $day = now()->subDays(120)->startOfDay();

        $this->makeRow(['path' => '/p', 'country' => 'US', 'session_id' => 's1', 'visited_at' => $day]);
        $this->makeRow(['path' => '/p', 'country' => 'DE', 'session_id' => 's2', 'visited_at' => $day->copy()->addHour()]);
        $this->makeRow(['path' => '/p', 'country' => 'US', 'session_id' => 's3', 'visited_at' => $day->copy()->addDay()]);

        $this->archiver->archive(90, true);

        // Dimension rollup: three distinct country/session buckets across two days.
        $this->assertSame(3, AnalyticsDailyRollup::count());

        // Page rollup: one row per (day x path).
        $this->assertSame(2, PageRollup::count());
        $this->assertSame(2, (int) PageRollup::whereDate('date', $day->format('Y-m-d'))->sole()->path_views);
        $this->assertSame(1, (int) PageRollup::whereDate('date', $day->copy()->addDay()->format('Y-m-d'))->sole()->path_views);
    }

    #[Test]
    public function it_builds_the_driver_specific_date_expression(): void
    {
        // The suite only runs on SQLite, so the pgsql branch would otherwise
        // never execute. Assert the expression per driver directly.
        $archiver = app(RollupArchiver::class);
        $method = new \ReflectionMethod($archiver, 'dateExpression');
        $method->setAccessible(true);

        $connection = \Mockery::mock();
        $connection->shouldReceive('getDriverName')->andReturn('pgsql', 'mysql', 'sqlite');
        DB::shouldReceive('connection')->andReturn($connection);

        $this->assertSame('visited_at::date', $method->invoke($archiver, 'visited_at'));
        $this->assertSame('DATE(visited_at)', $method->invoke($archiver, 'visited_at'));
        $this->assertSame('DATE(visited_at)', $method->invoke($archiver, 'visited_at'));
    }

    #[Test]
    public function it_does_not_prune_a_row_backfilled_during_the_run(): void
    {
        // A row inserted with an old visited_at after the rollup has read its
        // snapshot must not be pruned — it was never rolled up. Deleting by the
        // `visited_at <= cutoff` predicate again would remove it and lose it.
        $this->makeRow(['path' => '/old', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        $archiver = new class(app(AnalyticsService::class)) extends RollupArchiver
        {
            public bool $injected = false;

            protected function upsertBucket(object $bucket): void
            {
                parent::upsertBucket($bucket);

                if (! $this->injected) {
                    $this->injected = true;

                    // Simulate a concurrent backfill of an old-dated row while
                    // the archive is mid-run.
                    RequestAnalytics::create([
                        'path' => '/backfill',
                        'page_title' => 'T',
                        'ip_address' => '127.0.0.1',
                        'operating_system' => 'Linux',
                        'browser' => 'Chrome',
                        'device' => 'Desktop',
                        'screen' => '1920x1080',
                        'referrer' => null,
                        'country' => 'US',
                        'city' => 'NYC',
                        'language' => 'en-US',
                        'query_params' => '[]',
                        'session_id' => 's9',
                        'visitor_id' => 'visitor',
                        'user_id' => null,
                        'http_method' => 'GET',
                        'request_category' => 'web',
                        'response_time' => 100,
                        'visited_at' => now()->subDays(130),
                    ]);
                }
            }
        };

        $result = $archiver->archive(90, true);

        // Only the row that was rolled up is pruned; the backfill survives.
        $this->assertSame($result['rows_archived'], $result['rows_pruned']);
        $this->assertSame(1, RequestAnalytics::count());
        $this->assertSame('/backfill', RequestAnalytics::first()->path);
        $this->assertFalse(AnalyticsDailyRollup::where('path', '/backfill')->exists());

        // The next run picks the leftover up — no permanent orphan.
        $second = $this->archiver->archive(90, true);
        $this->assertSame(1, $second['rows_archived']);
        $this->assertSame(1, $second['rows_pruned']);
        $this->assertSame(0, RequestAnalytics::count());
        $this->assertTrue(AnalyticsDailyRollup::where('path', '/backfill')->exists());
    }

    #[Test]
    public function it_prunes_all_snapshot_rows_even_with_gaps_in_the_ids(): void
    {
        // Delete a middle row so the remaining ids are non-contiguous; the
        // `id <= max` bound must still catch every old row.
        $this->makeRow(['path' => '/a', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);
        $middle = $this->makeRow(['path' => '/b', 'session_id' => 's2', 'visited_at' => now()->subDays(120)]);
        $this->makeRow(['path' => '/c', 'session_id' => 's3', 'visited_at' => now()->subDays(120)]);

        $middle->delete(); // creates a gap in the id sequence

        $result = $this->archiver->archive(90, true);

        $this->assertSame(2, $result['rows_pruned']);
        $this->assertSame(0, RequestAnalytics::count());
    }

    #[Test]
    public function it_stores_missing_dimensions_as_empty_strings_so_the_unique_index_holds(): void
    {
        // A NULL dimension would defeat the UNIQUE index (SQL treats NULLs as
        // distinct) and a re-run would insert a duplicate bucket. The archiver
        // must persist '' instead so the bucket is genuinely unique.
        $this->makeRow([
            'path' => '/p',
            'session_id' => 's1',
            'country' => null,
            'device' => null,
            'browser' => null,
            'operating_system' => null,
            'referrer' => null,
            'visited_at' => now()->subDays(120),
        ]);

        $this->archiver->archive(90, true);

        $row = AnalyticsDailyRollup::sole();
        $this->assertSame('', $row->country);
        $this->assertSame('', $row->device);
        $this->assertSame('', $row->getRawOriginal('country'));

        // Forcing a second identical row through the DB must now be rejected by
        // the unique index, proving the index is actually effective.
        $this->expectException(UniqueConstraintViolationException::class);

        AnalyticsDailyRollup::create([
            'date' => now()->subDays(120)->format('Y-m-d'),
            'request_category' => 'web',
            'path' => '/p',
            'country' => '',
            'device' => '',
            'browser' => '',
            'operating_system' => '',
            'referrer_domain' => '',
            'views' => 1,
            'unique_visitors' => 1,
        ]);
    }

    #[Test]
    public function it_keeps_a_bucket_with_a_missing_dimension_unique_across_runs(): void
    {
        $attributes = [
            'path' => '/direct',
            'session_id' => 's1',
            'device' => null,
            'referrer' => null,
            'visited_at' => now()->subDays(120),
        ];

        $this->makeRow($attributes);
        $this->archiver->archive(90, false); // roll up, keep raw
        $this->makeRow($attributes);
        $this->archiver->archive(90, true);

        // Missing dimensions must not multiply the rows.
        $this->assertSame(1, AnalyticsDailyRollup::count());
        $this->assertSame(2, (int) AnalyticsDailyRollup::sum('views'));
    }

    #[Test]
    public function it_truncates_over_long_dimensions_to_the_column_width(): void
    {
        // The source columns are TEXT; the rollup columns are sized to keep the
        // UNIQUE key inside InnoDB's index limit. A long path must be cut, not
        // rejected by MySQL strict mode.
        $longPath = '/'.str_repeat('a', 400);

        $this->makeRow([
            'path' => $longPath,
            'session_id' => 's1',
            'visited_at' => now()->subDays(120),
        ]);

        $this->archiver->archive(90, true);

        $row = AnalyticsDailyRollup::sole();
        $this->assertSame(191, mb_strlen($row->path));
        $this->assertSame(191, mb_strlen(PageRollup::sole()->path));
    }

    private function makeRow(array $overrides = []): RequestAnalytics
    {
        return RequestAnalytics::create(array_merge([
            'path' => '/path',
            'page_title' => 'Title',
            'ip_address' => '127.0.0.1',
            'operating_system' => 'Linux',
            'browser' => 'Chrome',
            'device' => 'Desktop',
            'screen' => '1920x1080',
            'referrer' => null,
            'country' => 'US',
            'city' => 'NYC',
            'language' => 'en-US',
            'query_params' => '[]',
            'session_id' => 'session',
            'visitor_id' => 'visitor',
            'user_id' => null,
            'http_method' => 'GET',
            'request_category' => 'web',
            'response_time' => 100,
            'visited_at' => now()->subDays(120),
        ], $overrides));
    }
}
