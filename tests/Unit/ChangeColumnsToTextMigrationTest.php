<?php

declare(strict_types=1);

namespace MeShaon\RequestAnalytics\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use MeShaon\RequestAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;

class ChangeColumnsToTextMigrationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_runs_without_error_and_preserves_the_columns_on_sqlite(): void
    {
        $migration = require __DIR__.'/../../database/migrations/change_referrer_page_title_path_columns_to_text.php.stub';

        $migration->up();
        $migration->down();

        $columns = Schema::getColumnListing('request_analytics');

        $this->assertContains('path', $columns);
        $this->assertContains('page_title', $columns);
        $this->assertContains('referrer', $columns);
    }

    #[Test]
    public function it_generates_the_mysql_alter_and_prefixed_index_statements(): void
    {
        // MySQL refuses to turn an indexed column into TEXT without a key length.
        // The migration handles this by dropping the `path` indexes, altering the
        // column, then recreating the indexes with a 191-char prefix. These are the
        // statements it runs — asserted directly so the ordering contract is pinned.
        $migration = require __DIR__.'/../../database/migrations/change_referrer_page_title_path_columns_to_text.php.stub';

        $this->assertSame(
            'ALTER TABLE `request_analytics` MODIFY `path` TEXT NOT NULL, MODIFY `page_title` TEXT NULL, MODIFY `referrer` TEXT NULL',
            $this->callMigrationMethod($migration, 'alterStatement', ['mysql', 'request_analytics']),
        );

        $this->assertSame([
            'CREATE INDEX `request_analytics_path_index` ON `request_analytics` (`path`(191))',
            'CREATE INDEX `request_analytics_path_visited_at_index` ON `request_analytics` (`path`(191), `visited_at`)',
        ], $this->callMigrationMethod($migration, 'indexStatements', ['request_analytics']));
    }

    #[Test]
    public function it_generates_the_postgres_alter_statement(): void
    {
        $migration = require __DIR__.'/../../database/migrations/change_referrer_page_title_path_columns_to_text.php.stub';

        $this->assertSame(
            'ALTER TABLE "request_analytics" ALTER COLUMN "path" TYPE TEXT, ALTER COLUMN "page_title" TYPE TEXT, ALTER COLUMN "referrer" TYPE TEXT',
            $this->callMigrationMethod($migration, 'alterStatement', ['pgsql', 'request_analytics']),
        );
    }

    private function callMigrationMethod(object $migration, string $method, array $args): mixed
    {
        $reflection = new ReflectionMethod($migration, $method);

        return $reflection->invoke($migration, ...$args);
    }
}
