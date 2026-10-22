<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Support\Ownership;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Resolves the source-of-truth for a target field in layers, most-specific wins:
 *
 *   per-FieldMapping (CMS)  →  ImportProfile ownership preset  →  project YAML default  →  shipped fallback
 *
 * Ownership of catalogue fields (Title, BasePrice, Content, …) differs per project, so there is no single
 * hardcoded default. The shipped fallback is do-no-harm — {@link Ownership::IMPORT_ONCE} (seed on create,
 * never overwrite a human's web edit). Stock is NOT governed here: it is always ERP-authoritative (the
 * point of a sync) and the engine overwrites it directly.
 */
class OwnershipResolver
{
    use Configurable;
    use Injectable;

    /**
     * The shipped fallback when no layer specifies a field. Overridable in YAML.
     */
    private static string $fallback = Ownership::IMPORT_ONCE;

    /**
     * Project-wide default ownership: target field => Ownership value. The developer's one knob.
     *
     * @var array<string, string>
     */
    private static array $default_ownership = [];

    public const PRESET_PROJECT_DEFAULT = 'project-default';
    public const PRESET_POS_PRICE = 'pos-price';
    public const PRESET_STOCK_ONLY = 'stock-only';
    public const PRESET_FULL_ERP = 'full-erp';

    /**
     * Resolve the ownership for one target field under a profile, given the FieldMapping's own setting.
     */
    public function resolve(ImportProfile $profile, string $targetField, string $mappingOwnership): string
    {
        // 1. Per-field CMS override (anything other than the inherit sentinel wins outright).
        if ($mappingOwnership !== '' && $mappingOwnership !== Ownership::INHERIT) {
            return $mappingOwnership;
        }

        // 2. The profile's ownership preset.
        $preset = (string) $profile->OwnershipPreset;
        if ($preset === self::PRESET_FULL_ERP) {
            return Ownership::ERP_AUTHORITATIVE;
        }
        $presetMap = $this->presetMap($preset);
        if (isset($presetMap[$targetField])) {
            return $presetMap[$targetField];
        }

        // 3. The project-wide YAML default.
        $projectDefault = (array) static::config()->get('default_ownership');
        if (isset($projectDefault[$targetField]) && is_string($projectDefault[$targetField])) {
            return $projectDefault[$targetField];
        }

        // 4. The shipped do-no-harm fallback.
        $fallback = (string) static::config()->get('fallback');

        return $fallback !== '' ? $fallback : Ownership::IMPORT_ONCE;
    }

    /**
     * The built-in preset field maps. {@code full-erp} is handled as a wildcard in {@see self::resolve()};
     * {@code project-default} and {@code stock-only} carry no catalogue-field opinions (everything falls
     * through to the project default / fallback), while {@code pos-price} makes the ERP own price.
     *
     * @return array<string, string>
     */
    public function presetMap(string $preset): array
    {
        return match ($preset) {
            self::PRESET_POS_PRICE => ['BasePrice' => Ownership::ERP_AUTHORITATIVE],
            default => [],
        };
    }
}
