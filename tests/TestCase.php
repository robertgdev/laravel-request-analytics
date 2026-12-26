<?php

namespace MeShaon\RequestAnalytics\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use MeShaon\RequestAnalytics\RequestAnalyticsServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    use RefreshDatabase;

    /**
     * The latest test response (if any).
     *
     * @var TestResponse|null
     */
    public static $latestResponse;

    protected function setUp(): void
    {
        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName): string => 'MeShaon\\RequestAnalytics\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );

        // Ensure the table is created
        $this->createRequestAnalyticsTable();
        $this->createAnalyticsDailyRollupsTable();
        $this->createAnalyticsPageDailyRollupsTable();
    }

    protected function getPackageProviders($app)
    {
        return [
            RequestAnalyticsServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app): void
    {
        config()->set('database.default', 'testing');
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        config()->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        // Test-safe session and cache drivers. The framework defaults (cookie
        // session, database cache) reach for a bound request and a `cache`
        // table that this in-memory database does not have, so any test that
        // touched a session or called Cache::flush() failed depending on the
        // order the suite happened to run in. The array drivers keep both
        // in-process and order-independent.
        config()->set('session.driver', 'array');
        config()->set('cache.default', 'array');

        // Configure package for testing
        config()->set('request-analytics.enabled', true);
        config()->set('request-analytics.database.table', 'request_analytics');
        config()->set('request-analytics.route.name', 'request-analytics.dashboard');
        config()->set('request-analytics.route.pathname', '/analytics');
        config()->set('request-analytics.capture.web', true);
        config()->set('request-analytics.capture.api', true);
        config()->set('request-analytics.queue.enabled', false);
        config()->set('request-analytics.privacy.anonymize_ip', false);
        config()->set('request-analytics.ignore-paths', []);
        config()->set('request-analytics.geolocation.enabled', false);
        config()->set('request-analytics.data.prune_days', 365);

        // Configure authentication for testing
        config()->set('auth.defaults.guard', 'web');
        config()->set('auth.guards.web', [
            'driver' => 'session',
            'provider' => 'users',
        ]);
        config()->set('auth.guards.sanctum', [
            'driver' => 'sanctum',
            'provider' => null,
        ]);

        $migrationPath = __DIR__.'/../database/migrations/';
        $app['migrator']->path($migrationPath);
    }

    protected function createRequestAnalyticsTable(): void
    {
        if (! Schema::hasTable('request_analytics')) {
            Schema::create('request_analytics', function (Blueprint $table): void {
                $table->id();
                $table->text('path');
                $table->text('page_title')->nullable();
                $table->string('ip_address');
                $table->string('operating_system')->nullable();
                $table->string('browser')->nullable();
                $table->string('device')->nullable();
                $table->string('screen')->nullable();
                $table->text('referrer')->nullable();
                $table->string('country')->nullable();
                $table->string('city')->nullable();
                $table->string('language')->nullable();
                $table->text('query_params')->nullable();
                $table->string('session_id');
                $table->string('visitor_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('http_method');
                $table->string('request_category');
                $table->bigInteger('response_time')->nullable();
                $table->timestamp('visited_at');
            });
        }
    }

    protected function createAnalyticsDailyRollupsTable(): void
    {
        if (! Schema::hasTable('analytics_daily_rollups')) {
            Schema::create('analytics_daily_rollups', function (Blueprint $table): void {
                $table->id();
                $table->date('date');
                $table->string('request_category', 32)->default('');
                $table->string('path', 191)->default('');
                $table->string('country', 64)->default('');
                $table->string('device', 32)->default('');
                $table->string('browser', 32)->default('');
                $table->string('operating_system', 32)->default('');
                $table->string('referrer_domain', 100)->default('');
                $table->unsignedBigInteger('views')->default(0);
                $table->unsignedBigInteger('unique_visitors')->default(0);
                $table->timestamp('last_archived_at')->nullable();

                $table->unique(
                    [
                        'date',
                        'request_category',
                        'path',
                        'country',
                        'device',
                        'browser',
                        'operating_system',
                        'referrer_domain',
                    ],
                    'analytics_daily_rollups_dimension_unique'
                );

                $table->index(['date', 'request_category'], 'analytics_daily_rollups_date_category_index');
                $table->index('path', 'analytics_daily_rollups_path_index');
            });
        }
    }

    protected function createAnalyticsPageDailyRollupsTable(): void
    {
        if (! Schema::hasTable('analytics_page_daily_rollups')) {
            Schema::create('analytics_page_daily_rollups', function (Blueprint $table): void {
                $table->id();
                $table->date('date');
                $table->string('request_category')->default('');
                $table->string('path', 191)->default('');
                $table->unsignedBigInteger('path_views')->default(0);
                $table->unsignedBigInteger('unique_visitors')->default(0);
                $table->timestamp('last_archived_at')->nullable();

                $table->unique(
                    ['date', 'request_category', 'path'],
                    'analytics_page_daily_rollups_unique'
                );

                $table->index(['date', 'path'], 'analytics_page_daily_rollups_date_path_index');
            });
        }
    }
}
