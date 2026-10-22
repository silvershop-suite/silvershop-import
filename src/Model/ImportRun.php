<?php

declare(strict_types=1);

namespace SilverShop\Import\Model;

use SilverShop\Import\Support\Domain;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Immutable run header (viva-import's {@code ImportInstance} made append-only): one apply/dry-run of one
 * profile + domain, with outcome counts and status. UI-immutable — the engine owns it, nobody edits or
 * creates runs by hand in the CMS. Mirrors the {@code SentNotification} / ledger posture. Per-record
 * detail lives in {@link ImportRunLine} (opt-in / failures-only for big feeds).
 *
 * @property string $SourceKey
 * @property string $Domain
 * @property string $Mode
 * @property string $StartedAt
 * @property string $FinishedAt
 * @property int    $NumCreated
 * @property int    $NumUpdated
 * @property int    $NumSkipped
 * @property int    $NumFailed
 * @property string $Status
 * @property string $TriggeredBy
 * @property string $Summary
 * @property int    $ProfileID
 * @method   ImportProfile Profile()
 * @method   DataList|ImportRunLine[] Lines()
 */
class ImportRun extends DataObject
{
    public const STATUS_RUNNING = 'Running';
    public const STATUS_SUCCESS = 'Success';
    public const STATUS_PARTIAL = 'PartialFailure';
    public const STATUS_FAILED = 'Failed';
    public const STATUS_ABORTED = 'Aborted';

    public const MODE_FULL = 'full';
    public const MODE_DELTA = 'delta';
    public const MODE_DRYRUN = 'dryrun';

    private static string $table_name = 'SilverShop_ImportRun';

    private static array $db = [
        'SourceKey' => 'Varchar(100)',
        'Domain' => "Enum('Product,Variation,Stock,Price,Category','Product')",
        'Mode' => "Enum('full,delta,dryrun','full')",
        'StartedAt' => 'Datetime',
        'FinishedAt' => 'Datetime',
        'NumCreated' => 'Int',
        'NumUpdated' => 'Int',
        'NumSkipped' => 'Int',
        'NumFailed' => 'Int',
        'Status' => "Enum('Running,Success,PartialFailure,Failed,Aborted','Running')",
        'TriggeredBy' => "Enum('manual,cron,webhook','manual')",
        'Summary' => 'Text',
    ];

    private static array $has_one = [
        'Profile' => ImportProfile::class,
    ];

    private static array $has_many = [
        'Lines' => ImportRunLine::class,
    ];

    private static array $cascade_deletes = [
        'Lines',
    ];

    private static array $indexes = [
        'StartedAt' => true,
        'Status' => true,
        'Domain' => true,
    ];

    private static string $default_sort = '"StartedAt" DESC, "ID" DESC';

    private static array $summary_fields = [
        'StartedAt.Nice' => 'Started',
        'Profile.Title' => 'Profile',
        'Domain' => 'Domain',
        'Mode' => 'Mode',
        'NumCreated' => 'Created',
        'NumUpdated' => 'Updated',
        'NumSkipped' => 'Skipped',
        'NumFailed' => 'Failed',
        'Status' => 'Status',
    ];

    private static array $searchable_fields = [
        'SourceKey',
        'Domain',
        'Status',
        'Mode',
    ];

    /**
     * Start a run header (not yet written).
     */
    public static function begin(ImportProfile $profile, string $domain, string $mode, string $triggeredBy): self
    {
        $run = self::create();
        $run->ProfileID = $profile->ID;
        $run->SourceKey = $profile->SourceKey;
        $run->Domain = Domain::isValid($domain) ? $domain : Domain::PRODUCT;
        $run->Mode = $mode;
        $run->TriggeredBy = $triggeredBy;
        $run->Status = self::STATUS_RUNNING;
        $run->StartedAt = (string) DBDatetime::now()->getValue();

        return $run;
    }

    /**
     * Stamp the terminal status + finish time and persist. Status is derived from the failure count
     * unless an explicit override (e.g. STATUS_ABORTED on a soft-fail) is given.
     */
    public function finish(?string $status = null, string $summary = ''): void
    {
        $this->FinishedAt = (string) DBDatetime::now()->getValue();
        if ($status !== null) {
            $this->Status = $status;
        } elseif ((int) $this->NumFailed > 0) {
            $this->Status = ((int) $this->NumCreated + (int) $this->NumUpdated) > 0
                ? self::STATUS_PARTIAL
                : self::STATUS_FAILED;
        } else {
            $this->Status = self::STATUS_SUCCESS;
        }
        if ($summary !== '') {
            $this->Summary = $summary;
        }
        $this->write();
    }

    public function canEdit($member = null): bool
    {
        return false;
    }

    public function canDelete($member = null): bool
    {
        return false;
    }

    /**
     * Runs are created only by the engine, never by hand in the CMS.
     */
    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }
}
