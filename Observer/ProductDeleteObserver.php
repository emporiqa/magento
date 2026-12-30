<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class ProductDeleteObserver implements ObserverInterface
{
    public function __construct(
        private Config $config,
        private ProductFormatter $productFormatter,
        private WebhookPublisher $webhookPublisher,
        private LoggerInterface $logger,
        private Configurable $configurableType,
        private SyncPublisher $syncPublisher,
        private RunTracker $runTracker,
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
            $events = $this->productFormatter->formatForDeletion($product);
            if (!empty($events)) {
                $this->webhookPublisher->publish($events);
            }
            $this->resyncParentsAfterDelete($product);
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to process product delete', [
                'product_id' => $product->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Sync a deleted variation's configurable products again: their price range and stock come from the variations.
     *
     * The parents are known only before the delete, and their data is right
     * only after its commit. A parent whose change still waits in the queue is
     * not queued again: deleting many variations at once sends the family once.
     *
     * @param Product $product
     * @return void
     */
    private function resyncParentsAfterDelete(Product $product): void
    {
        $parentIds = array_map('intval', $this->configurableType->getParentIdsByChild((int) $product->getId()));
        if (empty($parentIds)) {
            return;
        }

        $product->getResource()->addCommitCallback(function () use ($parentIds): void {
            try {
                $this->syncPublisher->publishLive(
                    SyncMessage::ENTITY_PRODUCTS,
                    array_diff($parentIds, $this->runTracker->findWaitingLiveProductIds($parentIds))
                );
            } catch (\Throwable $e) {
                $this->logger->error('Emporiqa: failed to queue the parents of a deleted variation', [
                    'parent_ids' => $parentIds,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
