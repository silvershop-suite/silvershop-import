<?php

declare(strict_types=1);

namespace SilverShop\Import\Job;

use SilverShop\Import\Model\ImportCursor;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Model\ImportRun;
use SilverShop\Import\Service\ImportEngine;
use SilverShop\Import\Source\ImportContext;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * One scheduled run of one profile + domain, every {@code ScheduleIntervalMins} (one waiting per profile + domain at
 * a time). It runs a DELTA pull (the profile's cursor supplies the `since`), so between runs only changed records are
 * fetched.
 *
 * It keeps itself going: each run plans the next one for its domain before it does its work, so the next one is there
 * whatever happens to this one. Saving a profile with an interval starts it, and so does a database build when it is
 * gone (never started, stopped by an error, or the 1.1 job that only ran once), unless somebody paused it in the CMS.
 * A profile that is switched off, set to 0 minutes or no longer syncs the domain stops it. Only the queue has to be run
 * from cron. Mirrors {@code silvershop-suite/stock-alerts}' {@code ScanStockAlertsJob}.
 */
class ImportSyncJob extends AbstractQueuedJob
{
    use Configurable;

    /**
     * Finished runs are kept this long in the list of jobs, then removed. The import runs themselves (ImportRun) are
     * the history; {@code SilverShop-Import-Prune} tidies those.
     */
    private static int $keep_finished_days = 7;

    public function __construct(int $profileID = 0, string $domain = '')
    {
        if ($profileID > 0) {
            $this->profileID = $profileID;
            $this->domain = $domain;
            $this->importSignature = self::signature($profileID, $domain);
        }
    }

    public function getTitle(): string
    {
        return _t(self::class . '.TITLE', 'Import sync (profile {id}, {domain})', [
            'id' => (int) $this->profileID,
            'domain' => (string) $this->domain,
        ]);
    }

    public function getJobType(): string
    {
        return QueuedJob::QUEUED;
    }

    public function process(): void
    {
        $this->currentStep++;

        $profile = ImportProfile::get()->byID((int) $this->profileID);
        $domain = (string) $this->domain;
        if (!$profile instanceof ImportProfile || !self::isScheduledProfile($profile, $domain)) {
            $this->addMessage('Profile missing, switched off, set to manual, or no longer syncing this domain — nothing run.');
            $this->isComplete = true;

            return;
        }

        // The next one first: then it is there whatever happens to this one. While this one runs it doesn't count.
        if (!self::isWaitingFor((int) $profile->ID, $domain)) {
            self::queueFor($profile, $domain, self::minutesFromNow(self::interval($profile)));
        }

        $cursor = ImportCursor::forProfileDomain($profile, $domain);
        $since = $cursor->LastTimestamp !== '' ? (string) $cursor->LastTimestamp : null;

        $run = ImportEngine::create()->run(new ImportContext(
            $profile,
            $domain,
            false,
            $since,
            ImportContext::TRIGGER_CRON
        ));

        $this->addMessage(
            sprintf('[%s] %s — %s', $domain, (string) $run->Status, (string) $run->Summary),
            $run->Status === ImportRun::STATUS_SUCCESS ? 'INFO' : 'WARNING'
        );
        $this->cleanUp();
        $this->isComplete = true;
    }

    /**
     * Plan the next run for every domain of a profile, unless one is already waiting for that domain (also when
     * somebody paused it in the CMS). Nothing when the profile is switched off or its interval is 0 (manual). With
     * {@code $soon} they are due on the next run of the queue (a database build); otherwise one interval from now.
     * Returns how many it planned.
     */
    public static function scheduleNextFor(ImportProfile $profile, bool $soon = false): int
    {
        if (!$profile->exists() || !$profile->Enabled || self::interval($profile) === 0) {
            return 0;
        }

        $startAfter = self::minutesFromNow($soon ? 0 : self::interval($profile));
        $planned = 0;
        foreach ($profile->domainsList() as $domain) {
            if (!self::isWaitingFor((int) $profile->ID, $domain, QueuedJob::STATUS_PAUSED)) {
                self::queueFor($profile, $domain, $startAfter);
                $planned++;
            }
        }

        return $planned;
    }

    /**
     * Whether a job for this profile + domain is already queued or running.
     */
    public static function isScheduledFor(int $profileID, string $domain): bool
    {
        return self::isWaitingFor($profileID, $domain, QueuedJob::STATUS_RUN, QueuedJob::STATUS_PAUSED);
    }

    /**
     * Whether a run for this profile + domain is still to come. One that is running doesn't count: it has planned the
     * next one itself, and while it does that it would only see itself.
     */
    private static function isWaitingFor(int $profileID, string $domain, string ...$orStatus): bool
    {
        return QueuedJobDescriptor::get()
            ->filter([
                'Implementation' => self::class,
                'JobStatus' => [QueuedJob::STATUS_NEW, QueuedJob::STATUS_INIT, QueuedJob::STATUS_WAIT, ...$orStatus],
                // Exactly this profile and domain: the signature is a string in the serialised job data.
                'SavedJobData:PartialMatch' => '"' . self::signature($profileID, $domain) . '"',
            ])
            ->exists();
    }

    private static function isScheduledProfile(ImportProfile $profile, string $domain): bool
    {
        return $profile->Enabled
            && self::interval($profile) > 0
            && in_array($domain, $profile->domainsList(), true);
    }

    private static function interval(ImportProfile $profile): int
    {
        return max(0, (int) $profile->ScheduleIntervalMins);
    }

    private static function queueFor(ImportProfile $profile, string $domain, string $startAfter): void
    {
        // As nobody: a job runs as the person who planned it, and a sync is not theirs.
        QueuedJobService::singleton()->queueJob(new ImportSyncJob((int) $profile->ID, $domain), $startAfter, 0);
    }

    private static function minutesFromNow(int $minutes): string
    {
        return date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + $minutes * 60);
    }

    private static function signature(int $profileID, string $domain): string
    {
        return sprintf('importsig:P%dD%s', $profileID, $domain);
    }

    private function cleanUp(): void
    {
        $days = max(1, (int) static::config()->get('keep_finished_days'));
        $finished = QueuedJobDescriptor::get()->filter([
            'Implementation' => self::class,
            'JobStatus' => QueuedJob::STATUS_COMPLETE,
            'JobFinished:LessThan' => self::minutesFromNow(-$days * 24 * 60),
        ]);
        foreach ($finished->limit(100)->toArray() as $job) {
            $job->delete();
        }
    }
}
