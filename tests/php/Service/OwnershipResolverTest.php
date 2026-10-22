<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Service;

use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Service\OwnershipResolver;
use SilverShop\Import\Support\Ownership;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * The layered source-of-truth resolution: per-FieldMapping → profile preset → project YAML → fallback.
 */
class OwnershipResolverTest extends SapphireTest
{
    protected $usesDatabase = false;

    private function profile(string $preset): ImportProfile
    {
        $profile = ImportProfile::create();
        $profile->OwnershipPreset = $preset;

        return $profile;
    }

    public function testMappingOverrideWinsOverEverything(): void
    {
        $resolver = OwnershipResolver::create();
        // full-erp preset would say erp-authoritative, but the per-field CMS value wins.
        $this->assertSame(
            Ownership::CMS_OWNS,
            $resolver->resolve($this->profile(OwnershipResolver::PRESET_FULL_ERP), 'Title', Ownership::CMS_OWNS)
        );
    }

    public function testFullErpPresetIsWildcard(): void
    {
        $resolver = OwnershipResolver::create();
        $profile = $this->profile(OwnershipResolver::PRESET_FULL_ERP);
        $this->assertSame(Ownership::ERP_AUTHORITATIVE, $resolver->resolve($profile, 'Title', Ownership::INHERIT));
        $this->assertSame(Ownership::ERP_AUTHORITATIVE, $resolver->resolve($profile, 'Content', Ownership::INHERIT));
    }

    public function testPosPricePresetOwnsPriceButNotTitle(): void
    {
        $resolver = OwnershipResolver::create();
        $profile = $this->profile(OwnershipResolver::PRESET_POS_PRICE);
        $this->assertSame(Ownership::ERP_AUTHORITATIVE, $resolver->resolve($profile, 'BasePrice', Ownership::INHERIT));
        // Title falls through to the shipped fallback (import-once).
        $this->assertSame(Ownership::IMPORT_ONCE, $resolver->resolve($profile, 'Title', Ownership::INHERIT));
    }

    public function testProjectYamlDefaultAppliesUnderProjectDefaultPreset(): void
    {
        Config::modify()->set(OwnershipResolver::class, 'default_ownership', ['Title' => Ownership::ERP_AUTHORITATIVE]);
        $resolver = OwnershipResolver::create();
        $profile = $this->profile(OwnershipResolver::PRESET_PROJECT_DEFAULT);
        $this->assertSame(Ownership::ERP_AUTHORITATIVE, $resolver->resolve($profile, 'Title', Ownership::INHERIT));
        // A field not in the YAML map still falls back.
        $this->assertSame(Ownership::IMPORT_ONCE, $resolver->resolve($profile, 'Content', Ownership::INHERIT));
    }

    public function testShippedFallbackIsImportOnce(): void
    {
        $resolver = OwnershipResolver::create();
        $profile = $this->profile(OwnershipResolver::PRESET_PROJECT_DEFAULT);
        $this->assertSame(Ownership::IMPORT_ONCE, $resolver->resolve($profile, 'Whatever', Ownership::INHERIT));
    }
}
