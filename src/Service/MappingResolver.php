<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverShop\Import\Model\FieldMapping;
use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Source\SourceRecord;
use SilverStripe\Core\Injector\Injectable;

/**
 * Applies a profile's {@link FieldMapping} rows for a record's domain to a {@link SourceRecord}: reads each
 * source field, applies its transform, runs its validation rules, and resolves its ownership — producing a
 * {@link ResolvedRecord} the apply phase consumes. The connector produces source-native records; THIS is
 * where they become silvershop target fields.
 */
class MappingResolver
{
    use Injectable;

    private readonly OwnershipResolver $ownership;

    public function __construct(?OwnershipResolver $ownership = null)
    {
        $this->ownership = $ownership ?? OwnershipResolver::create();
    }

    public function resolve(ImportProfile $profile, SourceRecord $record): ResolvedRecord
    {
        $target = [];
        $ownershipByField = [];
        $errors = [];

        foreach ($profile->fieldMappingsForDomain($record->domain) as $mapping) {
            /** @var FieldMapping $mapping */
            $rawValue = $record->get($mapping->SourceField);
            $value = self::applyTransform((string) $mapping->Transform, $rawValue);

            foreach (FieldValidator::validate($mapping->rulesList(), $value) as $message) {
                $errors[] = [
                    'field' => (string) $mapping->TargetField,
                    'source' => (string) $mapping->SourceField,
                    'message' => $message,
                ];
            }

            $target[(string) $mapping->TargetField] = $value;
            $ownershipByField[(string) $mapping->TargetField] =
                $this->ownership->resolve($profile, (string) $mapping->TargetField, (string) $mapping->Ownership);
        }

        return new ResolvedRecord($record->externalKey, $record->domain, $target, $ownershipByField, $errors);
    }

    /**
     * Apply a single field transform. Unknown transforms (and null values) pass through unchanged.
     */
    public static function applyTransform(string $transform, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (!is_scalar($value)) {
            return $value;
        }
        $string = (string) $value;

        return match ($transform) {
            'trim' => trim($string),
            'number' => is_numeric(trim($string)) ? (float) trim($string) : $string,
            'integer' => is_numeric(trim($string)) ? (int) trim($string) : $string,
            'boolean' => self::toBool($string),
            'uppercase' => mb_strtoupper(trim($string)),
            'lowercase' => mb_strtolower(trim($string)),
            'date' => self::toDate($string),
            default => $string,
        };
    }

    private static function toBool(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'y'], true);
    }

    /**
     * Normalise a date-ish string to Y-m-d H:i:s; returns the original string when unparseable (the
     * {@code date} validation rule, if set, flags it).
     */
    private static function toDate(string $value): string
    {
        $ts = strtotime(trim($value));

        return $ts === false ? $value : date('Y-m-d H:i:s', $ts);
    }
}
