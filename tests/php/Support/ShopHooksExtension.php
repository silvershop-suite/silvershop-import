<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Support;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * What other modules do when a product is saved or published: ask its price (stock-alerts' price drops, a search
 * index), or refuse a bad one.
 *
 * @extends Extension<\SilverShop\Page\Product>
 */
class ShopHooksExtension extends Extension implements TestOnly
{
    /**
     * @var list<float>
     */
    public static array $publishedPrices = [];

    protected function onBeforeWrite(): void
    {
        if ($this->getOwner()->InternalItemID === 'BAD-1') {
            throw new \RuntimeException('This product can\'t be saved');
        }
    }

    protected function onAfterPublish(): void
    {
        self::$publishedPrices[] = (float) $this->getOwner()->sellingPrice();
    }
}
