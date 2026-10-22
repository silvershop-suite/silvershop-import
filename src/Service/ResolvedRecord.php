<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

/**
 * The output of {@link MappingResolver::resolve()} for one {@link \SilverShop\Import\Source\SourceRecord}:
 * the mapped + transformed target fields, the resolved per-field ownership, and any structured validation
 * errors. An immutable value object the apply phase consumes.
 */
final class ResolvedRecord
{
    /**
     * @param string                                             $externalKey the source's stable key
     * @param string                                             $domain      the record domain
     * @param array<string, mixed>                               $fields      target field => transformed value
     * @param array<string, string>                              $ownership   target field => resolved Ownership value
     * @param array<int, array{field: string, source: string, message: string}> $errors structured validation errors
     */
    public function __construct(
        public readonly string $externalKey,
        public readonly string $domain,
        public readonly array $fields,
        public readonly array $ownership,
        public readonly array $errors = [],
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * A one-line, human-readable summary of the validation errors (for the run line / result workbook).
     */
    public function errorSummary(): string
    {
        return implode('; ', array_map(
            static fn (array $e): string => sprintf('%s %s', $e['field'], $e['message']),
            $this->errors
        ));
    }
}
