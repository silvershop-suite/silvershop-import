<?php

declare(strict_types=1);

namespace SilverShop\Import\Model;

use SilverStripe\ORM\DataObject;

/**
 * The delta cursor for one profile + domain: the last source timestamp successfully staged, so the next
 * run fetches only what changed after it (the K3 {@code TimestampArticles}/{@code TimestampContacts}
 * pattern). One row per (Profile, Domain).
 *
 * @property string $SourceKey
 * @property string $Domain
 * @property string $LastTimestamp
 * @property string $LastRunAt
 * @property int    $ProfileID
 * @method   ImportProfile Profile()
 */
class ImportCursor extends DataObject
{
    private static string $table_name = 'SilverShop_ImportCursor';

    private static array $db = [
        'SourceKey' => 'Varchar(100)',
        'Domain' => "Enum('Product,Variation,Stock,Price,Category','Product')",
        'LastTimestamp' => 'Varchar(50)',
        'LastRunAt' => 'Datetime',
    ];

    private static array $has_one = [
        'Profile' => ImportProfile::class,
    ];

    private static array $indexes = [
        'ProfileDomain' => ['columns' => ['ProfileID', 'Domain']],
    ];

    private static array $summary_fields = [
        'Profile.Title' => 'Profile',
        'Domain' => 'Domain',
        'LastTimestamp' => 'Last timestamp',
        'LastRunAt.Nice' => 'Last run',
    ];

    /**
     * Find (or make, unsaved) the cursor row for a profile + domain.
     */
    public static function forProfileDomain(ImportProfile $profile, string $domain): self
    {
        $existing = self::get()->filter(['ProfileID' => $profile->ID, 'Domain' => $domain])->first();
        if ($existing instanceof self) {
            return $existing;
        }

        $cursor = self::create();
        $cursor->ProfileID = $profile->ID;
        $cursor->SourceKey = $profile->SourceKey;
        $cursor->Domain = $domain;

        return $cursor;
    }
}
