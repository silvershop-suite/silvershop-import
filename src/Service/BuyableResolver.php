<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Support\Domain;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;

/**
 * Finds the existing buyable a staged record should upsert onto, by the profile's key strategy (default
 * SKU → GTIN → source-native). Returns null when none matches (the engine then creates, subject to the
 * write mode). Keys come from the mapped target fields when present, else the record's external key.
 *
 *  - SKU  → core's {@code InternalItemID} on Product / Variation.
 *  - GTIN → silvershop-suite/product-identity's {@code GTIN} field, used only when that module is installed
 *           (guarded by a schema check, so the core works without it).
 *
 * For the Stock / Price domains the buyable is resolved against Variation first (EAN usually keys a
 * variation) then Product.
 */
class BuyableResolver
{
    use Injectable;

    /**
     * @param array<string, mixed> $targetFields
     */
    public function resolve(ImportProfile $profile, string $domain, string $externalKey, array $targetFields): ?DataObject
    {
        $classes = $this->classesForDomain($domain);
        if ($classes === []) {
            return null;
        }

        $sku = $this->candidate($targetFields, 'InternalItemID', $externalKey);
        $gtin = $this->candidate($targetFields, 'GTIN', $externalKey);

        foreach ($profile->keyStrategyList() as $strategy) {
            foreach ($classes as $class) {
                $match = match (strtolower($strategy)) {
                    'sku' => $sku !== '' ? $this->findByField($class, 'InternalItemID', $sku) : null,
                    'gtin' => $gtin !== '' ? $this->findByField($class, 'GTIN', $gtin) : null,
                    default => null,
                };
                if ($match instanceof DataObject) {
                    return $match;
                }
            }
        }

        return null;
    }

    /**
     * The candidate buyable classes to search for a domain, in priority order.
     *
     * @return array<int, class-string<DataObject>>
     */
    private function classesForDomain(string $domain): array
    {
        return match ($domain) {
            Domain::PRODUCT, Domain::PRICE => [Product::class],
            Domain::VARIATION => [Variation::class],
            Domain::STOCK => [Variation::class, Product::class],
            default => [],
        };
    }

    /**
     * A key candidate: the mapped target field when present and non-empty, otherwise the external key.
     *
     * @param array<string, mixed> $targetFields
     */
    private function candidate(array $targetFields, string $field, string $externalKey): string
    {
        $mapped = isset($targetFields[$field]) && is_scalar($targetFields[$field])
            ? trim((string) $targetFields[$field])
            : '';

        return $mapped !== '' ? $mapped : trim($externalKey);
    }

    /**
     * First record of $class whose $field equals $value, or null. Guarded: returns null when the class has
     * no such database field (e.g. GTIN without product-identity installed), so the core never queries a
     * column that isn't there.
     *
     * @param class-string<DataObject> $class
     */
    private function findByField(string $class, string $field, string $value): ?DataObject
    {
        if (!DataObject::singleton($class)->hasDatabaseField($field)) {
            return null;
        }

        return $class::get()->filter($field, $value)->first();
    }
}
