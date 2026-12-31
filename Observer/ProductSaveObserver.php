<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductSyncRegistry;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Queues a saved product's ID for a live update. The queue consumer loads,
 * formats and sends it (or sends a delete when the product is disabled), so
 * saves and bulk imports don't pay the formatting cost.
 */
class ProductSaveObserver implements ObserverInterface
{
    public function __construct(
        private Config $config,
        private SyncPublisher $syncPublisher,
        private LoggerInterface $logger,
        private ProductSyncRegistry $syncRegistry,
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        /** @var Product $product */
        $product = $observer->getEvent()->getProduct();
        if (!$product || !$product->getId()) {
            return;
        }

        try {
            // Mark this product (and configurable children) as fully synced
            // this request so the lightweight stock path
            // (StockChangeObserver / SourceItemsSavePlugin), which fires when
            // the product save re-saves the stock item, does NOT also emit a
            // redundant product.availability event. The full event built by
            // the consumer already carries current availability + stock.
            $this->markFullySynced($product);
            $product->getResource()->addCommitCallback(fn () => $this->syncRegistry->clearFullySynced());

            // Before the product itself: while that still waits, their message
            // doesn't send the whole family once more.
            $this->queueMovedVariations($product);
            $this->syncPublisher->publishLive(
                SyncMessage::ENTITY_PRODUCTS,
                [(int) $product->getId()],
                (bool) $product->isObjectNew()
            );
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to process product save', [
                'product_id' => $product->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Queue the variations this save took off a configurable product or added
     * to it. Magento changes only the link, it neither saves nor deletes them.
     *
     * @param Product $product
     * @return void
     */
    private function queueMovedVariations(Product $product): void
    {
        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            return;
        }

        $id = (int) $product->getId();
        $before = $this->syncRegistry->takeChildIdsBeforeSave($id);
        $after = $product->getTypeInstance()->getChildrenIds($id)[0] ?? [];
        $this->syncPublisher->publishLive(
            SyncMessage::ENTITY_PRODUCTS,
            [...array_diff($before, $after), ...array_diff($after, $before)],
            false,
            true
        );
    }

    /**
     * Record the saved product — and, for configurables, its child variation
     * IDs — in the per-request registry so the lightweight stock path skips
     * them this request.
     */
    private function markFullySynced(Product $product): void
    {
        $this->syncRegistry->markFullySynced((int) $product->getId());

        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            return;
        }

        try {
            $children = $product->getTypeInstance()->getUsedProducts($product);
            foreach ($children as $child) {
                $this->syncRegistry->markFullySynced((int) $child->getId());
            }
        } catch (\Throwable $e) {
            // Best-effort: if children can't be loaded, the parent is still
            // marked, which covers the common case.
        }
    }
}
