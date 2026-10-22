<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Registry;

use SilverShop\Import\Registry\ImportSourceRegistry;
use SilverShop\Import\Source\ImportSource;
use SilverShop\Import\Tests\Fake\FakeImportSource;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

class ImportSourceRegistryTest extends SapphireTest
{
    protected $usesDatabase = false;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(ImportSourceRegistry::class, 'sources', ['fake' => FakeImportSource::class]);
        Config::modify()->set(ImportSourceRegistry::class, 'enabled_sources', ['fake']);
    }

    public function testAllReturnsRegisteredSourceKeyedByOwnKey(): void
    {
        $all = ImportSourceRegistry::create()->all();
        $this->assertArrayHasKey('fake', $all);
        $this->assertInstanceOf(ImportSource::class, $all['fake']);
        $this->assertSame('fake', $all['fake']->getKey());
    }

    public function testGetReturnsNullForUnknownKey(): void
    {
        $registry = ImportSourceRegistry::create();
        $this->assertInstanceOf(ImportSource::class, $registry->get('fake'));
        $this->assertNull($registry->get('does-not-exist'));
    }

    public function testEnabledHonoursEnabledSources(): void
    {
        $this->assertTrue(ImportSourceRegistry::create()->isEnabled('fake'));

        Config::modify()->set(ImportSourceRegistry::class, 'enabled_sources', []);
        $this->assertFalse(ImportSourceRegistry::create()->isEnabled('fake'));
        $this->assertArrayNotHasKey('fake', ImportSourceRegistry::create()->enabled());
    }

    public function testEmptyByDefault(): void
    {
        Config::modify()->set(ImportSourceRegistry::class, 'sources', []);
        Config::modify()->set(ImportSourceRegistry::class, 'enabled_sources', []);
        $this->assertSame([], ImportSourceRegistry::create()->all());
        $this->assertSame([], ImportSourceRegistry::create()->enabled());
    }
}
