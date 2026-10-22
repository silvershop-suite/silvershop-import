<?php

declare(strict_types=1);

namespace SilverShop\Import\Support;

/**
 * Field-level source-of-truth. Who wins on a given target field, the ERP (source) or the CMS, differs
 * per project, so it is resolved in layers by {@link \SilverShop\Import\Service\OwnershipResolver}
 * (per-FieldMapping → profile preset → project YAML → shipped fallback). These are the terminal values;
 * {@see self::INHERIT} on a FieldMapping defers to the next layer.
 */
final class Ownership
{
    /** The import overwrites this field on every apply. */
    public const ERP_AUTHORITATIVE = 'erp-authoritative';

    /** The import seeds this field only when creating the record, and never overwrites it afterwards. */
    public const IMPORT_ONCE = 'import-once';

    /** The import never writes this field (the CMS owns it entirely). */
    public const CMS_OWNS = 'cms-owns';

    /** FieldMapping-only sentinel: defer to the profile preset / project default / fallback. */
    public const INHERIT = 'inherit';

    /**
     * Terminal ownership values (excludes INHERIT).
     *
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::ERP_AUTHORITATIVE, self::IMPORT_ONCE, self::CMS_OWNS];
    }

    /**
     * Values valid on a FieldMapping (includes the INHERIT sentinel).
     *
     * @return array<int, string>
     */
    public static function allWithInherit(): array
    {
        return array_merge([self::INHERIT], self::all());
    }

    public static function enumValues(): string
    {
        return implode(',', self::all());
    }

    public static function enumValuesWithInherit(): string
    {
        return implode(',', self::allWithInherit());
    }
}
