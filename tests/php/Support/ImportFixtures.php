<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Support;

use Psr\Log\LoggerInterface;
use SilverShop\Import\Model\FieldMapping;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Registry\ImportSourceRegistry;
use SilverShop\Import\Source\SourceRecord;
use SilverShop\Import\Tests\Fake\FakeImportSource;
use SilverShop\Page\Product;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Profiles on a fake source, products the way the CMS makes them, and the queue the way a cron job runs it.
 */
trait ImportFixtures
{
    protected TestLogger $log;

    /**
     * Whether the last {@see onCommandLine()} left a request behind, for the jobs after it. Checked by its own test.
     */
    protected bool $requestLeftBehind = false;

    protected function setUpImport(): void
    {
        $this->log = new TestLogger();
        Injector::inst()->registerService($this->log, LoggerInterface::class);
        Config::modify()->set(ImportSourceRegistry::class, 'sources', ['fake' => FakeImportSource::class]);
        Config::modify()->set(ImportSourceRegistry::class, 'enabled_sources', ['fake']);
        $this->source([]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected function profile(string $domains = 'Product', int $interval = 0, array $fields = []): ImportProfile
    {
        $profile = ImportProfile::create();
        $profile->Title = 'Test profile';
        $profile->SourceKey = 'fake';
        $profile->Domains = $domains;
        $profile->WriteMode = 'upsert';
        $profile->MissingPolicy = 'none';
        $profile->KeyStrategy = 'sku';
        $profile->OwnershipPreset = 'full-erp';
        $profile->ScheduleIntervalMins = $interval;
        $profile->Enabled = true;
        foreach ($fields as $name => $value) {
            $profile->setField($name, $value);
        }
        $profile->write();

        foreach (explode(',', $domains) as $domain) {
            foreach (['InternalItemID' => 'trim', 'Title' => 'trim', 'BasePrice' => 'number'] as $i => $transform) {
                $mapping = FieldMapping::create();
                $mapping->ProfileID = $profile->ID;
                $mapping->Domain = trim($domain);
                $mapping->SourceField = $i;
                $mapping->TargetField = $i;
                $mapping->Transform = $transform;
                $mapping->write();
            }
        }

        return $profile;
    }

    /**
     * What the source sends from now on: SKU => [Title, price].
     *
     * @param array<string, array{0: string, 1: float}> $rows
     */
    protected function source(array $rows, string $domain = 'Product'): void
    {
        $records = [];
        foreach ($rows as $sku => [$title, $price]) {
            $records[] = new SourceRecord($sku, $domain, [
                'InternalItemID' => $sku,
                'Title' => $title,
                'BasePrice' => (string) $price,
            ]);
        }
        Injector::inst()->get(FakeImportSource::class)->records = $records;
    }

    /**
     * A product the way the CMS makes one: saved on the draft, and published when asked.
     */
    protected function product(string $sku, string $title, float $price, bool $publish = true): Product
    {
        return $this->onDraft(static function () use ($sku, $title, $price, $publish): Product {
            $product = Product::create();
            $product->InternalItemID = $sku;
            $product->Title = $title;
            $product->BasePrice = $price;
            $product->AllowPurchase = true;
            $product->write();
            if ($publish) {
                $product->publishRecursive();
            }

            return $product;
        });
    }

    /**
     * An editor changes a product in the CMS and saves it, without publishing.
     *
     * @param array<string, mixed> $fields
     */
    protected function editDraft(Product $product, array $fields): void
    {
        $this->onDraft(static function () use ($product, $fields): void {
            $draft = Versioned::get_by_stage(Product::class, Versioned::DRAFT)->byID($product->ID);
            foreach ($fields as $name => $value) {
                $draft->setField($name, $value);
            }
            $draft->write();
        });
    }

    protected function onStage(string $stage, int $id): ?Product
    {
        return Versioned::get_by_stage(Product::class, $stage)->byID($id);
    }

    protected function onDraft(callable $callback): mixed
    {
        return Versioned::withVersionedMode(static function () use ($callback): mixed {
            Versioned::set_stage(Versioned::DRAFT);

            return $callback();
        });
    }

    /**
     * Every job that is due, the way `sake tasks:ProcessJobQueueTask` runs them from cron.
     */
    protected function runQueue(): void
    {
        $this->onCommandLine(static function (): void {
            $service = QueuedJobService::singleton();
            while ($job = $service->getNextPendingJob(QueuedJob::QUEUED)) {
                ob_start();
                $service->runJob($job->ID);
                ob_end_clean();
            }
        });
    }

    /**
     * Without the controller and the request that a test always has, and a cron job never. The reading mode is the
     * one given: a cron job has none (draft), a job that runs after a page view can have the live site.
     */
    protected function onCommandLine(callable $callback, ?string $stage = null): mixed
    {
        $injector = Injector::inst();
        $controllers = [];
        while ($controller = Controller::curr()) {
            $controllers[] = $controller;
            $controller->popCurrent();
        }
        $request = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;
        $injector->unregisterNamedObject(HTTPRequest::class);

        try {
            $result = Versioned::withVersionedMode(static function () use ($callback, $stage): mixed {
                Versioned::set_reading_mode($stage === null ? null : 'Stage.' . $stage);

                return $callback();
            });
        } finally {
            $this->requestLeftBehind = $injector->has(HTTPRequest::class);
            if ($request) {
                $injector->registerService($request, HTTPRequest::class);
            } else {
                $injector->unregisterNamedObject(HTTPRequest::class);
            }
            foreach (array_reverse($controllers) as $controller) {
                $controller->pushCurrent();
            }
        }

        return $result;
    }

    /**
     * @return list<QueuedJobDescriptor>
     */
    protected function jobs(string $class, string $status = QueuedJob::STATUS_NEW): array
    {
        return QueuedJobDescriptor::get()
            ->filter(['Implementation' => $class, 'JobStatus' => $status])
            ->sort('ID')
            ->toArray();
    }
}
