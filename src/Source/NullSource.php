<?php

declare(strict_types=1);

namespace SilverShop\Import\Source;

use SilverStripe\Core\Injector\Injectable;

/**
 * A no-op source so callers stay null-safe when a profile names a source key that isn't registered (no
 * connector installed, or a typo). It is never configured and yields nothing.
 */
class NullSource implements ImportSource
{
    use Injectable;

    public function getKey(): string
    {
        return 'null';
    }

    public function getName(): string
    {
        return 'No source';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function supportsProducts(): bool
    {
        return false;
    }

    public function supportsStock(): bool
    {
        return false;
    }

    public function supportsPrices(): bool
    {
        return false;
    }

    public function fetch(ImportContext $context): iterable
    {
        return [];
    }
}
