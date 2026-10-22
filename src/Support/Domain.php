<?php

declare(strict_types=1);

namespace SilverShop\Import\Support;

/**
 * The kinds of record a source stages and the engine applies. A connector advertises which domains it
 * supports; a profile picks which of those to sync. v1 applies Product / Variation / Stock / Price
 * (Price folds onto the buyable's BasePrice); Category is reserved for the catalogue-tree pass.
 */
final class Domain
{
    public const PRODUCT = 'Product';
    public const VARIATION = 'Variation';
    public const STOCK = 'Stock';
    public const PRICE = 'Price';
    public const CATEGORY = 'Category';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::PRODUCT, self::VARIATION, self::STOCK, self::PRICE, self::CATEGORY];
    }

    /**
     * The comma-joined value list for an Enum $db field spec.
     */
    public static function enumValues(): string
    {
        return implode(',', self::all());
    }

    public static function isValid(string $domain): bool
    {
        return in_array($domain, self::all(), true);
    }
}
