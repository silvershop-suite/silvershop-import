<?php

declare(strict_types=1);

namespace SilverShop\Import\Support;

/**
 * What to do with live records that are absent from a full (non-delta) source response — the retirement
 * axis of the import behaviour. Default {@see self::DEACTIVATE}: never hard-delete automatically, and
 * (per the engine's safety invariant) never act at all unless the source returned a validated,
 * non-empty set.
 */
final class MissingPolicy
{
    /** Leave missing records untouched (safe for delta / partial feeds). */
    public const NONE = 'none';

    /** Mark missing buyables unpurchaseable / out of stock, keep the record. */
    public const DEACTIVATE = 'deactivate';

    /** Delete the missing record (opt-in; still gated by the non-empty-source invariant). */
    public const DELETE = 'delete';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::NONE, self::DEACTIVATE, self::DELETE];
    }

    public static function enumValues(): string
    {
        return implode(',', self::all());
    }
}
