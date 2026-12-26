<?php

declare(strict_types=1);

namespace MeShaon\RequestAnalytics\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MeShaon\RequestAnalytics\Models\AnalyticsDailyRollup;
use MeShaon\RequestAnalytics\Models\RequestAnalytics;
use MeShaon\RequestAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ArchiveAnalyticsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('request-analytics.archive.after_days', 90);
        config()->set('request-analytics.archive.table', 'analytics_daily_rollups');
    }

    #[Test]
    public function it_archives_and_prunes_old_rows(): void
    {
        $this->makeRow(['path' => '/old', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);
        $this->makeRow(['path' => '/recent', 'session_id' => 's2', 'visited_at' => now()->subDays(10)]);

        $this->artisan('request-analytics:archive')
            ->expectsOutputToContain('Archived 1 row')
            ->expectsOutputToContain('Pruned 1 raw row')
            ->assertSuccessful();

        $this->assertSame(1, RequestAnalytics::count());
        $this->assertSame('/recent', RequestAnalytics::first()->path);
        $this->assertSame(1, AnalyticsDailyRollup::count());
    }

    #[Test]
    public function it_reports_when_there_is_nothing_to_archive(): void
    {
        $this->makeRow(['path' => '/recent', 'session_id' => 's1', 'visited_at' => now()->subDays(5)]);

        $this->artisan('request-analytics:archive')
            ->expectsOutputToContain('Nothing to archive')
            ->assertSuccessful();

        $this->assertSame(0, AnalyticsDailyRollup::count());
        $this->assertSame(1, RequestAnalytics::count());
    }

    #[Test]
    public function it_leaves_raw_rows_in_place_on_a_dry_run(): void
    {
        $this->makeRow(['path' => '/old', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        $this->artisan('request-analytics:archive', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        // Rolled up, but not pruned.
        $this->assertSame(1, AnalyticsDailyRollup::count());
        $this->assertSame(1, RequestAnalytics::count());
    }

    #[Test]
    public function it_honours_the_days_option(): void
    {
        $this->makeRow(['path' => '/forty', 'session_id' => 's1', 'visited_at' => now()->subDays(40)]);

        $this->artisan('request-analytics:archive', ['--days' => 30])
            ->expectsOutputToContain('Archived 1 row')
            ->assertSuccessful();

        $this->assertSame(1, AnalyticsDailyRollup::count());
        $this->assertSame(0, RequestAnalytics::count());
    }

    #[Test]
    public function it_rejects_a_negative_days_option(): void
    {
        $this->artisan('request-analytics:archive', ['--days' => -1])
            ->expectsOutputToContain('must be a positive number of days')
            ->assertFailed();

        $this->assertSame(0, AnalyticsDailyRollup::count());
    }

    #[Test]
    public function it_rejects_a_zero_days_option(): void
    {
        // Zero would archive and prune today's own rows.
        $this->makeRow(['path' => '/today', 'session_id' => 's1', 'visited_at' => now()]);

        $this->artisan('request-analytics:archive', ['--days' => 0])
            ->expectsOutputToContain('must be a positive number of days')
            ->assertFailed();

        $this->assertSame(0, AnalyticsDailyRollup::count());
        $this->assertSame(1, RequestAnalytics::count());
    }

    #[Test]
    public function it_is_safe_to_run_twice(): void
    {
        $this->makeRow(['path' => '/old', 'session_id' => 's1', 'visited_at' => now()->subDays(120)]);

        $this->artisan('request-analytics:archive')->assertSuccessful();
        $this->artisan('request-analytics:archive')->assertSuccessful();

        $this->assertSame(1, AnalyticsDailyRollup::count());
        $this->assertSame(1, (int) AnalyticsDailyRollup::sum('views'));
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
