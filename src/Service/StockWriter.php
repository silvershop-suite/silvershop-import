<?php

declare(strict_types=1);

namespace SilverShop\Import\Service;

use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;

/**
 * Guarded write to silvershop-suite/stock. Stock is always ERP-authoritative, so this overwrites the
 * level directly — but only when the stock module is installed; the engine imports products/prices
 * without it. Goes through the buyable's own {@code setStockLevel()} (added by the stock module's
 * extension), which owns the warehouse/ProductWarehouseStock details.
 */
class StockWriter
{
    use Injectable;

    private const STOCK_MODEL = 'SilverShop\\Stock\\Model\\ProductWarehouseStock';

    /**
     * Whether the stock module is present (so stock writes are possible at all).
     */
    public function available(): bool
    {
        return class_exists(self::STOCK_MODEL);
    }

    /**
     * Set a buyable's stock level. Returns false when stock can't be written (module absent, or the
     * buyable has no stock extension / no warehouse configured).
     */
    public function write(DataObject $buyable, int $quantity): bool
    {
        if (!$this->available() || !$buyable->hasMethod('setStockLevel')) {
            return false;
        }

        $buyable->setStockLevel($quantity);

        return true;
    }

    /**
     * Deactivate a buyable that has gone missing from the source: flip AllowPurchase off when the field
     * exists, otherwise zero its stock. Never deletes.
     */
    public function deactivate(DataObject $buyable): void
    {
        if ($buyable->hasDatabaseField('AllowPurchase')) {
            $buyable->AllowPurchase = false;
            $buyable->write();

            return;
        }

        $this->write($buyable, 0);
    }
}
