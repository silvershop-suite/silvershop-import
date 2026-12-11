<?php

declare(strict_types=1);

namespace SilverShop\Import\Task;

use SilverShop\Import\Job\ImportSyncJob;
use SilverShop\Import\Model\ImportCursor;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Service\ImportEngine;
use SilverShop\Import\Source\ImportContext;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * CLI / HTTP runner for an import profile — the same work the recurring {@link ImportSyncJob} does, on
 * demand. A manual run is a FULL pull (authoritative); the scheduled job does the delta. {@code --dry-run}
 * stages + simulates without writing; {@code --schedule} arms the recurring job (saving the profile in the CMS and a
 * database build do that too); {@code --reset-cursor} clears the delta cursor so the next scheduled run re-pulls
 * everything. It works the same from cron and from the browser.
 */
class ImportTask extends BuildTask
{
    protected static string $commandName = 'SilverShop-Import-Run';

    protected string $title = 'Import: run a profile';

    protected static string $description =
        'Runs an import profile (--profile=<id|key>). --domain=<name> targets one domain; --dry-run previews; '
        . '--schedule arms the recurring job; --reset-cursor clears the delta cursor.';

    public function getOptions(): array
    {
        return [
            new InputOption('profile', null, InputOption::VALUE_REQUIRED, 'Profile ID or ProfileKey to run.'),
            new InputOption('domain', null, InputOption::VALUE_REQUIRED, 'Only this domain (default: all the profile syncs).'),
            new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Stage + simulate apply; write nothing.'),
            new InputOption('schedule', null, InputOption::VALUE_NONE, 'Arm the recurring background sync for the profile.'),
            new InputOption('reset-cursor', null, InputOption::VALUE_NONE, 'Clear the profile delta cursor(s).'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $profile = $this->resolveProfile((string) ($input->getOption('profile') ?? ''));
        if (!$profile instanceof ImportProfile) {
            $output->writeln('Unknown profile. Available: ' . $this->profileList());

            return Command::FAILURE;
        }

        if ($input->getOption('reset-cursor')) {
            $cleared = 0;
            foreach (ImportCursor::get()->filter('ProfileID', $profile->ID) as $cursor) {
                $cursor->delete();
                $cleared++;
            }
            $output->writeln(sprintf('Cleared %d cursor(s) for "%s".', $cleared, (string) $profile->Title));
        }

        if ($input->getOption('schedule')) {
            $planned = ImportSyncJob::scheduleNextFor($profile);
            $output->writeln(match (true) {
                !$profile->Enabled => 'Not scheduled: the profile is switched off.',
                (int) $profile->ScheduleIntervalMins < 1 => 'Not scheduled: the profile is set to manual (interval 0).',
                default => sprintf(
                    'Recurring sync: %d domain(s) planned, the others were already waiting or are paused.',
                    $planned
                ),
            });

            return Command::SUCCESS;
        }

        $domainOption = (string) ($input->getOption('domain') ?? '');
        $domains = $domainOption !== '' ? [$domainOption] : $profile->domainsList();
        if ($domains === []) {
            $output->writeln('No domains to sync (profile has none configured and the source supports none).');

            return Command::SUCCESS;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $engine = ImportEngine::create();

        foreach ($domains as $domain) {
            // A manual run is a full pull (since = null); the scheduled job does the delta.
            $run = $engine->run(new ImportContext($profile, $domain, $dryRun, null, ImportContext::TRIGGER_MANUAL));
            $output->writeln(sprintf('[%s] %s — %s', $domain, (string) $run->Status, (string) $run->Summary));
        }

        return Command::SUCCESS;
    }

    private function resolveProfile(string $ref): ?ImportProfile
    {
        if ($ref === '') {
            return null;
        }
        if (ctype_digit($ref)) {
            $byId = ImportProfile::get()->byID((int) $ref);
            if ($byId instanceof ImportProfile) {
                return $byId;
            }
        }

        return ImportProfile::get()->filter('ProfileKey', $ref)->first();
    }

    private function profileList(): string
    {
        $rows = [];
        foreach (ImportProfile::get() as $profile) {
            $rows[] = sprintf('%d:%s', (int) $profile->ID, (string) ($profile->ProfileKey ?: $profile->Title));
        }

        return $rows === [] ? '(none configured)' : implode(', ', $rows);
    }
}
