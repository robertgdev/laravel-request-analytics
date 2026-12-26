<?php

declare(strict_types=1);

namespace MeShaon\RequestAnalytics\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use MeShaon\RequestAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class CreateAnalyticsDailyRollupsMigrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The base TestCase creates the table directly. Drop it first so the
     * migration under test is the thing that creates it.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('analytics_daily_rollups');
    }

    #[Test]
    public function it_creates_the_rollup_table_with_its_columns(): void
    {
        $migration = require __DIR__.'/../../database/migrations/create_analytics_daily_rollups_table.php.stub';
        $migration->up();

        $this->assertTrue(Schema::hasTable('analytics_daily_rollups'));

        $columns = Schema::getColumnListing('analytics_daily_rollups');

        foreach ([
            'id',
            'date',
            'request_category',
            'path',
            'country',
            'device',
            'browser',
            'operating_system',
            'referrer_domain',
            'views',
            'unique_visitors',
            'last_archived_at',
        ] as $column) {
            $this->assertContains($column, $columns, "Missing column: {$column}");
        }
    }

    #[Test]
    public function it_is_idempotent_when_the_table_already_exists(): void
    {
        $migration = require __DIR__.'/../../database/migrations/create_analytics_daily_rollups_table.php.stub';

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasTable('analytics_daily_rollups'));
    }

    #[Test]
    public function it_drops_the_table_on_down(): void
    {
        $migration = require __DIR__.'/../../database/migrations/create_analytics_daily_rollups_table.php.stub';

        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasTable('analytics_daily_rollups'));
    }

    #[Test]
    public function it_uses_the_configured_table_name(): void
    {
        config()->set('request-analytics.archive.table', 'custom_rollups');

        $migration = require __DIR__.'/../../database/migrations/create_analytics_daily_rollups_table.php.stub';
        $migration->up();

        $this->assertTrue(Schema::hasTable('custom_rollups'));

        $migration->down();

        Schema::dropIfExists('custom_rollups');
    }
}
