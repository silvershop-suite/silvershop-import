<?php

declare(strict_types=1);

namespace SilverShop\Import\Source;

/**
 * One immutable record yielded by a connector's {@link ImportSource::fetch()} — the connector's job ends
 * at producing these. It carries the source's OWN field names/values (pre-mapping); the core
 * ({@link \SilverShop\Import\Service\MappingResolver}) owns mapping those onto silvershop targets, keying,
 * validation and upsert. Keeping it a plain value object (not a DataObject) means a large feed can be
 * streamed through a generator without buffering the whole set.
 */
final class SourceRecord
{
    /**
     * @param string               $externalKey     the source's stable id for this record (SKU / EAN / VART)
     * @param string               $domain          one of {@link \SilverShop\Import\Support\Domain}
     * @param array<string, mixed> $fields          source-native field name => value (e.g. an Excel column header)
     * @param string|null          $sourceTimestamp the source's change timestamp, for the delta cursor (nullable)
     * @param mixed                $raw             the untouched source payload, kept for the audit trail
     */
    public function __construct(
        public readonly string $externalKey,
        public readonly string $domain,
        public readonly array $fields,
        public readonly ?string $sourceTimestamp = null,
        public readonly mixed $raw = null,
    ) {
    }

    /**
     * One source-native field value, or $default when absent.
     */
    public function get(string $field, mixed $default = null): mixed
    {
        return $this->fields[$field] ?? $default;
    }
}
