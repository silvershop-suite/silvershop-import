<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Service;

use SilverShop\Import\Service\MappingResolver;
use SilverStripe\Dev\SapphireTest;

/**
 * Transform coverage for {@link MappingResolver::applyTransform()} (pure, no DB). The full resolve() path
 * (profile + mappings + ownership) is covered by the engine integration tests.
 */
class MappingResolverTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testTrim(): void
    {
        $this->assertSame('abc', MappingResolver::applyTransform('trim', '  abc '));
    }

    public function testNumberAndInteger(): void
    {
        $this->assertSame(12.5, MappingResolver::applyTransform('number', ' 12.5 '));
        $this->assertSame(7, MappingResolver::applyTransform('integer', '7'));
        // Non-numeric passes through unchanged under number/integer.
        $this->assertSame('n/a', MappingResolver::applyTransform('number', 'n/a'));
    }

    public function testBoolean(): void
    {
        $this->assertTrue(MappingResolver::applyTransform('boolean', 'yes'));
        $this->assertTrue(MappingResolver::applyTransform('boolean', '1'));
        $this->assertFalse(MappingResolver::applyTransform('boolean', 'no'));
        $this->assertFalse(MappingResolver::applyTransform('boolean', ''));
    }

    public function testCaseTransforms(): void
    {
        $this->assertSame('ABC', MappingResolver::applyTransform('uppercase', 'abc'));
        $this->assertSame('abc', MappingResolver::applyTransform('lowercase', 'ABC'));
    }

    public function testDateNormalisesOrPassesThrough(): void
    {
        $this->assertSame('2026-10-01 00:00:00', MappingResolver::applyTransform('date', '2026-10-01'));
        $this->assertSame('not-a-date', MappingResolver::applyTransform('date', 'not-a-date'));
    }

    public function testUnknownAndNullPassThrough(): void
    {
        $this->assertSame('x', MappingResolver::applyTransform('none', 'x'));
        $this->assertSame('x', MappingResolver::applyTransform('bogus', 'x'));
        $this->assertNull(MappingResolver::applyTransform('trim', null));
    }
}
