<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Task;

use SilverShop\Import\Job\ImportSyncJob;
use SilverShop\Import\Task\ImportTask;
use SilverShop\Import\Tests\Support\ImportFixtures;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TaskRunner;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * `sake tasks:SilverShop-Import-Run` from cron, and the commands the README tells a shop to put in its crontab.
 */
class ImportTaskTest extends SapphireTest
{
    use ImportFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImport();
    }

    public function testScheduleOncePerDomainAsNobody(): void
    {
        $this->logInWithPermission('ADMIN');
        $profile = $this->profile('Product,Stock', 15);

        $this->runTask(['--profile' => (string) $profile->ID, '--schedule' => true]);
        $this->runTask(['--profile' => (string) $profile->ID, '--schedule' => true]);

        $jobs = $this->jobs(ImportSyncJob::class);
        $this->assertCount(2, $jobs);
        foreach ($jobs as $job) {
            $this->assertSame(0, (int) $job->RunAsID);
        }
    }

    public function testARunFromCron(): void
    {
        $profile = $this->profile();
        $this->product('MUG', 'Mug', 10.0);
        $this->source(['MUG' => ['Mug', 12.0]]);

        $output = $this->onCommandLine(fn (): string => $this->runTask(['--profile' => (string) $profile->ID]));

        $this->assertStringContainsString('[Product] Success', $output);
    }

    public function testTheReadmeOnlyNamesTasksThatExist(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 3) . '/README.md');
        preg_match_all('/sake (tasks:[A-Za-z0-9_-]+)/', $readme, $matches);
        $tasks = TaskRunner::singleton()->getTaskList();

        $this->assertContains('tasks:ProcessJobQueueTask', $matches[1], 'The cron line is in the README.');
        foreach (array_unique($matches[1]) as $command) {
            $this->assertArrayHasKey($command, $tasks, "The README names $command.");
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runTask(array $options, int $expected = Command::SUCCESS): string
    {
        $task = ImportTask::create();
        $buffer = new BufferedOutput();
        $output = new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer);
        $input = new ArrayInput($options, new InputDefinition($task->getOptions()));
        $this->assertSame($expected, $task->run($input, $output));

        return $buffer->fetch();
    }
}
