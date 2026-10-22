<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;

/**
 * Resolves a source brand name to a {@link \SilverShop\Brands\Brand}, creating it when missing. Guarded on
 * silvershop-suite/brands being installed (the core imports without it). The brand name lives in the Brand's
 * {@code Title} (its CMS label is "Name"), so matching is by Title — an Excel/feed column of brand names is
 * what you map. Memoised per run.
 */
class BrandResolver
{
    use Configurable;
    use Injectable;

    private const BRAND_CLASS = 'SilverShop\\Brands\\Brand';

    /**
     * Create a brand that isn't found. Off = unknown brands are skipped (the product keeps its brand).
     */
    private static bool $create_missing = true;

    /**
     * @var array<string, DataObject|null>
     */
    private array $cache = [];

    /**
     * Whether silvershop-suite/brands is installed.
     */
    public function available(): bool
    {
        return class_exists(self::BRAND_CLASS);
    }

    public function resolve(string $name): ?DataObject
    {
        if (!$this->available()) {
            return null;
        }
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        if (array_key_exists($name, $this->cache)) {
            return $this->cache[$name];
        }

        /** @var class-string<DataObject> $class */
        $class = self::BRAND_CLASS;
        $brand = $class::get()->filter('Title', $name)->first();
        if (!$brand instanceof DataObject && (bool) static::config()->get('create_missing')) {
            $brand = $class::create();
            $brand->Title = $name;
            $brand->write();
        }

        return $this->cache[$name] = ($brand instanceof DataObject ? $brand : null);
    }
}
