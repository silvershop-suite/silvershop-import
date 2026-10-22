<?php

declare(strict_types=1);

namespace SilverShop\Import\Support;

/**
 * Lifecycle of one {@link \SilverShop\Import\Model\ImportStagingRecord}. A row is staged {@see self::PENDING},
 * then the apply phase moves it to {@see self::APPLIED} (written), {@see self::SKIPPED} (unchanged — hash
 * matched — or filtered out) or {@see self::FAILED} (validation/write error; left for retry).
 */
final class RecordStatus
{
    public const PENDING = 'Pending';
    public const APPLIED = 'Applied';
    public const SKIPPED = 'Skipped';
    public const FAILED = 'Failed';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::PENDING, self::APPLIED, self::SKIPPED, self::FAILED];
    }

    public static function enumValues(): string
    {
        return implode(',', self::all());
    }
}
