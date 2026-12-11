<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverShop\Import\Model\ImportCursor;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Model\ImportRun;
use SilverShop\Import\Model\ImportRunLine;
use SilverShop\Import\Model\ImportStagingRecord;
use SilverShop\Import\Source\ImportContext;
use SilverShop\Import\Source\SourceRecord;
use SilverShop\Import\Support\Domain;
use SilverShop\Import\Support\MissingPolicy;
use SilverShop\Import\Support\Ownership;
use SilverShop\Import\Support\RecordStatus;
use SilverShop\Import\Support\WriteMode;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;
use Throwable;

/**
 * The two-phase engine: STAGE (pull the source into {@link ImportStagingRecord} rows, hashed + cursored)
 * then APPLY (upsert the pending rows onto buyables / stock, ownership- and behaviour-aware), wrapped in an
 * immutable {@link ImportRun}. A dry-run stages and simulates the apply (counts + run lines) without
 * writing any product.
 *
 * v1 scope: it UPDATES existing Product/Variation catalogue fields (ownership-aware), writes PRICE and
 * STOCK, and CREATES top-level Products. Creating Variations (which need a resolvable parent product) is a
 * documented fast-follow — such rows fail with a clear message rather than guessing a parent.
 *
 * The §4.8 safety invariants are enforced here: a source that throws soft-fails the run (existing data is
 * kept); a full pull that returns zero records never triggers the missing-record retirement
 * (deactivate/delete) — the catalogue is never blanked off an empty/failed feed. Retirement only touches what this
 * profile imported before and the source no longer sends; never a product made in the CMS or by another source.
 *
 * Draft and live: the engine always finds and writes products on the draft site, the way an editor does, also from
 * the command line and whatever the caller's reading mode. A new product is published. A change to a published
 * product goes live straight away, unless an editor has unpublished changes on it or it is not published (taken
 * offline, or never published): then the import doesn't publish it, so their work is not made public half-done and an
 * offline product stays offline. The change waits on the draft and the run says how many did. A row that changes
 * nothing publishes nothing.
 */
class ImportEngine
{
    use Injectable;
    use Configurable;

    /**
     * SilverStripe fixed/identity fields a mapping must never write (hasDatabaseField() reports them as
     * writable). Keeps a feed value from re-homing a row onto another record or changing its class/version.
     */
    private const PROTECTED_FIELDS = ['ID', 'ClassName', 'RecordClassName', 'Version', 'Created', 'LastEdited'];

    /**
     * Rows processed per chunk before the ORM caches are reset (bounds peak memory on big feeds).
     */
    private static int $chunk_size = 200;

    /**
     * Per-record run-line logging: 'none', 'failures' (default), or 'all'. 'all' is untenable for a
     * 100k-row feed, so failures-only is the default and the counts live on the run header.
     */
    private static string $log_lines = 'failures';

    /**
     * ParentID for Products created by an import (0 = site root). A ProductCategory ID keeps them tidy.
     */
    private static int $default_parent_id = 0;

    private readonly MappingResolver $mapping;

    private readonly BuyableResolver $buyables;

    private readonly StockWriter $stock;

    private readonly CategoryResolver $categories;

    private readonly BrandResolver $brands;

    private readonly AttributeResolver $attributes;

    /**
     * The newest source timestamp seen in the stage phase, carried to {@see self::updateCursor()}.
     */
    private ?string $pendingCursor = null;

    /**
     * Every external key the source sent in this run, changed or not, for the missing-record retirement.
     *
     * @var array<string, true>
     */
    private array $seenKeys = [];

    /**
     * Products changed on the draft but not published by this run ({@see self::persistBuyable()}).
     */
    private int $keptAsDraft = 0;

    public function __construct(
        ?MappingResolver $mapping = null,
        ?BuyableResolver $buyables = null,
        ?StockWriter $stock = null,
        ?CategoryResolver $categories = null,
        ?BrandResolver $brands = null,
        ?AttributeResolver $attributes = null,
    ) {
        $this->mapping = $mapping ?? MappingResolver::create();
        $this->buyables = $buyables ?? BuyableResolver::create();
        $this->stock = $stock ?? StockWriter::create();
        $this->categories = $categories ?? CategoryResolver::create();
        $this->brands = $brands ?? BrandResolver::create();
        $this->attributes = $attributes ?? AttributeResolver::create();
    }

    /**
     * Run one profile + domain end to end and return the (written) run record. Works the same from the command line,
     * a queued job and the browser: on the draft site, with a request of its own where there is none
     * ({@see self::withRequest()}).
     */
    public function run(ImportContext $context): ImportRun
    {
        return self::withRequest(fn (): ImportRun => Versioned::withVersionedMode(function () use ($context): ImportRun {
            Versioned::set_stage(Versioned::DRAFT);

            return $this->runOnDraft($context);
        }));
    }

    private function runOnDraft(ImportContext $context): ImportRun
    {
        $profile = $context->profile;
        $mode = $context->dryRun
            ? ImportRun::MODE_DRYRUN
            : ($context->isFullPull() ? ImportRun::MODE_FULL : ImportRun::MODE_DELTA);
        $this->seenKeys = [];
        $this->keptAsDraft = 0;
        $this->pendingCursor = null;

        $run = ImportRun::begin($profile, $context->domain, $mode, $context->triggeredBy);
        $run->write();

        $source = $profile->getSource();
        if ($source === null || !$source->isConfigured()) {
            $run->Summary = $source === null
                ? sprintf('Source "%s" is not registered — is its connector installed?', (string) $profile->SourceKey)
                : sprintf('Source "%s" is not configured — nothing run.', $source->getKey());
            $run->finish(ImportRun::STATUS_ABORTED);

            return $run;
        }

        try {
            $staged = $this->stage($context, $run);
        } catch (Throwable $e) {
            // Soft-fail: a source that is unreachable/erroring keeps existing data untouched.
            $run->Summary = 'Source unreachable / fetch failed: ' . $e->getMessage();
            $run->finish(ImportRun::STATUS_ABORTED);

            return $run;
        }

        $this->apply($context, $run);

        // Safety invariant: never retire missing records off an empty/failed full pull.
        if (
            !$context->dryRun
            && $context->isFullPull()
            && $staged > 0
            && $profile->MissingPolicy !== MissingPolicy::NONE
        ) {
            $this->retireMissing($context, $run, $this->seenKeys);
        }

        $this->updateCursor($context, $run);

        $run->finish(null, $this->summarise($run, $staged));

        return $run;
    }

    /**
     * Do something that needs a request, also where there is none. SilverShop's write hooks reach price / currency
     * code ({@code sellingPrice()} → {@code ShopTools::getSession()}), which needs an {@link HTTPRequest} with a
     * {@link Session}; on the command line (a cron job) there is none and asking for a price throws. The request has
     * the address of the site, for links made on the way. A real request (the browser) is used as it is, and
     * everything is as it was afterwards, for the other jobs in the same run.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withRequest(callable $callback): mixed
    {
        $injector = Injector::inst();
        $current = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;
        if (Controller::curr() || ($current instanceof HTTPRequest && $current->hasSession())) {
            return $callback();
        }

        $baseURL = Director::absoluteBaseURL();
        $request = new HTTPRequest('GET', '/');
        $request->setSession(new Session([]));
        $scheme = parse_url($baseURL, PHP_URL_SCHEME);
        $host = parse_url($baseURL, PHP_URL_HOST);
        $port = parse_url($baseURL, PHP_URL_PORT);
        if (is_string($scheme) && $scheme !== '') {
            $request->setScheme(strtolower($scheme));
        }
        if (is_string($host) && $host !== '') {
            $request->addHeader('Host', $host . (is_int($port) ? ':' . $port : ''));
        }
        $injector->registerService($request, HTTPRequest::class);
        try {
            return $callback();
        } finally {
            if ($current instanceof HTTPRequest) {
                $injector->registerService($current, HTTPRequest::class);
            } else {
                $injector->unregisterNamedObject(HTTPRequest::class);
            }
        }
    }

    /**
     * PHASE 1 — pull the source into staging rows. Unchanged rows already applied keep their APPLIED status
     * (hash match) so the apply phase re-does nothing. Returns the number of records seen from the source.
     */
    private function stage(ImportContext $context, ImportRun $run): int
    {
        $profile = $context->profile;
        $source = $profile->getSource();
        if ($source === null) {
            return 0;
        }

        $seen = 0;
        $skippedUnchanged = 0;
        $maxTimestamp = null;
        $chunk = 0;
        $chunkSize = max(1, (int) static::config()->get('chunk_size'));

        foreach ($source->fetch($context) as $record) {
            if (!$record instanceof SourceRecord) {
                continue;
            }
            $seen++;
            $this->seenKeys[$record->externalKey] = true;

            $hash = ImportStagingRecord::canonicalHash($record->fields);
            $row = ImportStagingRecord::get()->filter([
                'SourceKey' => $profile->SourceKey,
                'ExternalKey' => $record->externalKey,
                'Domain' => $record->domain,
            ])->first();

            if (
                $row instanceof ImportStagingRecord
                && $row->PayloadHash === $hash
                && $row->Status === RecordStatus::APPLIED
            ) {
                // Unchanged and already applied — leave it, the apply phase will skip it.
                $skippedUnchanged++;
            } else {
                $row ??= ImportStagingRecord::create();
                $row->SourceKey = (string) $profile->SourceKey;
                $row->ProfileID = $profile->ID;
                $row->ExternalKey = $record->externalKey;
                $row->Domain = $record->domain;
                $row->SourceTimestamp = (string) $record->sourceTimestamp;
                $row->Status = RecordStatus::PENDING;
                $row->Error = '';
                $row->setFields($record->fields);
                $row->write();
            }

            if ($record->sourceTimestamp !== null && $record->sourceTimestamp > (string) $maxTimestamp) {
                $maxTimestamp = $record->sourceTimestamp;
            }

            if (++$chunk % $chunkSize === 0) {
                DataObject::reset();
            }
        }

        $run->NumSkipped = (int) $run->NumSkipped + $skippedUnchanged;
        $this->pendingCursor = $maxTimestamp;

        return $seen;
    }

    /**
     * PHASE 2 — apply every pending staging row for this profile + domain. A row that fails is marked failed and
     * the rest go on.
     */
    private function apply(ImportContext $context, ImportRun $run): void
    {
        $profile = $context->profile;
        $chunk = 0;
        $chunkSize = max(1, (int) static::config()->get('chunk_size'));

        $pending = ImportStagingRecord::get()->filter([
            'ProfileID' => $profile->ID,
            'Domain' => $context->domain,
            'Status' => RecordStatus::PENDING,
        ]);

        foreach ($pending as $row) {
            /** @var ImportStagingRecord $row */
            try {
                $record = new SourceRecord($row->ExternalKey, $row->Domain, $row->fieldsArray(), $row->SourceTimestamp);
                $resolved = $this->mapping->resolve($profile, $record);
                if ($resolved->isValid()) {
                    $this->applyRecord($context, $run, $row, $resolved);
                } else {
                    $this->fail($run, $row, $resolved->errorSummary(), $context->dryRun);
                }
            } catch (Throwable $e) {
                $this->fail($run, $row, $e->getMessage(), $context->dryRun);
            }

            if (++$chunk % $chunkSize === 0) {
                DataObject::reset();
            }
        }
    }

    /**
     * Dispatch one resolved record to its domain handler.
     */
    private function applyRecord(ImportContext $context, ImportRun $run, ImportStagingRecord $row, ResolvedRecord $resolved): void
    {
        switch ($resolved->domain) {
            case Domain::STOCK:
                $this->applyStock($context, $run, $row, $resolved);
                break;
            case Domain::VARIATION:
                $this->applyCatalogue($context, $run, $row, $resolved, Variation::class);
                break;
            case Domain::PRODUCT:
            case Domain::PRICE:
            default:
                $this->applyCatalogue($context, $run, $row, $resolved, Product::class);
                break;
        }
    }

    /**
     * Create/update a catalogue buyable (Product or Variation) honouring the write mode and per-field
     * ownership. Products are published; Variations are plain writes. Variation CREATE is unsupported in v1.
     *
     * @param class-string<DataObject> $class
     */
    private function applyCatalogue(ImportContext $context, ImportRun $run, ImportStagingRecord $row, ResolvedRecord $resolved, string $class): void
    {
        $profile = $context->profile;
        $existing = $this->buyables->resolve($profile, $resolved->domain, $resolved->externalKey, $resolved->fields);
        $writeMode = (string) $profile->WriteMode;
        $isCreate = !($existing instanceof DataObject);

        // Write-mode gating.
        if (!$isCreate && $writeMode === WriteMode::ADD_ONLY) {
            $this->skip($run, $row, $context->dryRun);

            return;
        }
        if ($isCreate && $writeMode === WriteMode::UPDATE_ONLY) {
            $this->skip($run, $row, $context->dryRun);

            return;
        }

        if ($context->dryRun) {
            // Count + log the would-action; never resolve/create categories or brands in a dry-run.
            if ($isCreate) {
                $run->NumCreated = (int) $run->NumCreated + 1;
                $this->logLine($run, $row, ImportRunLine::ACTION_CREATE, '', $this->describe($resolved->fields), '', true);
            } else {
                $run->NumUpdated = (int) $run->NumUpdated + 1;
                $this->logLine($run, $row, ImportRunLine::ACTION_UPDATE, $this->snapshot($existing, $resolved), $this->describe($resolved->fields), '', true);
            }

            return;
        }

        // Creating a variation: resolve/create the parent product (by ProductSKU) and build its axes — the
        // product grouping key is the shared SKU, the variant keys on its own GTIN.
        if ($isCreate && $class === Variation::class) {
            $this->createVariation($run, $row, $resolved);

            return;
        }

        $record = $existing instanceof DataObject ? $existing : Product::create();
        $before = $isCreate ? '' : $this->snapshot($record, $resolved);

        $this->writeOwnedFields($record, $resolved, $isCreate);

        // Relations (Products only — variations inherit their product's category/brand). Primary category =
        // the SiteTree parent (ParentID); brand = the guarded BrandID. Set before the write.
        $categories = $class === Product::class ? $this->resolveCategories($resolved, $isCreate) : [];
        if ($categories !== []) {
            $record->ParentID = (int) $categories[0]->ID;
        } elseif ($isCreate && $class === Product::class) {
            $record->ParentID = (int) static::config()->get('default_parent_id');
        }
        if ($class === Product::class) {
            $this->applyBrand($record, $resolved, $isCreate);
        }

        $this->persistBuyable($record);

        // Category memberships (need the record ID), guarded against duplicate join rows.
        if ($categories !== [] && $record->hasMethod('ProductCategories')) {
            $members = $record->ProductCategories();
            foreach ($categories as $category) {
                if ((int) $members->filter('ID', $category->ID)->count() === 0) {
                    $members->add((int) $category->ID);
                }
            }
        }

        $row->markApplied($record);
        $row->write();

        if ($isCreate) {
            $run->NumCreated = (int) $run->NumCreated + 1;
            $this->logLine($run, $row, ImportRunLine::ACTION_CREATE, '', $this->describe($resolved->fields), '', false);
        } else {
            $run->NumUpdated = (int) $run->NumUpdated + 1;
            $this->logLine($run, $row, ImportRunLine::ACTION_UPDATE, $before, $this->snapshot($record, $resolved), '', false);
        }
    }

    /**
     * Apply a stock level to the resolved buyable. Stock is always ERP-authoritative.
     */
    private function applyStock(ImportContext $context, ImportRun $run, ImportStagingRecord $row, ResolvedRecord $resolved): void
    {
        if (!$this->stock->available()) {
            $this->fail($run, $row, 'Stock module (silvershop/stock) is not installed.', $context->dryRun);

            return;
        }

        $buyable = $this->buyables->resolve($context->profile, Domain::STOCK, $resolved->externalKey, $resolved->fields);
        if (!$buyable instanceof DataObject) {
            $this->fail($run, $row, 'No buyable matched this stock record.', $context->dryRun);

            return;
        }

        $qty = $this->stockQuantity($resolved->fields);
        if (!$context->dryRun) {
            if (!$this->stock->write($buyable, $qty)) {
                $this->fail($run, $row, 'Stock write failed (no warehouse configured?).', $context->dryRun);

                return;
            }
            $row->markApplied($buyable);
            $row->write();
        }
        $run->NumUpdated = (int) $run->NumUpdated + 1;
        $this->logLine($run, $row, ImportRunLine::ACTION_UPDATE, '', 'Quantity=' . $qty, '', $context->dryRun);
    }

    /**
     * Create a variation: resolve (or create) the parent product by the mapped `ProductSKU`, create the
     * variation under it (keyed by its own GTIN via the mapped fields), and build its attribute axes from
     * the Option* fields. The parent is created minimally when absent — its own product row, if the feed
     * has one, enriches Title/price/etc. A lone product with no variant rows stays a simple product; a
     * variation is only ever created from a Variation-domain record.
     */
    private function createVariation(ImportRun $run, ImportStagingRecord $row, ResolvedRecord $resolved): void
    {
        $parentSku = isset($resolved->fields['ProductSKU']) && is_scalar($resolved->fields['ProductSKU'])
            ? trim((string) $resolved->fields['ProductSKU'])
            : '';
        if ($parentSku === '') {
            $this->fail($run, $row, 'Variation needs a mapped ProductSKU to resolve its parent product.', false);

            return;
        }

        $product = $this->resolveOrCreateProduct($parentSku);

        $variation = Variation::create();
        $variation->ProductID = (int) $product->ID;
        $this->writeOwnedFields($variation, $resolved, true);
        if ((string) $variation->InternalItemID === '') {
            $variation->InternalItemID = $parentSku;
        }
        $variation->write();

        foreach ($this->attributes->axesFrom($resolved->fields) as [$type, $value]) {
            if ((int) $product->VariationAttributeTypes()->filter('ID', $type->ID)->count() === 0) {
                $product->VariationAttributeTypes()->add((int) $type->ID);
            }
            if ((int) $variation->AttributeValues()->filter('ID', $value->ID)->count() === 0) {
                $variation->AttributeValues()->add((int) $value->ID);
            }
        }

        $row->markApplied($variation);
        $row->write();
        $run->NumCreated = (int) $run->NumCreated + 1;
        $this->logLine($run, $row, ImportRunLine::ACTION_CREATE, '', $this->describe($resolved->fields), '', false);
    }

    /**
     * Find a product by SKU (InternalItemID), or create a minimal published one under the default parent.
     */
    private function resolveOrCreateProduct(string $sku): Product
    {
        $product = Product::get()->filter('InternalItemID', $sku)->first();
        if ($product instanceof Product) {
            return $product;
        }
        $product = Product::create();
        $product->InternalItemID = $sku;
        $product->Title = $sku;
        $product->ParentID = (int) static::config()->get('default_parent_id');
        $this->persistBuyable($product);

        return $product;
    }

    /**
     * Write the mapped fields onto a record honouring ownership: ERP-authoritative always; import-once only
     * on create; cms-owns never. Non-database fields and the stock pseudo-fields are skipped.
     */
    private function writeOwnedFields(DataObject $record, ResolvedRecord $resolved, bool $isCreate): void
    {
        foreach ($resolved->fields as $field => $value) {
            // Pseudo-targets handled elsewhere (stock → applyStock; category/brand → relations).
            if (in_array($field, ['Quantity', 'Stock', 'Category', 'Brand'], true)) {
                continue;
            }
            // Never let a mapping write SilverStripe's fixed/identity fields: hasDatabaseField() reports
            // them as writable, so a feed value mapped (even by mistake) to ID/ClassName could re-home a
            // row onto another record or change its class. The feed supplies values, so this stays off the
            // table regardless of how a profile is configured.
            if (in_array($field, self::PROTECTED_FIELDS, true)) {
                continue;
            }
            if (!$record->hasDatabaseField($field)) {
                continue;
            }
            if ($this->ownershipAllows($resolved, $field, $isCreate)) {
                $record->setField($field, $value);
            }
        }
    }

    /**
     * Whether a mapped target field may be written: ERP-authoritative always, import-once only on create,
     * cms-owns never.
     */
    private function ownershipAllows(ResolvedRecord $resolved, string $field, bool $isCreate): bool
    {
        $ownership = $resolved->ownership[$field] ?? Ownership::IMPORT_ONCE;

        return match ($ownership) {
            Ownership::ERP_AUTHORITATIVE => true,
            Ownership::IMPORT_ONCE => $isCreate,
            default => false,
        };
    }

    /**
     * Resolve the product's category from a mapped `Category` field (a category name/title), honouring
     * ownership. Returns null when unmapped, ownership-blocked, empty, or unresolvable.
     */
    /**
     * Resolve the product's categories from a mapped `Category` field — a ` > `-joined path, or several
     * `|`-separated paths — honouring ownership. The first leaf is the primary (ParentID); all are memberships.
     *
     * @return array<int, ProductCategory>
     */
    private function resolveCategories(ResolvedRecord $resolved, bool $isCreate): array
    {
        if (!isset($resolved->fields['Category']) || !$this->ownershipAllows($resolved, 'Category', $isCreate)) {
            return [];
        }
        $value = is_scalar($resolved->fields['Category']) ? (string) $resolved->fields['Category'] : '';

        return $value !== '' ? $this->categories->resolvePaths($value) : [];
    }

    /**
     * Set the product's brand from a mapped `Brand` field (a brand name), guarded on silvershop-suite/brands
     * being installed + the BrandID field existing + ownership.
     */
    private function applyBrand(DataObject $record, ResolvedRecord $resolved, bool $isCreate): void
    {
        if (!isset($resolved->fields['Brand']) || !$this->brands->available() || !$record->hasDatabaseField('BrandID')) {
            return;
        }
        if (!$this->ownershipAllows($resolved, 'Brand', $isCreate)) {
            return;
        }
        $name = is_scalar($resolved->fields['Brand']) ? (string) $resolved->fields['Brand'] : '';
        $brand = $name !== '' ? $this->brands->resolve($name) : null;
        if ($brand !== null) {
            $record->setField('BrandID', (int) $brand->ID);
        }
    }

    /**
     * Save a buyable on the draft, and publish it when that is safe: a new product, or a change to a published
     * product without unpublished changes of an editor. Otherwise the change waits on the draft ({@see
     * self::$keptAsDraft}). A buyable without draft and live (a Variation) is simply saved.
     */
    private function persistBuyable(DataObject $record): void
    {
        $isNew = !$record->isInDB();
        $hasStages = $record->hasExtension(Versioned::class) && $record->hasStages();
        if ($isNew || !$hasStages) {
            $record->write();
            if ($isNew && $hasStages && $record->hasMethod('publishRecursive')) {
                $record->publishRecursive();
            }

            return;
        }

        $isChanged = $record->isChanged(null, DataObject::CHANGE_VALUE);
        $mayGoLive = $record->isPublished() && !$record->isModifiedOnDraft();
        $record->write();
        if (!$isChanged) {
            return;
        }
        if ($mayGoLive) {
            $record->publishRecursive();

            return;
        }
        $this->keptAsDraft++;
    }

    /**
     * Retire what this profile imported before for this domain and the source no longer sends, per the profile's
     * MissingPolicy. Only buyables an earlier run of this profile wrote (its applied staging rows): never a product
     * made in the CMS or imported by another profile, and whatever key the source uses (a SKU or an EAN). Deactivating
     * reaches the live site the same way an update does ({@see self::persistBuyable()}); deleting archives a product,
     * so it is gone from the live site too.
     *
     * @param array<string, true> $seenKeys every key the source sent in this full pull
     */
    private function retireMissing(ImportContext $context, ImportRun $run, array $seenKeys): void
    {
        $policy = (string) $context->profile->MissingPolicy;
        $rows = ImportStagingRecord::get()->filter([
            'ProfileID' => (int) $context->profile->ID,
            'Domain' => $context->domain,
            'Status' => RecordStatus::APPLIED,
            'TargetID:GreaterThan' => 0,
        ]);

        foreach ($rows as $row) {
            /** @var ImportStagingRecord $row */
            if (isset($seenKeys[(string) $row->ExternalKey])) {
                continue;
            }
            $buyable = $row->Target();
            if (!($buyable instanceof Product || $buyable instanceof Variation) || !$buyable->exists()) {
                continue;
            }
            $key = (string) $row->ExternalKey;

            try {
                if ($policy === MissingPolicy::DELETE) {
                    $this->logLine($run, null, ImportRunLine::ACTION_DELETE, $key, '', '', false, $context->domain, $key);
                    if ($buyable->hasMethod('doArchive') && $buyable->hasStages()) {
                        $buyable->doArchive();
                    } else {
                        $buyable->delete();
                    }
                } elseif ($buyable->hasDatabaseField('AllowPurchase')) {
                    if (!$buyable->getField('AllowPurchase')) {
                        continue;
                    }
                    $buyable->setField('AllowPurchase', false);
                    $this->persistBuyable($buyable);
                    $this->logLine($run, null, ImportRunLine::ACTION_DEACTIVATE, $key, '', '', false, $context->domain, $key);
                } else {
                    $this->stock->deactivate($buyable);
                    $this->logLine($run, null, ImportRunLine::ACTION_DEACTIVATE, $key, '', '', false, $context->domain, $key);
                }
            } catch (Throwable $e) {
                $run->NumFailed = (int) $run->NumFailed + 1;
                $this->logLine(
                    $run,
                    null,
                    ImportRunLine::ACTION_FAIL,
                    $key,
                    '',
                    'Could not retire: ' . $e->getMessage(),
                    false,
                    $context->domain,
                    $key
                );
            }
        }
    }

    private function updateCursor(ImportContext $context, ImportRun $run): void
    {
        if ($context->dryRun || $this->pendingCursor === null) {
            return;
        }
        $cursor = ImportCursor::forProfileDomain($context->profile, $context->domain);
        $cursor->LastTimestamp = $this->pendingCursor;
        $cursor->LastRunAt = date('Y-m-d H:i:s');
        $cursor->write();
    }

    private function fail(ImportRun $run, ImportStagingRecord $row, string $error, bool $dryRun): void
    {
        if (!$dryRun) {
            $row->Status = RecordStatus::FAILED;
            $row->Error = $error;
            $row->write();
        }
        $run->NumFailed = (int) $run->NumFailed + 1;
        $this->logLine($run, $row, ImportRunLine::ACTION_FAIL, '', '', $error, $dryRun);
    }

    private function skip(ImportRun $run, ImportStagingRecord $row, bool $dryRun): void
    {
        if (!$dryRun) {
            $row->Status = RecordStatus::SKIPPED;
            $row->write();
        }
        $run->NumSkipped = (int) $run->NumSkipped + 1;
        $this->logLine($run, $row, ImportRunLine::ACTION_SKIP, '', '', '', $dryRun);
    }

    /**
     * Record a run line when logging is enabled. 'failures' logs only fail actions; 'all' logs everything.
     */
    private function logLine(
        ImportRun $run,
        ?ImportStagingRecord $row,
        string $action,
        string $before,
        string $after,
        string $error,
        bool $dryRun,
        ?string $domain = null,
        ?string $externalKey = null,
    ): void {
        $mode = (string) static::config()->get('log_lines');
        if ($mode === 'none') {
            return;
        }
        if ($mode === 'failures' && $action !== ImportRunLine::ACTION_FAIL) {
            return;
        }

        $line = ImportRunLine::create();
        $line->RunID = $run->ID;
        $line->ExternalKey = $externalKey ?? ($row->ExternalKey ?? '');
        $line->Domain = $domain ?? ($row->Domain ?? $run->Domain);
        $line->Action = $action;
        $line->Before = $before;
        $line->After = $after;
        $line->Error = $error;
        $line->write();
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function stockQuantity(array $fields): int
    {
        $value = $fields['Quantity'] ?? $fields['Stock'] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    private function snapshot(DataObject $record, ResolvedRecord $resolved): string
    {
        $parts = [];
        foreach (array_keys($resolved->fields) as $field) {
            if ($record->hasDatabaseField((string) $field)) {
                $parts[] = $field . '=' . (string) $record->getField((string) $field);
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function describe(array $fields): string
    {
        $parts = [];
        foreach ($fields as $field => $value) {
            $parts[] = $field . '=' . (is_scalar($value) ? (string) $value : gettype($value));
        }

        return implode(', ', $parts);
    }

    private function summarise(ImportRun $run, int $staged): string
    {
        $summary = sprintf(
            'Staged %d; created %d, updated %d, skipped %d, failed %d.',
            $staged,
            (int) $run->NumCreated,
            (int) $run->NumUpdated,
            (int) $run->NumSkipped,
            (int) $run->NumFailed
        );
        if ($this->keptAsDraft > 0) {
            $summary .= sprintf(
                ' %d not published: an editor has unpublished changes on them, or they are not published.',
                $this->keptAsDraft
            );
        }

        return $summary;
    }
}
