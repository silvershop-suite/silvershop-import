<?php

declare(strict_types=1);

namespace SilverShop\Import\Model;

use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DataObject;

/**
 * One external-field → silvershop-target mapping row, owned by an {@link ImportProfile}. Carries the
 * transform to apply, the per-field validation rule set, and the per-field ownership override (the
 * finest layer of the source-of-truth resolution). Enum value lists are kept in step with the
 * {@link \SilverShop\Import\Support\Domain} / {@link \SilverShop\Import\Support\Ownership} classes.
 *
 * @property string $SourceField
 * @property string $TargetField
 * @property string $Domain
 * @property string $Transform
 * @property string $Ownership
 * @property string $ValidationRules
 * @property int    $Sort
 * @property int    $ProfileID
 * @method   ImportProfile Profile()
 */
class FieldMapping extends DataObject
{
    private static string $table_name = 'SilverShop_ImportFieldMapping';

    private static array $db = [
        // Keep in step with Support\Domain::enumValues().
        'Domain' => "Enum('Product,Variation,Stock,Price,Category','Product')",
        'SourceField' => 'Varchar(255)',
        'TargetField' => 'Varchar(255)',
        'Transform' => "Enum('none,trim,number,integer,boolean,date,uppercase,lowercase','none')",
        // Keep in step with Support\Ownership::enumValuesWithInherit().
        'Ownership' => "Enum('inherit,erp-authoritative,import-once,cms-owns','inherit')",
        // CSV of rules, e.g. "required,numeric" or "required,in-set:S|M|L". See Service\FieldValidator.
        'ValidationRules' => 'Varchar(255)',
        'Sort' => 'Int',
    ];

    private static array $has_one = [
        'Profile' => ImportProfile::class,
    ];

    private static string $default_sort = 'Sort';

    private static array $summary_fields = [
        'Domain' => 'Domain',
        'SourceField' => 'Source field',
        'TargetField' => 'Target field',
        'Transform' => 'Transform',
        'Ownership' => 'Ownership',
    ];

    /**
     * The validation rule tokens for this mapping (trimmed, lower-cased, empties dropped).
     *
     * @return array<int, string>
     */
    public function rulesList(): array
    {
        $rules = array_map('trim', explode(',', (string) $this->ValidationRules));

        return array_values(array_filter($rules, static fn (string $r): bool => $r !== ''));
    }

    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();

        $fields->dataFieldByName('SourceField')
            ?->setDescription('The column / field name as it appears in the source (e.g. an Excel header).');
        $fields->dataFieldByName('TargetField')
            ?->setDescription('The silvershop field to write, e.g. Title, InternalItemID, BasePrice, GTIN, Quantity.');
        $fields->dataFieldByName('ValidationRules')
            ?->setDescription('Comma-separated: required, numeric, integer, boolean, date, gtin, in-set:A|B|C.');
        $fields->dataFieldByName('Ownership')
            ?->setDescription('inherit = use the profile preset / project default / fallback.');

        return $fields;
    }
}
