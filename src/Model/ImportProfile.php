<?php

declare(strict_types=1);

namespace SilverShop\Import\Model;

use Psr\Log\LoggerInterface;
use SilverShop\Import\Job\ImportSyncJob;
use SilverShop\Import\Registry\ImportSourceRegistry;
use SilverShop\Import\Source\ImportSource;
use SilverShop\Import\Support\Domain;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\CheckboxSetField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DB;

/**
 * The unit of import configuration — Akeneo's *job instance* / WP-All-Import's *template*. Bundles the
 * source, the domain(s) to sync, the behaviour (write-mode + missing-policy), the key strategy, the
 * ownership preset, the schedule interval, the source location, and (as a has_many) its field mappings.
 *
 * Many profiles may target one registered source (two suppliers' Excel layouts; K3 stock-every-15-min
 * vs catalogue-nightly), which is why configuration lives here and not on the source type.
 *
 * @property string $Title
 * @property string $ProfileKey
 * @property string $SourceKey
 * @property string $Domains
 * @property string $WriteMode
 * @property string $MissingPolicy
 * @property string $KeyStrategy
 * @property string $OwnershipPreset
 * @property int    $ScheduleIntervalMins
 * @property string $SourceLocation
 * @property bool   $Enabled
 * @method   DataList|FieldMapping[] FieldMappings()
 * @method   DataList|ImportRun[]    Runs()
 */
class ImportProfile extends DataObject
{
    private static string $table_name = 'SilverShop_ImportProfile';

    private static array $db = [
        'Title' => 'Varchar(255)',
        'ProfileKey' => 'Varchar(100)',
        'SourceKey' => 'Varchar(100)',
        'Domains' => 'Varchar(255)',
        'WriteMode' => "Enum('add-only,update-only,upsert','upsert')",
        'MissingPolicy' => "Enum('none,deactivate,delete','deactivate')",
        'KeyStrategy' => 'Varchar(100)',
        'OwnershipPreset' => "Enum('project-default,pos-price,stock-only,full-erp','project-default')",
        'ScheduleIntervalMins' => 'Int',
        'SourceLocation' => 'Varchar(512)',
        'Enabled' => 'Boolean(1)',
    ];

    private static array $has_many = [
        'FieldMappings' => FieldMapping::class,
        'Runs' => ImportRun::class,
    ];

    private static array $cascade_deletes = [
        'FieldMappings',
        'Runs',
    ];

    private static array $indexes = [
        'ProfileKey' => true,
        'SourceKey' => true,
    ];

    private static string $default_sort = 'Title';

    private static array $summary_fields = [
        'Title' => 'Profile',
        'SourceKey' => 'Source',
        'Domains' => 'Domains',
        'WriteMode' => 'Write mode',
        'Enabled.Nice' => 'Enabled',
    ];

    private static array $searchable_fields = [
        'Title',
        'SourceKey',
    ];

    /**
     * Start the background sync of every switched-on profile with an interval when it isn't there: never started,
     * stopped by an error, or the job of 1.1 that only ran once. Not when somebody paused it in the CMS.
     */
    public function requireDefaultRecords(): void
    {
        parent::requireDefaultRecords();

        if (static::class !== self::class) {
            return;
        }
        $planned = 0;
        foreach (ImportProfile::get()->filter(['Enabled' => true, 'ScheduleIntervalMins:GreaterThan' => 0]) as $profile) {
            $planned += $profile->startSync(true);
        }
        if ($planned > 0) {
            DB::alteration_message(sprintf('Import: %d background sync(s) planned', $planned), 'created');
        }
    }

    /**
     * Saving a profile with an interval starts its background sync, should it not be there.
     */
    protected function onAfterWrite(): void
    {
        parent::onAfterWrite();

        $this->startSync();
    }

    /**
     * Plan the background sync unless it already is. Never in the way of a save or a build.
     */
    protected function startSync(bool $soon = false): int
    {
        try {
            return ImportSyncJob::scheduleNextFor($this, $soon);
        } catch (\Throwable $error) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Import: the background sync of profile #%d could not be planned: %s', $this->ID, $error->getMessage()),
                ['exception' => $error]
            );

            return 0;
        }
    }

    /**
     * The configured source instance from the registry, or null when its key isn't registered (no
     * connector installed / typo).
     */
    public function getSource(): ?ImportSource
    {
        if (!$this->SourceKey) {
            return null;
        }

        return ImportSourceRegistry::create()->get($this->SourceKey);
    }

    /**
     * Domains this profile syncs. Defaults to every domain its source supports when left blank.
     *
     * @return array<int, string>
     */
    public function domainsList(): array
    {
        $configured = array_values(array_filter(
            array_map('trim', explode(',', (string) $this->Domains)),
            static fn (string $d): bool => Domain::isValid($d)
        ));
        if ($configured !== []) {
            return $configured;
        }

        $source = $this->getSource();
        if (!$source) {
            return [];
        }

        $domains = [];
        if ($source->supportsProducts()) {
            $domains[] = Domain::PRODUCT;
        }
        if ($source->supportsStock()) {
            $domains[] = Domain::STOCK;
        }
        if ($source->supportsPrices()) {
            $domains[] = Domain::PRICE;
        }

        return $domains;
    }

    /**
     * The upsert key order (e.g. ['sku', 'gtin']). Defaults to SKU then GTIN.
     *
     * @return array<int, string>
     */
    public function keyStrategyList(): array
    {
        $keys = array_values(array_filter(array_map('trim', explode(',', (string) $this->KeyStrategy))));

        return $keys !== [] ? $keys : ['sku', 'gtin'];
    }

    /**
     * This profile's field mappings for one domain, in sort order.
     *
     * @return DataList<FieldMapping>
     */
    public function fieldMappingsForDomain(string $domain): DataList
    {
        /** @var DataList<FieldMapping> $list */
        $list = $this->FieldMappings()->filter('Domain', $domain);

        return $list;
    }

    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();

        $sources = [];
        foreach (ImportSourceRegistry::create()->all() as $key => $source) {
            $sources[$key] = sprintf('%s (%s)', $source->getName(), $key);
        }
        $fields->replaceField('SourceKey', DropdownField::create('SourceKey', 'Source', $sources)
            ->setEmptyString($sources === [] ? '(no connector installed)' : '(choose a source)')
            ->setDescription('Install a connector module (e.g. silvershop-suite/import-excel) to add sources.'));

        $domainOptions = array_combine(Domain::all(), Domain::all());
        $fields->replaceField('Domains', CheckboxSetField::create('Domains', 'Domains to sync', $domainOptions)
            ->setDescription('Leave all unchecked to sync every domain the source supports.'));

        $fields->dataFieldByName('ProfileKey')
            ?->setDescription('Optional stable key for the CLI (--profile=<key>); the ID also works.');
        $fields->dataFieldByName('KeyStrategy')
            ?->setDescription('Upsert key order, comma-separated: sku, gtin, native. Default: sku,gtin.');
        $fields->dataFieldByName('ScheduleIntervalMins')
            ?->setDescription('Minutes between background runs. 0 = manual only (not scheduled).');
        $fields->dataFieldByName('SourceLocation')
            ?->setDescription('Connector-specific: an upload/SFTP path for Excel, blank for env-configured sources.');

        return $fields;
    }
}
