<?php

declare(strict_types=1);

namespace SilverShop\Import\Task;

use SilverShop\Import\Model\ImportRun;
use SilverShop\Import\Model\ImportStagingRecord;
use SilverShop\Import\Support\RecordStatus;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Housekeeping: drop settled staging rows and old run logs so a high-frequency feed (K3 stock every 15
 * min) doesn't accrete. Applied/Skipped staging rows are prunable; Pending/Failed rows are kept (they are
 * still actionable). Cron-scheduled alongside the queue processor.
 */
class PruneImportRecordsTask extends BuildTask
{
    use Configurable;

    /**
     * Keep settled (Applied/Skipped) staging rows this many days. 0 = never prune staging.
     */
    private static int $keep_staging_days = 30;

    /**
     * Keep run logs this many days (their lines cascade-delete). 0 = never prune runs.
     */
    private static int $keep_run_days = 180;

    protected static string $commandName = 'SilverShop-Import-Prune';

    protected string $title = 'Import: prune settled staging rows and old run logs';

    protected static string $description =
        'Deletes Applied/Skipped staging rows older than keep_staging_days and run logs older than '
        . 'keep_run_days. Pending/Failed staging rows are kept.';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $nowTs = strtotime((string) DBDatetime::now()->getValue());

        $stagingDays = (int) self::config()->get('keep_staging_days');
        $prunedStaging = 0;
        if ($stagingDays > 0) {
            $cutoff = date('Y-m-d H:i:s', $nowTs - $stagingDays * 86400);
            $rows = ImportStagingRecord::get()->filter([
                'Status' => [RecordStatus::APPLIED, RecordStatus::SKIPPED],
                'LastEdited:LessThan' => $cutoff,
            ]);
            foreach ($rows as $row) {
                $row->delete();
                $prunedStaging++;
            }
            $output->writeln(sprintf('Staging: kept %d days (cutoff %s) — removed %d row(s).', $stagingDays, $cutoff, $prunedStaging));
        }

        $runDays = (int) self::config()->get('keep_run_days');
        $prunedRuns = 0;
        if ($runDays > 0) {
            $cutoff = date('Y-m-d H:i:s', $nowTs - $runDays * 86400);
            $runs = ImportRun::get()->filter('StartedAt:LessThan', $cutoff);
            foreach ($runs as $run) {
                $run->delete();
                $prunedRuns++;
            }
            $output->writeln(sprintf('Runs: kept %d days (cutoff %s) — removed %d run(s).', $runDays, $cutoff, $prunedRuns));
        }

        $output->writeln(sprintf('Done. %d staging row(s), %d run(s) removed.', $prunedStaging, $prunedRuns));

        return Command::SUCCESS;
    }
}
