<?php

declare(strict_types=1);

namespace SilverShop\Import\Support;

/**
 * How the apply phase writes a resolved record (Magento's import "behavior", write axis). Orthogonal to
 * {@link MissingPolicy}, which governs records that vanish from the source.
 */
final class WriteMode
{
    /** Create records that don't exist; never touch existing ones. */
    public const ADD_ONLY = 'add-only';

    /** Update existing records only; never create. */
    public const UPDATE_ONLY = 'update-only';

    /** Create-or-update (the default). */
    public const UPSERT = 'upsert';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::ADD_ONLY, self::UPDATE_ONLY, self::UPSERT];
    }

    public static function enumValues(): string
    {
        return implode(',', self::all());
    }
}
