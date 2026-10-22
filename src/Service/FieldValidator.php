<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

/**
 * Declarable per-field validation (Akeneo's *processor* validation). A {@link \SilverShop\Import\Model\FieldMapping}
 * carries a CSV rule set; this turns it into structured per-field error messages that feed the dry-run
 * report and the Excel result-workbook — so a failure says "row 42, GTIN: not a valid checksum", not just
 * "failed".
 *
 * Supported rules: {@code required}, {@code numeric}, {@code integer}, {@code boolean}, {@code date},
 * {@code gtin}, {@code in-set:A|B|C}.
 */
final class FieldValidator
{
    private const GTIN_VALIDATOR = 'SilverShop\\ProductIdentity\\GtinValidator';

    /**
     * Validate one value against a rule list. An empty value only fails {@code required}; the other rules
     * check format when a value is present.
     *
     * @param array<int, string> $rules
     * @return array<int, string> human-readable error fragments (empty = valid)
     */
    public static function validate(array $rules, mixed $value): array
    {
        $errors = [];
        $str = is_scalar($value) ? trim((string) $value) : '';

        foreach ($rules as $rule) {
            [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
            $name = strtolower(trim((string) $name));

            $error = match ($name) {
                'required' => $str === '' ? 'is required' : null,
                'numeric' => ($str !== '' && !is_numeric($str)) ? 'must be numeric' : null,
                'integer' => ($str !== '' && preg_match('/^-?\d+$/', $str) !== 1) ? 'must be a whole number' : null,
                'boolean' => ($str !== '' && !self::looksBoolean($str)) ? 'must be true/false (0/1, yes/no)' : null,
                'date' => ($str !== '' && strtotime($str) === false) ? 'must be a date' : null,
                'gtin' => ($str !== '' && !self::gtinValid($str)) ? 'is not a valid GTIN/EAN' : null,
                'in-set' => self::inSetError($str, (string) $arg),
                default => null,
            };

            if ($error !== null) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    private static function looksBoolean(string $value): bool
    {
        return in_array(strtolower($value), ['0', '1', 'true', 'false', 'yes', 'no', 'y', 'n'], true);
    }

    private static function inSetError(string $value, string $arg): ?string
    {
        if ($value === '') {
            return null;
        }
        $allowed = array_filter(array_map('trim', explode('|', $arg)), static fn (string $a): bool => $a !== '');
        if ($allowed === [] || in_array($value, $allowed, true)) {
            return null;
        }

        return 'must be one of: ' . implode(', ', $allowed);
    }

    /**
     * Validate a GTIN/EAN through silvershop-suite/product-identity when installed, else a length/digits
     * fallback (8/12/13/14 digits).
     */
    private static function gtinValid(string $code): bool
    {
        $validatorClass = self::GTIN_VALIDATOR;
        if (class_exists($validatorClass)) {
            $validator = [$validatorClass, 'isValid'];
            if (is_callable($validator)) {
                return (bool) $validator($code);
            }
        }

        $digits = (string) preg_replace('/\D/', '', $code);

        return in_array(strlen($digits), [8, 12, 13, 14], true);
    }
}
