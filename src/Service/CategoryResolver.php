<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverShop\Page\ProductCategory;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Resolves source category names/paths to {@link ProductCategory} pages, creating (and publishing) missing
 * nodes. Supports a nested path `A > B > C` (each level matched by Title UNDER its parent, so "Shoes" under
 * "Men" is distinct from "Shoes" under "Women") and multiple `|`-separated paths. The leaf becomes the
 * product's SiteTree parent (ParentID); all leaves are added to ProductCategories. New roots are created
 * under {@code category_parent_id}. Results are memoised per run (keyed by parent + title).
 */
class CategoryResolver
{
    use Configurable;
    use Injectable;

    /**
     * Where newly created top-level categories are placed (0 = site root). A catalogue root keeps them tidy.
     */
    private static int $category_parent_id = 0;

    /**
     * Create nodes that aren't found. Off = an unknown path resolves to null (the product keeps its parent).
     */
    private static bool $create_missing = true;

    /**
     * Separator between the levels of one category path (e.g. "Men > Shoes > Running").
     */
    private static string $path_separator = ' > ';

    /**
     * Separator between multiple category paths in one value (pipe avoids the comma/CSV collision).
     */
    private static string $paths_separator = '|';

    /**
     * @var array<string, ProductCategory|null>
     */
    private array $cache = [];

    /**
     * Resolve a single `A > B > C` path and return its leaf category, or null when empty/unresolvable.
     */
    public function resolvePath(string $path): ?ProductCategory
    {
        $separator = (string) static::config()->get('path_separator');
        $segments = array_values(array_filter(
            array_map('trim', explode($separator, $path)),
            static fn (string $s): bool => $s !== ''
        ));
        if ($segments === []) {
            return null;
        }

        $parentID = (int) static::config()->get('category_parent_id');
        $leaf = null;
        foreach ($segments as $title) {
            $leaf = $this->resolveSegment($title, $parentID);
            if (!$leaf instanceof ProductCategory) {
                return null;
            }
            $parentID = (int) $leaf->ID;
        }

        return $leaf;
    }

    /**
     * Resolve multiple `|`-separated paths and return their leaf categories, de-duplicated by ID. The first
     * is the product's primary (ParentID); all are ProductCategories members.
     *
     * @return array<int, ProductCategory>
     */
    public function resolvePaths(string $paths): array
    {
        $separator = (string) static::config()->get('paths_separator');
        $leaves = [];
        foreach (explode($separator, $paths) as $path) {
            $leaf = $this->resolvePath($path);
            if ($leaf instanceof ProductCategory) {
                $leaves[(int) $leaf->ID] = $leaf;
            }
        }

        return array_values($leaves);
    }

    /**
     * Back-compat: a single flat name is a one-segment path.
     */
    public function resolve(string $name): ?ProductCategory
    {
        return $this->resolvePath($name);
    }

    /**
     * Find-or-create one category by Title under a given parent.
     */
    private function resolveSegment(string $title, int $parentID): ?ProductCategory
    {
        $title = trim($title);
        if ($title === '') {
            return null;
        }
        $key = $parentID . "\0" . mb_strtolower($title);
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $category = ProductCategory::get()->filter(['Title' => $title, 'ParentID' => $parentID])->first();
        if (!$category instanceof ProductCategory && (bool) static::config()->get('create_missing')) {
            $category = ProductCategory::create();
            $category->Title = $title;
            $category->ParentID = $parentID;
            $category->write();
            $category->publishRecursive();
        }

        return $this->cache[$key] = ($category instanceof ProductCategory ? $category : null);
    }
}
