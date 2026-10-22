<?php

declare(strict_types=1);

namespace SilverShop\Import\Model;

use SilverStripe\ORM\DataObject;

/**
 * Immutable per-record detail of an {@link ImportRun} — what happened to one staged record (create /
 * update / skip / fail / deactivate / delete), with a before/after summary and any error. Opt-in /
 * failures-only for large feeds (a 100k-row stock run would otherwise dwarf the data it describes); the
 * engine's {@code log_lines} config governs volume.
 *
 * @property string $ExternalKey
 * @property string $Domain
 * @property string $Action
 * @property string $Before
 * @property string $After
 * @property string $Error
 * @property int    $RunID
 * @property int    $TargetID
 * @property string $TargetClass
 * @method   ImportRun  Run()
 * @method   DataObject Target()
 */
class ImportRunLine extends DataObject
{
    public const ACTION_CREATE = 'create';
    public const ACTION_UPDATE = 'update';
    public const ACTION_SKIP = 'skip';
    public const ACTION_FAIL = 'fail';
    public const ACTION_DEACTIVATE = 'deactivate';
    public const ACTION_DELETE = 'delete';

    private static string $table_name = 'SilverShop_ImportRunLine';

    private static array $db = [
        'ExternalKey' => 'Varchar(255)',
        'Domain' => "Enum('Product,Variation,Stock,Price,Category','Product')",
        'Action' => "Enum('create,update,skip,fail,deactivate,delete','skip')",
        'Before' => 'Text',
        'After' => 'Text',
        'Error' => 'Text',
    ];

    private static array $has_one = [
        'Run' => ImportRun::class,
        'Target' => DataObject::class,
    ];

    private static array $indexes = [
        'RunID' => true,
        'Action' => true,
    ];

    private static string $default_sort = '"ID" ASC';

    private static array $summary_fields = [
        'ExternalKey' => 'Key',
        'Domain' => 'Domain',
        'Action' => 'Action',
        'Error' => 'Error',
    ];

    public function canEdit($member = null): bool
    {
        return false;
    }

    public function canDelete($member = null): bool
    {
        return false;
    }

    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }
}
