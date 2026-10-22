<?php

declare(strict_types=1);

namespace SilverShop\Import\Tests\Service;

use SilverShop\Import\Service\FieldValidator;
use SilverStripe\Dev\SapphireTest;

class FieldValidatorTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testEmptyValueOnlyFailsRequired(): void
    {
        $this->assertSame([], FieldValidator::validate(['numeric', 'gtin'], ''));
        $this->assertNotSame([], FieldValidator::validate(['required'], ''));
        $this->assertSame([], FieldValidator::validate(['required'], 'x'));
    }

    public function testNumericAndInteger(): void
    {
        $this->assertSame([], FieldValidator::validate(['numeric'], '12.5'));
        $this->assertNotSame([], FieldValidator::validate(['numeric'], 'abc'));
        $this->assertSame([], FieldValidator::validate(['integer'], '42'));
        $this->assertNotSame([], FieldValidator::validate(['integer'], '42.5'));
    }

    public function testInSet(): void
    {
        $this->assertSame([], FieldValidator::validate(['in-set:S|M|L'], 'M'));
        $this->assertNotSame([], FieldValidator::validate(['in-set:S|M|L'], 'XL'));
    }

    public function testGtinFallbackLengthWhenProductIdentityAbsent(): void
    {
        // Without silvershop-suite/product-identity the fallback accepts 8/12/13/14-digit codes.
        $this->assertSame([], FieldValidator::validate(['gtin'], '4006381333931'));
        $this->assertNotSame([], FieldValidator::validate(['gtin'], '123'));
    }

    public function testMultipleRulesAccumulateErrors(): void
    {
        $errors = FieldValidator::validate(['required', 'numeric'], 'abc');
        $this->assertCount(1, $errors); // not required (non-empty), but not numeric
    }
}
