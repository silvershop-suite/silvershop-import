<?php

declare(strict_types=1);

namespace SilverShop\Import\Admin;

use SilverShop\Import\Model\ImportProfile;
use SilverShop\Import\Model\ImportRun;
use SilverShop\Import\Model\ImportStagingRecord;
use SilverStripe\Admin\ModelAdmin;

/**
 * CMS section for the import engine: edit {@link ImportProfile}s (and their field mappings), and review the
 * immutable {@link ImportRun} log and {@link ImportStagingRecord} rows read-only (runs/staging are
 * engine-written; their canCreate/canEdit/canDelete are false). Running happens via the
 * {@code SilverShop-Import-Run} task or the recurring job.
 */
class ImportAdmin extends ModelAdmin
{
    private static string $url_segment = 'shop-import';

    private static string $menu_title = 'Imports';

    private static string $menu_icon_class = 'font-icon-sync';

    private static array $managed_models = [
        ImportProfile::class,
        ImportRun::class,
        ImportStagingRecord::class,
    ];
}
