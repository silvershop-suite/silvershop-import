<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\AttributeValue;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Resolves variation axes (size, colour, …) from positional Option fields to silvershop
 * {@link AttributeType} + {@link AttributeValue} records, creating them when missing — the same primitives
 * core's own ProductBulkLoader uses. Axis NAME → AttributeType (by Name, via its find_or_make), axis VALUE
 * → AttributeValue (by Value under that Type). Memoised per run.
 */
class AttributeResolver
{
    use Configurable;
    use Injectable;

    /**
     * How many positional axes to read: Option1Name/Option1Value … up to this many (Shopify-style).
     */
    private static int $max_axes = 3;

    /**
     * @var array<string, AttributeType>
     */
    private array $typeCache = [];

    /**
     * @var array<string, AttributeValue>
     */
    private array $valueCache = [];

    public function resolveType(string $name): ?AttributeType
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $key = mb_strtolower($name);

        return $this->typeCache[$key] ??= AttributeType::find_or_make($name);
    }

    public function resolveValue(AttributeType $type, string $value): ?AttributeValue
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $key = $type->ID . "\0" . mb_strtolower($value);
        if (isset($this->valueCache[$key])) {
            return $this->valueCache[$key];
        }

        $attributeValue = AttributeValue::get()->filter(['TypeID' => $type->ID, 'Value' => $value])->first();
        if (!$attributeValue instanceof AttributeValue) {
            $attributeValue = AttributeValue::create();
            $attributeValue->TypeID = (int) $type->ID;
            $attributeValue->Value = $value;
            $attributeValue->write();
        }

        return $this->valueCache[$key] = $attributeValue;
    }

    /**
     * Parse the positional Option axes from a resolved record's fields.
     *
     * @param array<string, mixed> $fields
     * @return array<int, array{0: AttributeType, 1: AttributeValue}>
     */
    public function axesFrom(array $fields): array
    {
        $axes = [];
        $max = max(1, (int) static::config()->get('max_axes'));
        for ($i = 1; $i <= $max; $i++) {
            $name = $this->field($fields, "Option{$i}Name");
            $value = $this->field($fields, "Option{$i}Value");
            if ($name === '' || $value === '') {
                continue;
            }
            $type = $this->resolveType($name);
            if (!$type instanceof AttributeType) {
                continue;
            }
            $attributeValue = $this->resolveValue($type, $value);
            if ($attributeValue instanceof AttributeValue) {
                $axes[] = [$type, $attributeValue];
            }
        }

        return $axes;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function field(array $fields, string $key): string
    {
        return isset($fields[$key]) && is_scalar($fields[$key]) ? trim((string) $fields[$key]) : '';
    }
}
