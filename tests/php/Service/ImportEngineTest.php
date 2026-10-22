<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Service;

use SilverShop\Import\Model\FieldMapping;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Model\ImportRun;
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
}
