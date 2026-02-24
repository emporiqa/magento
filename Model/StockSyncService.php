<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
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
    ) {}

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
}
