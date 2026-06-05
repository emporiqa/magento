<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

/**
 * Per-request registry of product IDs that have already been queued for a
 * FULL product event (product.created / product.updated / product.deleted)
 * in the current request/process.
 *
 * Used to enforce mutual exclusivity between the full-product path
 * (ProductSaveObserver) and the lightweight stock path
 * (StockChangeObserver / SourceItemsSavePlugin / OrderStockSyncObserver):
 * if a product is already going out with full content this run, we must NOT
 * also emit a redundant product.availability event for it. The full event
 * already carries the current stock_quantities + availability_statuses.
 *
 * This is a shared singleton (Magento DI default) so every observer/plugin
 * in the same request sees the same set. State naturally resets between
 * requests because the object instance is rebuilt.
 */
class ProductSyncRegistry
{
    /** @var array<int, true> */
    private array $fullySynced = [];

    /**
     * Mark a product ID as already queued for a full product event.
     */
    public function markFullySynced(int $productId): void
    {
        if ($productId > 0) {
            $this->fullySynced[$productId] = true;
        }
    }

    /**
     * @param int[] $productIds
     */
    public function markManyFullySynced(array $productIds): void
    {
        foreach ($productIds as $id) {
            $this->markFullySynced((int) $id);
        }
    }

    /**
     * True if a full product event was already queued for this ID this run.
     */
    public function isFullySynced(int $productId): bool
    {
        return isset($this->fullySynced[$productId]);
    }
}
