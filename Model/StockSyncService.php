<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Emporiqa\ChatAssistant\Model\Queue\StockSyncPublisher;
use Psr\Log\LoggerInterface;

/**
 * Shared service for re-syncing products after stock changes.
 *
 * Provides two modes:
 * - Immediate (syncByProductIds / syncBySkus): formats products in the
 *   current process and publishes webhook events. Use for admin/API flows
 *   where latency is acceptable.
 * - Deferred (deferSyncByProductIds): publishes only product IDs to the
 *   queue; the consumer does the heavy formatting. Use in customer-facing
 *   flows (checkout, order cancel) to avoid adding latency.
 */
class StockSyncService
{
    public function __construct(
        private Config $config,
        private ProductRepositoryInterface $productRepository,
        private ProductFormatter $productFormatter,
        private WebhookPublisher $webhookPublisher,
        private StockSyncPublisher $stockSyncPublisher,
        private Configurable $configurableType,
        private LoggerInterface $logger,
        private ProductSyncRegistry $syncRegistry,
        private CompositeParents $compositeParents,
    ) {}

    /**
     * Immediately emit lightweight `product.availability` events for one or
     * more products (and their configurable parents) after a stock-only
     * change. Does NOT rebuild the full product — only availability + qty.
     *
     * Mutual exclusivity: any product already queued for a full
     * product.updated this request (tracked in ProductSyncRegistry) is
     * skipped here, since the full event already carries current stock.
     *
     * @param int[] $productIds
     */
    public function syncAvailabilityByProductIds(array $productIds): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        $productIds = array_unique(array_map('intval', $productIds));
        if (empty($productIds)) {
            return;
        }

        $events = [];
        $synced = [];

        foreach ($productIds as $productId) {
            $this->collectAvailabilityForProduct($productId, $events, $synced);
        }

        if (!empty($events)) {
            $this->webhookPublisher->publish($events);
        }
        $this->deferCompositeParents($productIds);
    }

    /**
     * Resolve product SKUs to IDs and emit lightweight availability events.
     *
     * @param string[] $skus
     */
    public function syncAvailabilityBySkus(array $skus): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        $skus = array_unique(array_filter($skus));
        if (empty($skus)) {
            return;
        }

        $events = [];
        $synced = [];
        $productIds = [];

        foreach ($skus as $sku) {
            try {
                /** @var Product $product */
                $product = $this->productRepository->get($sku);
                $productIds[] = (int) $product->getId();
                $this->collectAvailabilityForProduct((int) $product->getId(), $events, $synced);
            } catch (\Throwable $e) {
                $this->logger->error('Emporiqa: Failed to resolve SKU for availability sync', [
                    'sku' => $sku,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (!empty($events)) {
            $this->webhookPublisher->publish($events);
        }
        $this->deferCompositeParents($productIds);
    }

    /**
     * Queue the bundle and grouped products the changed products belong to,
     * whose availability follows their children's stock. Deferred, not sent
     * here: Magento's stock indexer updates a parent's stock status after
     * the child's stock save that called us, so the queue consumer reads it
     * once it is current. A parent's own pass queues nothing further (a
     * bundle or grouped product is nobody's child), so this never loops.
     *
     * A product being saved in full is left out: once it is sent, its bundle
     * and grouped products follow in full too (MessageProcessor).
     *
     * @param int[] $productIds
     */
    private function deferCompositeParents(array $productIds): void
    {
        $changed = array_values(array_filter(
            $productIds,
            fn (int $id): bool => !$this->syncRegistry->isFullySynced($id)
        ));
        try {
            $parents = array_values(array_diff($this->compositeParents->ofChildren($changed), $productIds));
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to find bundle or grouped parents after a stock change', [
                'product_ids' => $productIds,
                'error' => $e->getMessage(),
            ]);
            return;
        }
        if (!empty($parents)) {
            $this->stockSyncPublisher->publish($parents);
        }
    }

    /**
     * Immediately re-sync one or more products (and their configurable
     * parents). Formats in the current process, then publishes all events
     * in a single batch. Suitable for admin/API/cron flows.
     *
     * @param int[] $productIds
     */
    public function syncByProductIds(array $productIds): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        $productIds = array_unique(array_map('intval', $productIds));
        if (empty($productIds)) {
            return;
        }

        $events = [];
        $synced = [];

        foreach ($productIds as $productId) {
            $this->collectEventsForProduct($productId, $events, $synced);
        }

        if (!empty($events)) {
            $this->webhookPublisher->publish($events);
        }
    }

    /**
     * Queue product IDs for deferred stock sync. The queue consumer will
     * load, format, and send the webhook — keeping the current request
     * lightweight. Use for customer-facing flows (checkout, order events).
     *
     * @param int[] $productIds
     */
    public function deferSyncByProductIds(array $productIds): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        $productIds = array_unique(array_map('intval', $productIds));
        if (empty($productIds)) {
            return;
        }

        $this->stockSyncPublisher->publish($productIds);
    }

    /**
     * Queue the product of a saved stock item. Read later, not here: Magento
     * updates the amount it sells from only after the stock item's save.
     *
     * @param int $productId
     * @return void
     */
    public function deferSyncAfterStockSave(int $productId): void
    {
        if (!$this->syncRegistry->isFullySynced($productId)) {
            $this->deferSyncByProductIds([$productId]);
        }
    }

    /**
     * Resolve product SKUs to IDs and sync immediately.
     *
     * @param string[] $skus
     */
    public function syncBySkus(array $skus): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        $skus = array_unique(array_filter($skus));
        if (empty($skus)) {
            return;
        }

        $events = [];
        $synced = [];

        foreach ($skus as $sku) {
            try {
                /** @var Product $product */
                $product = $this->productRepository->get($sku);
                $this->collectEventsForProduct((int) $product->getId(), $events, $synced);
            } catch (\Throwable $e) {
                $this->logger->error('Emporiqa: Failed to resolve SKU for stock sync', [
                    'sku' => $sku,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (!empty($events)) {
            $this->webhookPublisher->publish($events);
        }
    }

    /**
     * Format a product and its configurable parent(s), appending events to
     * the collector array. Tracks already-synced IDs to avoid duplicates.
     *
     * @param array<int, array> &$events Collector for webhook events
     * @param array<int, true> &$synced Set of already-processed product IDs
     */
    private function collectEventsForProduct(int $productId, array &$events, array &$synced): void
    {
        if (isset($synced[$productId])) {
            return;
        }

        try {
            /** @var Product $product */
            $product = $this->productRepository->getById($productId);

            if ((int) $product->getStatus() === Status::STATUS_DISABLED) {
                return;
            }

            $formatted = $this->productFormatter->format($product, false);
            array_push($events, ...$formatted);
            $synced[$productId] = true;

            // If this is a child of a configurable, re-sync the parent too
            // (parent availability is derived from children)
            $parentIds = $this->configurableType->getParentIdsByChild($productId);
            foreach ($parentIds as $parentId) {
                $parentId = (int) $parentId;
                if (isset($synced[$parentId])) {
                    continue;
                }
                try {
                    /** @var Product $parent */
                    $parent = $this->productRepository->getById($parentId);
                    if ((int) $parent->getStatus() === Status::STATUS_ENABLED) {
                        $parentEvents = $this->productFormatter->format($parent, false);
                        array_push($events, ...$parentEvents);
                        $synced[$parentId] = true;
                    }
                } catch (\Throwable $e) {
                    $this->logger->error('Emporiqa: Failed to sync configurable parent after stock change', [
                        'parent_id' => $parentId,
                        'child_id' => $productId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to sync product after stock change', [
                'product_id' => $productId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Collect lightweight `product.availability` events for a product and its
     * configurable parent(s). Honours both the local de-dup set and the
     * per-request ProductSyncRegistry (skips anything already queued for a
     * full product event this run).
     *
     * @param array<int, array> &$events Collector for webhook events
     * @param array<int, true> &$synced Set of already-processed product IDs
     */
    private function collectAvailabilityForProduct(int $productId, array &$events, array &$synced): void
    {
        if (isset($synced[$productId]) || $this->syncRegistry->isFullySynced($productId)) {
            return;
        }

        try {
            /** @var Product $product */
            $product = $this->productRepository->getById($productId);

            if ((int) $product->getStatus() === Status::STATUS_DISABLED) {
                return;
            }

            $formatted = $this->productFormatter->formatAvailability($product);
            if (!empty($formatted)) {
                array_push($events, ...$formatted);
            }
            $synced[$productId] = true;

            // No configurable-parent re-emit here: Emporiqa derives a parent's
            // aggregate availability/stock on-demand from its child variations
            // at read time, so refreshing the parent's stored aggregate on a
            // stock tick updates a field nothing reads. The child's own
            // availability event above is sufficient. (Full content changes
            // still re-emit the parent via collectEventsForProduct, which
            // refreshes parent fields that ARE read, e.g. the price range.)
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to sync product availability after stock change', [
                'product_id' => $productId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
