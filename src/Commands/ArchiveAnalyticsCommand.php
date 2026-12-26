<?php

declare(strict_types=1);

namespace MeShaon\RequestAnalytics\Commands;

use Illuminate\Console\Command;
use MeShaon\RequestAnalytics\Services\RollupArchiver;

/**
 * Rolls raw request rows up into daily buckets and then prunes them.
 *
 * Register this on the scheduler (e.g. daily) so the raw table stays bounded
 * while the dashboard keeps long-term history from the rollup table:
 *
 *     $schedule->command('request-analytics:archive')->daily();
 */
class ArchiveAnalyticsCommand extends Command
{
    public $signature = 'request-analytics:archive
        {--days= : Archive raw rows older than this many days (defaults to the config value)}
        {--dry-run : Roll up only; do not delete the raw rows}';

    public $description = 'Aggregate old request analytics rows into daily rollups and prune the raw rows';

    public function handle(RollupArchiver $archiver): int
    {
        $days = $this->option('days');
        $days = $days === null ? null : (int) $days;

        // A cutoff of zero would archive and prune today's own rows, so only a
        // positive day count is accepted.
        if ($days !== null && $days < 1) {
            $this->error('The --days option must be a positive number of days.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $result = $archiver->archive($days, ! $dryRun);

        if ($result['rows_archived'] === 0) {
            $this->info('Nothing to archive.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%s %d row(s) across %d day(s) into daily rollups.',
            $dryRun ? 'Aggregated' : 'Archived',
            $result['rows_archived'],
            $result['days'],
        ));

        if ($dryRun) {
            $this->warn('Dry run: the raw rows were left in place.');
        } else {
            $this->info(sprintf('Pruned %d raw row(s).', $result['rows_pruned']));
        }

        return self::SUCCESS;
    }
}
