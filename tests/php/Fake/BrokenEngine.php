<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Fake;

use SilverShop\Import\Model\ImportRun;
use SilverShop\Import\Service\ImportEngine;
use SilverShop\Import\Source\ImportContext;
use SilverStripe\Dev\TestOnly;

class BrokenEngine extends ImportEngine implements TestOnly
{
    public function run(ImportContext $context): ImportRun
    {
        throw new \LogicException('This engine is broken');
    }
}
