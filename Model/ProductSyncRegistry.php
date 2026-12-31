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
 * in the same request sees the same set. The marks go with the commit of the
 * save they belong to: Magento's asynchronous REST consumer handles thousands
 * of saves in one process, and a later stock change must be sent. A save that
 * fails never commits, so a mark also ends by itself.
 */
class ProductSyncRegistry
{
    private const MARK_SECONDS = 60;

    /** @var array<int, int> Product ID => time of its mark */
    private array $fullySynced = [];

    /** @var array<int, int[]> Configurable product ID => child IDs before its save */
    private array $childIdsBeforeSave = [];

    /**
     * Mark a product ID as already queued for a full product event.
     */
    public function markFullySynced(int $productId): void
    {
        if ($productId > 0) {
            $this->fullySynced[$productId] = time();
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
     * Forget every mark: the products are saved, a stock change from now on is a new one.
     */
    public function clearFullySynced(): void
    {
        $this->fullySynced = [];
    }

    /**
     * @param int[] $childIds
     */
    public function setChildIdsBeforeSave(int $productId, array $childIds): void
    {
        $this->childIdsBeforeSave[$productId] = array_map('intval', $childIds);
    }

    /**
     * @return int[]
     */
    public function takeChildIdsBeforeSave(int $productId): array
    {
        $childIds = $this->childIdsBeforeSave[$productId] ?? [];
        unset($this->childIdsBeforeSave[$productId]);

        return $childIds;
    }

    /**
     * True if a full product event was already queued for this ID this run.
     */
    public function isFullySynced(int $productId): bool
    {
        return time() - ($this->fullySynced[$productId] ?? 0) <= self::MARK_SECONDS;
    }
}
