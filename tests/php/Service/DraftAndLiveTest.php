<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Service;

use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Model\ImportRun;
use SilverShop\Import\Service\ImportEngine;
use SilverShop\Import\Service\OwnershipResolver;
use SilverShop\Import\Source\ImportContext;
use SilverShop\Import\Tests\Support\ImportFixtures;
use SilverShop\Import\Tests\Support\ShopHooksExtension;
use SilverShop\Page\Product;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Versioned\Versioned;

/**
 * An import from the command line finds and writes products on the draft, publishes what may go live, and never
 * makes an editor's unpublished work or an offline product public. Retirement touches only what the profile imported
 * and reaches the live site.
 */
class DraftAndLiveTest extends SapphireTest
{
    use ImportFixtures;

    protected $usesDatabase = true;

    protected static $required_extensions = [
        Product::class => [ShopHooksExtension::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImport();
        ShopHooksExtension::$publishedPrices = [];
    }

    public function testFromTheCommandLine(): void
    {
        $mug = $this->product('MUG', 'Mug', 10.0);
        $this->source(['MUG' => ['Mug', 12.0]]);

        $run = $this->import($this->profile());

        $this->assertSame(ImportRun::STATUS_SUCCESS, $run->Status, (string) $run->Summary);
        $this->assertEqualsWithDelta(12.0, (float) $this->onStage(Versioned::LIVE, $mug->ID)->BasePrice, 0.001);
        $this->assertEqualsWithDelta(12.0, (float) $this->onStage(Versioned::DRAFT, $mug->ID)->BasePrice, 0.001);
        $this->assertSame([10.0, 12.0], ShopHooksExtension::$publishedPrices, 'A hook could ask the price.');
        $this->assertFalse($this->requestLeftBehind, 'No request is left behind for the jobs after it.');
    }

    public function testAPriceChangeGoesLive(): void
    {
        $mug = $this->product('MUG', 'Mug', 10.0);
        $this->source(['MUG' => ['Mug', 9.5]]);

        $this->import($this->profile());

        $this->assertEqualsWithDelta(9.5, (float) $this->onStage(Versioned::LIVE, $mug->ID)->BasePrice, 0.001);
    }

    public function testAProductOnlyOnTheDraftIsFoundWhateverTheReadingMode(): void
    {
        $new = $this->product('NEW', 'New mug', 10.0, false);
        $this->source(['NEW' => ['New mug', 11.0]]);

        // A job that runs after something switched to the live site.
        $this->import($this->profile(), Versioned::LIVE);

        $this->assertSame(1, $this->onDraft(static fn (): int => Product::get()->filter('InternalItemID', 'NEW')->count()));
        $this->assertEqualsWithDelta(11.0, (float) $this->onStage(Versioned::DRAFT, $new->ID)->BasePrice, 0.001);
        $this->assertNull($this->onStage(Versioned::LIVE, $new->ID), 'Not published by the import.');
    }

    public function testAnEditorsUnpublishedPriceIsNotMadePublic(): void
    {
        $this->ownership(['Title' => 'erp-authoritative', 'BasePrice' => 'cms-owns']);
        $mug = $this->product('MUG', 'Mug', 10.0);
        $this->editDraft($mug, ['BasePrice' => 8.0]);
        $this->source(['MUG' => ['Mug from the ERP', 99.0]]);

        $run = $this->import($this->profile('Product', 0, ['OwnershipPreset' => 'project-default']));

        $live = $this->onStage(Versioned::LIVE, $mug->ID);
        $draft = $this->onStage(Versioned::DRAFT, $mug->ID);
        $this->assertEqualsWithDelta(10.0, (float) $live->BasePrice, 0.001, 'The draft price is not made public.');
        $this->assertEqualsWithDelta(8.0, (float) $draft->BasePrice, 0.001);
        $this->assertSame('Mug from the ERP', $draft->Title, 'The import\'s change waits on the draft.');
        $this->assertSame('Mug', $live->Title);
        $this->assertStringContainsString('1 not published', (string) $run->Summary);
    }

    public function testNothingToChangeNothingPublished(): void
    {
        $this->ownership(['Title' => 'erp-authoritative', 'BasePrice' => 'cms-owns']);
        $mug = $this->product('MUG', 'Mug', 10.0);
        $this->editDraft($mug, ['BasePrice' => 8.0]);
        $this->source(['MUG' => ['Mug', 99.0]]);

        $this->import($this->profile('Product', 0, ['OwnershipPreset' => 'project-default']));

        $this->assertEqualsWithDelta(10.0, (float) $this->onStage(Versioned::LIVE, $mug->ID)->BasePrice, 0.001);
    }

    public function testAnOfflineProductStaysOffline(): void
    {
        $mug = $this->product('MUG', 'Mug', 10.0);
        $this->onDraft(static fn () => Product::get()->byID($mug->ID)->doUnpublish());
        $this->source(['MUG' => ['Mug', 12.0]]);

        $this->import($this->profile());

        $this->assertNull($this->onStage(Versioned::LIVE, $mug->ID));
        $this->assertEqualsWithDelta(12.0, (float) $this->onStage(Versioned::DRAFT, $mug->ID)->BasePrice, 0.001);
    }

    public function testANewProductIsPublished(): void
    {
        $this->source(['NEW' => ['New mug', 11.0]]);

        $this->import($this->profile());

        $live = Versioned::get_by_stage(Product::class, Versioned::LIVE)->filter('InternalItemID', 'NEW')->first();
        $this->assertNotNull($live);
        $this->assertEqualsWithDelta(11.0, (float) $live->BasePrice, 0.001);
    }

    public function testOneBadRowDoesNotStopTheRest(): void
    {
        $this->source(['A-1' => ['A', 1.0], 'BAD-1' => ['Bad', 2.0], 'C-1' => ['C', 3.0]]);

        $run = $this->import($this->profile());

        $this->assertSame(2, (int) $run->NumCreated);
        $this->assertSame(1, (int) $run->NumFailed);
    }

    public function testTheSameFileTwiceRetiresNothing(): void
    {
        $profile = $this->profile('Product', 0, ['MissingPolicy' => 'deactivate']);
        $this->source(['A-1' => ['A', 1.0], 'B-1' => ['B', 2.0]]);

        $this->import($profile);
        $this->import($profile);

        foreach (['A-1', 'B-1'] as $sku) {
            foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
                $product = Versioned::get_by_stage(Product::class, $stage)->filter('InternalItemID', $sku)->first();
                $this->assertTrue((bool) $product->AllowPurchase, "$sku can still be bought ($stage).");
            }
        }
    }

    public function testOnlyWhatThisProfileImportedIsRetired(): void
    {
        $fromTheCms = $this->product('CMS-1', 'Made in the CMS', 5.0);
        $profile = $this->profile('Product', 0, ['MissingPolicy' => 'deactivate']);
        $this->source(['A-1' => ['A', 1.0], 'B-1' => ['B', 2.0]]);
        $this->import($profile);

        $this->source(['B-1' => ['B', 2.0]]);
        $this->import($profile);

        $gone = Versioned::get_by_stage(Product::class, Versioned::LIVE)->filter('InternalItemID', 'A-1')->first();
        $this->assertFalse((bool) $gone->AllowPurchase, 'Gone from the source: can\'t be bought on the live site.');
        foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
            $this->assertTrue((bool) $this->onStage($stage, $fromTheCms->ID)->AllowPurchase, "Not imported ($stage).");
            $kept = Versioned::get_by_stage(Product::class, $stage)->filter('InternalItemID', 'B-1')->first();
            $this->assertTrue((bool) $kept->AllowPurchase, "Still sent ($stage).");
        }
    }

    public function testDeleteTakesItOffTheLiveSite(): void
    {
        $profile = $this->profile('Product', 0, ['MissingPolicy' => 'delete']);
        $this->source(['A-1' => ['A', 1.0], 'B-1' => ['B', 2.0]]);
        $this->import($profile);

        $this->source(['B-1' => ['B', 2.0]]);
        $this->import($profile);

        foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
            $this->assertSame(0, Versioned::get_by_stage(Product::class, $stage)->filter('InternalItemID', 'A-1')->count());
            $this->assertSame(1, Versioned::get_by_stage(Product::class, $stage)->filter('InternalItemID', 'B-1')->count());
        }
    }

    /**
     * @param array<string, string> $ownership
     */
    private function ownership(array $ownership): void
    {
        Config::modify()->set(OwnershipResolver::class, 'default_ownership', $ownership);
    }

    /**
     * A full pull, the way `sake tasks:SilverShop-Import-Run` does it from cron.
     */
    private function import(ImportProfile $profile, ?string $stage = null): ImportRun
    {
        return $this->onCommandLine(
            static fn (): ImportRun => ImportEngine::create()->run(new ImportContext($profile, 'Product')),
            $stage
        );
    }
}
