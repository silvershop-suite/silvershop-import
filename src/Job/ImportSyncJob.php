<?php

declare(strict_types=1);

namespace SilverShop\Import\Job;

use SilverShop\Import\Model\ImportCursor;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Service\ImportEngine;
use SilverShop\Import\Source\ImportContext;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * One scheduled run of one profile + domain, re-queued {@code ScheduleIntervalMins} ahead (one per
 * profile+domain at a time). Mirrors product-feed's {@code GenerateProductFeedJob}: arm it with
 * {@code SilverShop-Import-Run --schedule}, and an OS cron processing the queue drives it from there.
 *
 * It runs a DELTA pull (the profile's cursor supplies the `since`), so between runs only changed records
 * are fetched.
 */
class ImportSyncJob extends AbstractQueuedJob
{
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
        if (!$profile instanceof ImportProfile || !$profile->Enabled) {
            $this->addMessage('Profile missing or disabled — nothing run.');
            $this->isComplete = true;

            return;
        }

        $domain = (string) $this->domain;
        $cursor = ImportCursor::forProfileDomain($profile, $domain);
        $since = $cursor->LastTimestamp !== '' ? (string) $cursor->LastTimestamp : null;

        $run = ImportEngine::create()->run(new ImportContext(
            $profile,
            $domain,
            false,
            $since,
            ImportContext::TRIGGER_CRON
        ));

        $this->addMessage(sprintf('[%s] %s — %s', $domain, (string) $run->Status, (string) $run->Summary));
        $this->isComplete = true;

        self::scheduleNextFor($profile);
    }

    /**
     * (Re-)arm one recurring job per domain for a profile, honouring its interval. No-op when the interval
     * is 0 (manual) or a job for that profile+domain is already queued.
     */
    public static function scheduleNextFor(ImportProfile $profile): void
    {
        $mins = max(0, (int) $profile->ScheduleIntervalMins);
        if ($mins === 0 || !$profile->Enabled) {
            return;
        }

        $startAfter = date('Y-m-d H:i:s', strtotime('+' . $mins . ' minutes', strtotime(DBDatetime::now()->getValue())));

        foreach ($profile->domainsList() as $domain) {
            if (!self::isScheduledFor((int) $profile->ID, $domain)) {
                QueuedJobService::singleton()->queueJob(new ImportSyncJob((int) $profile->ID, $domain), $startAfter);
            }
        }
    }

    /**
     * Whether a job for this profile + domain is already queued or running (so duplicates never pile up).
     */
    public static function isScheduledFor(int $profileID, string $domain): bool
    {
        return QueuedJobDescriptor::get()
            ->filter([
                'Implementation' => self::class,
                'JobStatus' => [
                    QueuedJob::STATUS_NEW,
                    QueuedJob::STATUS_INIT,
                    QueuedJob::STATUS_RUN,
                    QueuedJob::STATUS_WAIT,
                    QueuedJob::STATUS_PAUSED,
                ],
                'SavedJobData:PartialMatch' => self::signature($profileID, $domain),
            ])
            ->exists();
    }

    private static function signature(int $profileID, string $domain): string
    {
        return sprintf('importsig:P%dD%s', $profileID, $domain);
    }
}
