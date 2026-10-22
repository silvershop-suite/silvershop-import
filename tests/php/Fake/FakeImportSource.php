<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Fake;

use SilverShop\Import\Source\ImportContext;
use SilverShop\Import\Source\ImportSource;
use SilverShop\Import\Source\SourceRecord;
use SilverStripe\Dev\TestOnly;

/**
 * An in-memory {@link ImportSource} for tests: hand it {@link SourceRecord}s and it yields them.
 */
class FakeImportSource implements ImportSource, TestOnly
{
    /**
     * @var array<int, SourceRecord>
     */
    public array $records = [];

    public bool $configured = true;

    public function getKey(): string
    {
        return 'fake';
    }

    public function getName(): string
    {
        return 'Fake source';
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function supportsProducts(): bool
    {
        return true;
    }

    public function supportsStock(): bool
    {
        return true;
    }

    public function supportsPrices(): bool
    {
        return true;
    }

    public function fetch(ImportContext $context): iterable
    {
        return $this->records;
    }
}
