<?php

declare(strict_types=1);

namespace SilverShop\Import\Model;

use SilverShop\Import\Support\RecordStatus;
use SilverStripe\ORM\DataObject;

/**
 * One staged source record (PHASE 1 output) awaiting apply (PHASE 2). Source-agnostic generalisation of
 * viva-import's {@code ImportableProduct}: the raw/normalised source fields live in {@see $Payload}
 * (JSON), keyed by {@see $SourceKey} + {@see $ExternalKey}, with a {@see $PayloadHash} for change
 * detection/idempotency (so a re-stage of an unchanged row applies to nothing) and a {@see $SourceTimestamp}
 * for the delta cursor. {@see $Target} is the polymorphic record it resolved to once applied.
 *
 * @property string $SourceKey
 * @property string $ExternalKey
 * @property string $Domain
 * @property string $Payload
 * @property string $PayloadHash
 * @property string $SourceTimestamp
 * @property string $Status
 * @property string $Error
 * @property string $AppliedAt
 * @property int    $ProfileID
 * @property int    $TargetID
 * @property string $TargetClass
 * @method   ImportProfile Profile()
 * @method   DataObject    Target()
 */
class ImportStagingRecord extends DataObject
{
    private static string $table_name = 'SilverShop_ImportStagingRecord';

    private static array $db = [
        'SourceKey' => 'Varchar(100)',
        'ExternalKey' => 'Varchar(255)',
        'Domain' => "Enum('Product,Variation,Stock,Price,Category','Product')",
        'Payload' => 'Text',
        'PayloadHash' => 'Varchar(40)',
        'SourceTimestamp' => 'Varchar(50)',
        'Status' => "Enum('Pending,Applied,Skipped,Failed','Pending')",
        'Error' => 'Text',
        'AppliedAt' => 'Datetime',
    ];

    private static array $has_one = [
        'Profile' => ImportProfile::class,
        // Polymorphic: the buyable / category / … this row resolved to on apply.
        'Target' => DataObject::class,
    ];

    private static array $indexes = [
        'SourceExternal' => ['columns' => ['SourceKey', 'ExternalKey']],
        'Domain' => true,
        'Status' => true,
        'SourceTimestamp' => true,
        'PayloadHash' => true,
    ];

    private static string $default_sort = '"ID" DESC';

    private static array $summary_fields = [
        'ExternalKey' => 'Key',
        'Domain' => 'Domain',
        'Status' => 'Status',
        'SourceTimestamp' => 'Source time',
        'AppliedAt.Nice' => 'Applied',
    ];

    private static array $searchable_fields = [
        'SourceKey',
        'ExternalKey',
        'Domain',
        'Status',
    ];

    /**
     * The decoded source fields.
     *
     * @return array<string, mixed>
     */
    public function fieldsArray(): array
    {
        $decoded = json_decode((string) $this->Payload, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Store the source fields as the payload and (re)compute the content hash.
     *
     * @param array<string, mixed> $fields
     */
    public function setFields(array $fields): static
    {
        $this->Payload = (string) json_encode($fields);
        $this->PayloadHash = self::canonicalHash($fields);

        return $this;
    }

    /**
     * A stable sha1 of the mapped field set, order-independent — the change-detection / idempotency key
     * that does not depend on the source providing a timestamp.
     *
     * @param array<string, mixed> $fields
     */
    public static function canonicalHash(array $fields): string
    {
        ksort($fields);

        return sha1((string) json_encode($fields));
    }

    public function markApplied(DataObject $target): void
    {
        $this->Status = RecordStatus::APPLIED;
        $this->AppliedAt = date('Y-m-d H:i:s');
        // Set the polymorphic has_one explicitly (ID + ClassName).
        $this->TargetID = (int) $target->ID;
        $this->TargetClass = $target->ClassName;
    }
}
