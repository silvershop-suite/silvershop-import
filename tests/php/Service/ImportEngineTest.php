<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Service;

use SilverShop\Import\Model\FieldMapping;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Model\ImportRun;
use SilverShop\Import\Model\ImportStagingRecord;
use SilverShop\Import\Registry\ImportSourceRegistry;
use SilverShop\Import\Service\ImportEngine;
use SilverShop\Import\Source\ImportContext;
use SilverShop\Import\Source\SourceRecord;
use SilverShop\Import\Tests\Fake\FakeImportSource;
use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * End-to-end engine coverage: stage (via a fake source) → apply onto a real Product, asserting the write
 * path and the ownership behaviour. This is the integration test the live roundtrip proved we needed — it
 * exercises the ImportRun write that a bad field name (e.g. a count field colliding with the built-in
 * Created timestamp) would break.
 */
class ImportEngineTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(ImportSourceRegistry::class, 'sources', ['fake' => FakeImportSource::class]);
        Config::modify()->set(ImportSourceRegistry::class, 'enabled_sources', ['fake']);
    }

    private function makeProduct(string $sku, string $title, float $price): Product
    {
        $product = Product::create();
        $product->InternalItemID = $sku;
        $product->Title = $title;
        $product->BasePrice = $price;
        $product->write();
        $product->publishRecursive();

        return $product;
    }

    private function makeProfile(string $preset): ImportProfile
    {
        $profile = ImportProfile::create();
        $profile->Title = 'Engine test';
        $profile->SourceKey = 'fake';
        $profile->Domains = 'Product';
        $profile->WriteMode = 'upsert';
        $profile->MissingPolicy = 'none';
        $profile->KeyStrategy = 'sku';
        $profile->OwnershipPreset = $preset;
        $profile->Enabled = true;
        $profile->write();

        $mappings = [
            ['InternalItemID', 'InternalItemID', 'trim'],
            ['Title', 'Title', 'trim'],
            ['BasePrice', 'BasePrice', 'number'],
            ['Category', 'Category', 'trim'],
            ['Brand', 'Brand', 'trim'],
        ];
        foreach ($mappings as $i => [$src, $tgt, $tf]) {
            $mapping = FieldMapping::create();
            $mapping->ProfileID = $profile->ID;
            $mapping->Domain = 'Product';
            $mapping->SourceField = $src;
            $mapping->TargetField = $tgt;
            $mapping->Transform = $tf;
            $mapping->Sort = $i;
            $mapping->write();
        }

        return $profile;
    }

    /**
     * @param array<int, SourceRecord> $records
     */
    private function primeSource(array $records): void
    {
        /** @var FakeImportSource $source */
        $source = Injector::inst()->get(FakeImportSource::class);
        $source->records = $records;
    }

    public function testFullErpUpdatesExistingProduct(): void
    {
        $product = $this->makeProduct('ENG-SKU-1', 'Original Title', 10.00);
        $this->primeSource([
            new SourceRecord('ENG-SKU-1', 'Product', [
                'InternalItemID' => 'ENG-SKU-1',
                'Title' => 'Updated Title',
                'BasePrice' => '25.50',
            ]),
        ]);

        $run = ImportEngine::create()->run(new ImportContext($this->makeProfile('full-erp'), 'Product'));

        $this->assertSame(ImportRun::STATUS_SUCCESS, $run->Status);
        $this->assertSame(1, (int) $run->NumUpdated);
        $this->assertSame(0, (int) $run->NumFailed);

        $fresh = Product::get()->byID($product->ID);
        $this->assertSame('Updated Title', $fresh->Title);
        $this->assertEqualsWithDelta(25.50, (float) $fresh->BasePrice, 0.001);
    }

    public function testImportOnceLeavesExistingUntouched(): void
    {
        // project-default preset → fallback import-once → an existing product's fields are NOT overwritten.
        $product = $this->makeProduct('ENG-SKU-2', 'Keep Me', 7.00);
        $this->primeSource([
            new SourceRecord('ENG-SKU-2', 'Product', [
                'InternalItemID' => 'ENG-SKU-2',
                'Title' => 'Should Not Apply',
                'BasePrice' => '99.00',
            ]),
        ]);

        ImportEngine::create()->run(new ImportContext($this->makeProfile('project-default'), 'Product'));

        $fresh = Product::get()->byID($product->ID);
        $this->assertSame('Keep Me', $fresh->Title);
        $this->assertEqualsWithDelta(7.00, (float) $fresh->BasePrice, 0.001);
    }

    public function testIgnoresMappingsTargetingProtectedFields(): void
    {
        // A feed must not be able to re-home or re-class a record: a mapping onto a fixed field (ClassName)
        // is silently skipped, while a normal field on the same record still applies.
        $product = $this->makeProduct('PROT-1', 'Protected', 5.00);
        $originalClass = $product->ClassName;

        $profile = ImportProfile::create();
        $profile->Title = 'Protected fields';
        $profile->SourceKey = 'fake';
        $profile->Domains = 'Product';
        $profile->WriteMode = 'upsert';
        $profile->MissingPolicy = 'none';
        $profile->KeyStrategy = 'sku';
        $profile->OwnershipPreset = 'full-erp';
        $profile->Enabled = true;
        $profile->write();

        $mappings = [['InternalItemID', 'InternalItemID'], ['ClassName', 'ClassName'], ['Title', 'Title']];
        foreach ($mappings as $i => [$src, $tgt]) {
            $mapping = FieldMapping::create();
            $mapping->ProfileID = $profile->ID;
            $mapping->Domain = 'Product';
            $mapping->SourceField = $src;
            $mapping->TargetField = $tgt;
            $mapping->Transform = 'trim';
            $mapping->Sort = $i;
            $mapping->write();
        }

        $this->primeSource([
            new SourceRecord('PROT-1', 'Product', [
                'InternalItemID' => 'PROT-1',
                'ClassName' => ProductCategory::class, // attempt to re-class the product via the feed
                'Title' => 'Renamed',
            ]),
        ]);

        ImportEngine::create()->run(new ImportContext($profile, 'Product'));

        $fresh = Product::get()->byID($product->ID);
        $this->assertInstanceOf(Product::class, $fresh);
        // ClassName was NOT overwritten by the feed; a normal field (Title) still applied.
        $this->assertSame($originalClass, $fresh->ClassName);
        $this->assertSame('Renamed', $fresh->Title);
    }

    public function testAssignsCategoryByNameCreatingItWhenMissing(): void
    {
        // Category assignment is core (ProductCategory). The brand path is guarded on silvershop-suite/brands
        // and is live-verified on the dev site (brands isn't a clean-room dep to avoid its search-facet dep).
        $product = $this->makeProduct('REL-1', 'Relations', 5.00);
        $this->primeSource([
            new SourceRecord('REL-1', 'Product', [
                'InternalItemID' => 'REL-1',
                'Title' => 'Relations',
                'Category' => 'Footwear',
                // Brand present but no brands module here -> applyBrand() must no-op cleanly (no error).
                'Brand' => 'Acme',
            ]),
        ]);

        ImportEngine::create()->run(new ImportContext($this->makeProfile('full-erp'), 'Product'));

        $fresh = Product::get()->byID($product->ID);

        // Category created + set as the product's SiteTree parent and a ProductCategories member.
        $category = ProductCategory::get()->filter('Title', 'Footwear')->first();
        $this->assertInstanceOf(ProductCategory::class, $category);
        $this->assertSame((int) $category->ID, (int) $fresh->ParentID);
        $this->assertSame(1, (int) $fresh->ProductCategories()->filter('ID', $category->ID)->count());

        // Brand gracefully skipped without the brands module (no BrandID field, no error).
        $this->assertFalse($fresh->hasDatabaseField('BrandID'));
    }

    public function testAssignsNestedAndMultipleCategoryPaths(): void
    {
        $product = $this->makeProduct('REL-2', 'Nested', 9.00);
        $this->primeSource([
            new SourceRecord('REL-2', 'Product', [
                'InternalItemID' => 'REL-2',
                'Title' => 'Nested',
                'Category' => 'Men > Shoes | Clearance',
            ]),
        ]);

        ImportEngine::create()->run(new ImportContext($this->makeProfile('full-erp'), 'Product'));

        $men = ProductCategory::get()->filter(['Title' => 'Men', 'ParentID' => 0])->first();
        $shoes = ProductCategory::get()->filter('Title', 'Shoes')->first();
        $clearance = ProductCategory::get()->filter(['Title' => 'Clearance', 'ParentID' => 0])->first();
        $this->assertInstanceOf(ProductCategory::class, $men);
        $this->assertInstanceOf(ProductCategory::class, $shoes);
        $this->assertInstanceOf(ProductCategory::class, $clearance);
        // Tree: Shoes is a child of Men.
        $this->assertSame((int) $men->ID, (int) $shoes->ParentID);

        $fresh = Product::get()->byID($product->ID);
        // Primary parent = first path's leaf (Shoes); both leaves are memberships.
        $this->assertSame((int) $shoes->ID, (int) $fresh->ParentID);
        $this->assertSame(2, (int) $fresh->ProductCategories()->count());
        $this->assertSame(1, (int) $fresh->ProductCategories()->filter('ID', $shoes->ID)->count());
        $this->assertSame(1, (int) $fresh->ProductCategories()->filter('ID', $clearance->ID)->count());
    }

    private function makeVariationProfile(): ImportProfile
    {
        $profile = ImportProfile::create();
        $profile->Title = 'Variation test';
        $profile->SourceKey = 'fake';
        $profile->Domains = 'Variation';
        $profile->WriteMode = 'upsert';
        $profile->MissingPolicy = 'none';
        $profile->KeyStrategy = 'gtin'; // variants share the SKU, so key on the unique GTIN
        $profile->OwnershipPreset = 'full-erp';
        $profile->Enabled = true;
        $profile->write();

        $mappings = [
            ['ProductSKU', 'ProductSKU', 'trim'],
            ['GTIN', 'GTIN', 'trim'],
            ['Price', 'Price', 'number'],
            ['Option1Name', 'Option1Name', 'trim'],
            ['Option1Value', 'Option1Value', 'trim'],
        ];
        foreach ($mappings as $i => [$src, $tgt, $tf]) {
            $mapping = FieldMapping::create();
            $mapping->ProfileID = $profile->ID;
            $mapping->Domain = 'Variation';
            $mapping->SourceField = $src;
            $mapping->TargetField = $tgt;
            $mapping->Transform = $tf;
            $mapping->Sort = $i;
            $mapping->write();
        }

        return $profile;
    }

    public function testCreatesVariationsUnderParentKeyedByGtinWithAxes(): void
    {
        $product = $this->makeProduct('PARENT-1', 'Parent', 20.00);
        // Valid EAN-13s (product-identity validates the check digit on write).
        $this->primeSource([
            new SourceRecord('4006381333931', 'Variation', ['ProductSKU' => 'PARENT-1', 'GTIN' => '4006381333931', 'Price' => '12.00', 'Option1Name' => 'Colour', 'Option1Value' => 'Red']),
            new SourceRecord('4012345678901', 'Variation', ['ProductSKU' => 'PARENT-1', 'GTIN' => '4012345678901', 'Price' => '13.00', 'Option1Name' => 'Colour', 'Option1Value' => 'Blue']),
        ]);
        $profile = $this->makeVariationProfile();

        $run = ImportEngine::create()->run(new ImportContext($profile, 'Variation'));
        $diag = sprintf('created=%d failed=%d skipped=%d', (int) $run->NumCreated, (int) $run->NumFailed, (int) $run->NumSkipped);
        $firstError = ImportStagingRecord::get()->filter('Status', 'Failed')->first();
        if ($firstError) {
            $diag .= ' | err=' . $firstError->Error;
        }

        $product = Product::get()->byID($product->ID);
        // Two variations created under the one parent product, keyed by their distinct GTINs.
        $this->assertSame(2, (int) $product->Variations()->count(), $diag);
        // The Colour axis type was added to the product once.
        $this->assertSame(1, (int) $product->VariationAttributeTypes()->filter('Name', 'Colour')->count());

        $red = $product->Variations()->filter('GTIN', '4006381333931')->first();
        $this->assertNotNull($red);
        $this->assertSame((int) $product->ID, (int) $red->ProductID);
        $this->assertSame('Red', (string) $red->AttributeValues()->first()->Value);

        // Idempotent: re-running the same profile does not duplicate the variations.
        ImportEngine::create()->run(new ImportContext($profile, 'Variation'));
        $this->assertSame(2, (int) Product::get()->byID($product->ID)->Variations()->count());
    }
}
