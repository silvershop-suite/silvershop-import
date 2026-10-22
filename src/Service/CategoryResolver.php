<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverShop\Page\ProductCategory;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Resolves a source category name to a {@link ProductCategory}, creating (and publishing) it when missing.
 * Products placed in a category use the category as their SiteTree parent (ParentID) — the canonical
 * silvershop placement — and are also added to the ProductCategories many-many. Matched by Title; new
 * categories are created under {@code category_parent_id} (0 = site root). Results are memoised per run so
 * a 100k-row feed resolves each category once.
 */
class CategoryResolver
{
    use Configurable;
    use Injectable;

    /**
     * Where newly created categories are placed in the tree (0 = site root). A catalogue root keeps them tidy.
     */
    private static int $category_parent_id = 0;

    /**
     * Create a category that isn't found. Off = unknown categories are skipped (the product keeps its parent).
     */
    private static bool $create_missing = true;

    /**
     * @var array<string, ProductCategory|null>
     */
    private array $cache = [];

    public function resolve(string $name): ?ProductCategory
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        if (array_key_exists($name, $this->cache)) {
            return $this->cache[$name];
        }

        $category = ProductCategory::get()->filter('Title', $name)->first();
        if (!$category instanceof ProductCategory && (bool) static::config()->get('create_missing')) {
            $category = ProductCategory::create();
            $category->Title = $name;
            $category->ParentID = (int) static::config()->get('category_parent_id');
            $category->write();
            $category->publishRecursive();
        }

        return $this->cache[$name] = ($category instanceof ProductCategory ? $category : null);
    }
}
