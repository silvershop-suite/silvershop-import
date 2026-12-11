<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Job;

use SilverShop\Import\Job\ImportSyncJob;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Model\ImportRun;
use SilverShop\Import\Service\ImportEngine;
use SilverShop\Import\Tests\Fake\BrokenEngine;
use SilverShop\Import\Tests\Support\ImportFixtures;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * A scheduled profile syncs again and again from cron, every domain at its own interval, and never has more than one
 * run waiting per domain. In 1.1 the job planned the next one while it was running itself, saw itself, and planned
 * nothing: a profile with one domain synced once; with two, each domain ran every other interval.
 */
class SyncKeepsRepeatingTest extends SapphireTest
{
    use ImportFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImport();
        DBDatetime::set_mock_now('2026-12-11 09:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testOneDomainKeepsRepeating(): void
    {
        $this->scheduled($this->profile('Stock', 15));

        foreach (['09:16', '09:32', '09:48', '10:04'] as $round => $time) {
            $this->assertCount(1, $this->jobs(ImportSyncJob::class), "One to come before round $round.");
            DBDatetime::set_mock_now("2026-12-11 $time:00");
            $this->runQueue();
            $this->assertCount($round + 1, $this->jobs(ImportSyncJob::class, QueuedJob::STATUS_COMPLETE));
            $this->assertSame($round + 1, ImportRun::get()->filter('TriggeredBy', 'cron')->count());
        }
        $this->assertSame('2026-12-11 10:19:00', $this->jobs(ImportSyncJob::class)[0]->StartAfter);
    }

    public function testEveryDomainKeepsItsOwnPace(): void
    {
        $this->scheduled($this->profile('Product,Stock', 15));

        foreach (['09:16', '09:32', '09:48'] as $round => $time) {
            DBDatetime::set_mock_now("2026-12-11 $time:00");
            $this->runQueue();
            foreach (['Product', 'Stock'] as $domain) {
                $runs = ImportRun::get()->filter(['Domain' => $domain, 'TriggeredBy' => 'cron'])->count();
                $this->assertSame($round + 1, $runs, "$domain ran every round, round $round.");
            }
            $this->assertCount(2, $this->jobs(ImportSyncJob::class), 'One waiting per domain.');
        }
    }

    public function testSavingAProfileWithAnIntervalStartsIt(): void
    {
        $profile = $this->profile('Product,Stock', 60);
        $this->assertCount(2, $this->jobs(ImportSyncJob::class));
        $this->assertSame('2026-12-11 10:00:00', $this->jobs(ImportSyncJob::class)[0]->StartAfter);

        $profile->Title = 'Saved again';
        $profile->write();
        $this->assertCount(2, $this->jobs(ImportSyncJob::class), 'Not twice.');

        $this->profile('Product', 0);
        $this->profile('Product', 60, ['Enabled' => false]);
        $this->assertCount(2, $this->jobs(ImportSyncJob::class), 'Not a manual or a switched-off one.');
    }

    public function testItStartsAgainOnABuild(): void
    {
        $profile = $this->scheduled($this->profile('Stock', 15));
        $job = $this->jobs(ImportSyncJob::class)[0];
        $job->JobStatus = QueuedJob::STATUS_BROKEN;
        $job->write();
        $this->profile('Product', 0);

        $this->build();
        $this->build();

        $jobs = $this->jobs(ImportSyncJob::class);
        $this->assertCount(1, $jobs);
        $this->assertSame('2026-12-11 09:00:00', $jobs[0]->StartAfter, 'Due on the next run of the queue.');
        $this->assertStringContainsString('"importsig:P' . $profile->ID . 'DStock"', $jobs[0]->SavedJobData);
    }

    public function testAPausedOneStaysPaused(): void
    {
        $profile = $this->scheduled($this->profile('Stock', 15));
        $this->jobs(ImportSyncJob::class)[0]->pause(true);

        $this->build();
        $this->assertSame(0, ImportSyncJob::scheduleNextFor($profile));
        $this->assertCount(0, $this->jobs(ImportSyncJob::class));
        $this->assertCount(1, $this->jobs(ImportSyncJob::class, QueuedJob::STATUS_PAUSED));
    }

    public function testItGoesOnAfterOneThatBroke(): void
    {
        Injector::inst()->load([ImportEngine::class => ['class' => BrokenEngine::class]]);
        $this->scheduled($this->profile('Stock', 15));
        $job = $this->jobs(ImportSyncJob::class)[0];
        DBDatetime::set_mock_now('2026-12-11 09:16:00');
        $this->runQueue();

        $this->assertNotSame(QueuedJob::STATUS_COMPLETE, QueuedJobDescriptor::get()->byID($job->ID)->JobStatus);
        $this->assertCount(1, $this->jobs(ImportSyncJob::class), 'The next one is there.');
    }

    public function testItStopsWhenTheProfileSaysSo(): void
    {
        $profile = $this->scheduled($this->profile('Product,Stock', 15));
        $profile->Domains = 'Product';
        $profile->write();
        DBDatetime::set_mock_now('2026-12-11 09:16:00');
        $this->runQueue();
        $this->assertSame(0, ImportRun::get()->filter('Domain', 'Stock')->count(), 'No longer synced.');
        $this->assertCount(1, $this->jobs(ImportSyncJob::class));

        $profile->Enabled = false;
        $profile->write();
        DBDatetime::set_mock_now('2026-12-11 09:32:00');
        $this->runQueue();
        $this->assertCount(0, $this->jobs(ImportSyncJob::class));
        $this->assertSame(1, ImportRun::get()->filter('Domain', 'Product')->count());
    }

    public function testTwoAtOnceBecomeOneAgain(): void
    {
        $this->scheduled($this->profile('Stock', 15));
        QueuedJobDescriptor::get()->filter('Implementation', ImportSyncJob::class)->first()->duplicate();
        $this->assertCount(2, $this->jobs(ImportSyncJob::class));

        DBDatetime::set_mock_now('2026-12-11 09:16:00');
        $this->runQueue();
        $this->assertCount(1, $this->jobs(ImportSyncJob::class));
    }

    public function testProfilesDoNotSeeEachOthersJobs(): void
    {
        $this->scheduled($this->profile('Stock', 15));
        for ($i = 0; $i < 10; $i++) {
            $this->profile('Product', 0);
        }
        $this->scheduled($this->profile('Stock', 15));
        $this->assertCount(2, $this->jobs(ImportSyncJob::class));
    }

    public function testFinishedRunsDoNotPileUp(): void
    {
        $this->scheduled($this->profile('Stock', 1440));
        foreach (['2026-12-12 09:01', '2026-12-13 09:02', '2026-12-20 09:03', '2027-01-05 09:04'] as $time) {
            DBDatetime::set_mock_now("$time:00");
            $this->runQueue();
        }

        $this->assertCount(1, $this->jobs(ImportSyncJob::class, QueuedJob::STATUS_COMPLETE));
        $this->assertCount(1, $this->jobs(ImportSyncJob::class));
    }

    public function testItRunsAsNobody(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->scheduled($this->profile('Stock', 15));

        $this->assertSame(0, (int) $this->jobs(ImportSyncJob::class)[0]->RunAsID);
    }

    /**
     * With `--schedule`, the way 1.1 needed it. Saving the profile already did that since 1.2.
     */
    private function scheduled(ImportProfile $profile): ImportProfile
    {
        ImportSyncJob::scheduleNextFor($profile);

        return $profile;
    }

    private function build(): void
    {
        ob_start();
        try {
            ImportProfile::singleton()->requireDefaultRecords();
        } finally {
            ob_end_clean();
        }
    }
}
