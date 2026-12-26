<?php

declare(strict_types=1);

namespace MeShaon\RequestAnalytics\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MeShaon\RequestAnalytics\Models\AnalyticsPageDailyRollup;
use MeShaon\RequestAnalytics\Models\RequestAnalytics;
use MeShaon\RequestAnalytics\Services\RollupArchiver;
use MeShaon\RequestAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class PageRollupArchiverTest extends TestCase
{
    use RefreshDatabase;

    private RollupArchiver $archiver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->archiver = app(RollupArchiver::class);

        config()->set('request-analytics.archive.after_days', 90);
        config()->set('request-analytics.archive.page_table', 'analytics_page_daily_rollups');
    }

    #[Test]
    public function it_writes_a_per_page_row_per_day(): void
    {
        $day = now()->subDays(120)->startOfDay();

        // /page on day 1: 3 views, 2 unique sessions.
        $this->makeRow(['path' => '/page', 'session_id' => 's1', 'visited_at' => $day->copy()->addHour()]);
        $this->makeRow(['path' => '/page', 'session_id' => 's2', 'visited_at' => $day->copy()->addHours(2)]);
        $this->makeRow(['path' => '/page', 'session_id' => 's1', 'visited_at' => $day->copy()->addHours(3)]);

        // /page again on day 2: 1 view.
        $this->makeRow(['path' => '/page', 'session_id' => 's3', 'visited_at' => $day->copy()->addDay()]);

        // /other on day 1: 2 views, 1 unique.
        $this->makeRow(['path' => '/other', 'session_id' => 's4', 'visited_at' => $day->copy()->addHour()]);
        $this->makeRow(['path' => '/other', 'session_id' => 's4', 'visited_at' => $day->copy()->addHours(2)]);

        $this->archiver->archive(90, true);

        // 2 paths x 2 days where /page appears twice => 3 rows total.
        $this->assertSame(3, AnalyticsPageDailyRollup::count());

        $dayOnePage = AnalyticsPageDailyRollup::where('path', '/page')
            ->whereDate('date', $day->format('Y-m-d'))->sole();
        $this->assertSame(3, $dayOnePage->path_views);
        $this->assertSame(2, $dayOnePage->unique_visitors);

        $dayTwoPage = AnalyticsPageDailyRollup::where('path', '/page')
            ->whereDate('date', $day->copy()->addDay()->format('Y-m-d'))->sole();
        $this->assertSame(1, $dayTwoPage->path_views);

        $other = AnalyticsPageDailyRollup::where('path', '/other')->sole();
        $this->assertSame(2, $other->path_views);
        $this->assertSame(1, $other->unique_visitors);
    }

    #[Test]
    public function it_keeps_pages_separate_by_request_category(): void
    {
        $visitedAt = now()->subDays(120);

        $this->makeRow(['path' => '/api/things', 'request_category' => 'api', 'session_id' => 's1', 'visited_at' => $visitedAt]);
        $this->makeRow(['path' => '/api/things', 'request_category' => 'api', 'session_id' => 's2', 'visited_at' => $visitedAt]);
        $this->makeRow(['path' => '/api/things', 'request_category' => 'web', 'session_id' => 's3', 'visited_at' => $visitedAt]);

        $this->archiver->archive(90, true);

        $this->assertSame(2, AnalyticsPageDailyRollup::count());

        $api = AnalyticsPageDailyRollup::where('request_category', 'api')->sole();
        $this->assertSame(2, $api->path_views);

        $web = AnalyticsPageDailyRollup::where('request_category', 'web')->sole();
        $this->assertSame(1, $web->path_views);
    }

    #[Test]
    public function it_totals_per_page_views_across_dimensions(): void
    {
        // Same path, same day, but different country/device/referrer: the page
        // rollup collapses them into one row, unlike the dimension rollup.
        $visitedAt = now()->subDays(120);

        $this->makeRow(['path' => '/p', 'country' => 'US', 'device' => 'Desktop', 'referrer' => 'https://a.com', 'session_id' => 's1', 'visited_at' => $visitedAt]);
        $this->makeRow(['path' => '/p', 'country' => 'DE', 'device' => 'Mobile', 'referrer' => 'https://b.com', 'session_id' => 's2', 'visited_at' => $visitedAt]);

        $this->archiver->archive(90, true);

        $this->assertSame(1, AnalyticsPageDailyRollup::count());

        $page = AnalyticsPageDailyRollup::sole();
        $this->assertSame(2, $page->path_views);
        $this->assertSame(2, $page->unique_visitors);
    }

    #[Test]
    public function it_is_idempotent_on_re_run(): void
    {
        $this->makeRow(['path' => '/p', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        $this->archiver->archive(90, true);
        $this->archiver->archive(90, true);

        $this->assertSame(1, AnalyticsPageDailyRollup::count());
        $this->assertSame(1, (int) AnalyticsPageDailyRollup::sum('path_views'));
    }

    #[Test]
    public function it_overwrites_an_existing_page_bucket(): void
    {
        AnalyticsPageDailyRollup::create([
            'date' => now()->subDays(120)->format('Y-m-d'),
            'request_category' => 'web',
            'path' => '/p',
            'path_views' => 999,
            'unique_visitors' => 999,
        ]);

        $this->makeRow(['path' => '/p', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        $this->archiver->archive(90, true);

        $this->assertSame(1, AnalyticsPageDailyRollup::count());
        $page = AnalyticsPageDailyRollup::sole();
        $this->assertSame(1, $page->path_views);
    }

    #[Test]
    public function it_prunes_page_rows_only_when_pruning_is_enabled(): void
    {
        $this->makeRow(['path' => '/p', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        $this->archiver->archive(90, false);

        // Rolled up, raw kept.
        $this->assertSame(1, AnalyticsPageDailyRollup::count());
        $this->assertSame(1, RequestAnalytics::count());
    }

    #[Test]
    public function the_top_pages_scope_sums_per_day_rows_per_path(): void
    {
        $day = now()->subDays(120)->startOfDay();

        $this->makeRow(['path' => '/a', 'session_id' => 's1', 'visited_at' => $day->copy()->addHour()]);
        $this->makeRow(['path' => '/a', 'session_id' => 's2', 'visited_at' => $day->copy()->addDay()]);
        $this->makeRow(['path' => '/a', 'session_id' => 's2', 'visited_at' => $day->copy()->addDay()]);
        $this->makeRow(['path' => '/b', 'session_id' => 's3', 'visited_at' => $day->copy()->addHour()]);
        $this->makeRow(['path' => '/b', 'session_id' => 's4', 'visited_at' => $day->copy()->addHour()]);
        $this->makeRow(['path' => '/b', 'session_id' => 's4', 'visited_at' => $day->copy()->addHour()]);
        $this->makeRow(['path' => '/b', 'session_id' => 's5', 'visited_at' => $day->copy()->addHour()]);

        $this->archiver->archive(90, true);

        $top = AnalyticsPageDailyRollup::query()->topPages()->get();

        // /b has 4 views total across the day, /a has 3.
        $this->assertSame('/b', $top->first()->path);
        $this->assertSame(4, (int) $top->first()->views);
        $this->assertSame('/a', $top->last()->path);
        $this->assertSame(3, (int) $top->last()->views);
    }

    #[Test]
    public function the_top_pages_scope_honours_date_range_and_limit(): void
    {
        $oldDay = now()->subDays(130)->startOfDay();
        $recentDay = now()->subDays(110)->startOfDay();

        $this->makeRow(['path' => '/old', 'session_id' => 's1', 'visited_at' => $oldDay]);
        $this->makeRow(['path' => '/recent', 'session_id' => 's2', 'visited_at' => $recentDay]);
        $this->makeRow(['path' => '/recent', 'session_id' => 's3', 'visited_at' => $recentDay->copy()->addHour()]);

        $this->archiver->archive(90, true);

        $top = AnalyticsPageDailyRollup::query()
            ->forDateRange($recentDay->format('Y-m-d'), $recentDay->format('Y-m-d'))
            ->topPages()
            ->get();

        $this->assertCount(1, $top);
        $this->assertSame('/recent', $top->first()->path);
        $this->assertSame(2, (int) $top->first()->views);
    }

    #[Test]
    public function unique_visitors_is_accurate_per_day_but_is_not_summed_by_top_pages(): void
    {
        $day = now()->subDays(120)->startOfDay();

        // The same session visits /p on two different days.
        $this->makeRow(['path' => '/p', 'session_id' => 'SAME', 'visited_at' => $day]);
        $this->makeRow(['path' => '/p', 'session_id' => 'SAME', 'visited_at' => $day->copy()->addDay()]);
        $this->makeRow(['path' => '/p', 'session_id' => 'OTHER', 'visited_at' => $day->copy()->addDay()]);

        $this->archiver->archive(90, true);

        // Per day the unique count is correct.
        $rows = AnalyticsPageDailyRollup::orderBy('date')->get();
        $this->assertSame(1, $rows[0]->unique_visitors); // day 1: only SAME
        $this->assertSame(2, $rows[1]->unique_visitors); // day 2: SAME + OTHER

        // The range total is deliberately NOT exposed as a summed unique, because
        // SAME appears on both days and the true distinct count for the range is 2,
        // not 3. The scope returns views only.
        $top = AnalyticsPageDailyRollup::query()->topPages()->sole();
        $this->assertSame(3, (int) $top->views);
        $this->assertArrayNotHasKey('unique_visitors', $top->getAttributes());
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
