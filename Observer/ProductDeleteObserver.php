<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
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
        // Wired in di.xml; without it a deleted part does not re-send its bundle or grouped product.
        private ?CompositeParents $compositeParents = null,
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
            $staying = $this->variationsStayingInTheChat($product);
            // Their own message replaces these deletes: from another queue,
            // a delete could arrive after the update.
            $replaced = array_map(static fn (int $id): string => 'variation-' . $id, $staying);
            $events = array_values(array_filter(
                $this->productFormatter->formatForDeletion($product),
                static fn (array $event): bool => !in_array($event['data']['identification_number'], $replaced, true)
            ));
            if (!empty($events)) {
                $this->webhookPublisher->publish($events);
            }
            if (!empty($staying)) {
                $product->getResource()->addCommitCallback(function () use ($staying): void {
                    $this->syncPublisher->publishLive(SyncMessage::ENTITY_PRODUCTS, $staying, false, true);
                });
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
     * The variations of a deleted configurable product that the shop still
     * shows: on their own page, or under another configurable product.
     *
     * @param Product $product
     * @return int[]
     */
    private function variationsStayingInTheChat(Product $product): array
    {
        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            return [];
        }

        try {
            $id = (int) $product->getId();
            $hasOtherParent = fn (int|array $childIds): bool => !empty(array_diff(
                array_map('intval', $this->configurableType->getParentIdsByChild($childIds)),
                [$id]
            ));
            $visibility = [];
            foreach ($this->configurableType->getUsedProducts($product) as $child) {
                $visibility[(int) $child->getId()] = (int) $child->getVisibility();
            }
            $ids = array_keys($visibility);
            $isShared = !empty($ids) && $hasOtherParent($ids);

            return array_values(array_filter(
                $ids,
                static fn (int $childId): bool => $visibility[$childId] !== Visibility::VISIBILITY_NOT_VISIBLE
                    || ($isShared && $hasOtherParent($childId))
            ));
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: failed to read the variations of a deleted configurable product', [
                'product_id' => $product->getId(),
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Sync the configurable, bundle and grouped products a deleted product was
     * part of again: their price and stock come from their parts.
     *
     * The parents are known only before the delete, and their data is right
     * only after its commit. A parent whose change still waits in the queue is
     * not queued again: deleting many parts at once sends each of them once.
     *
     * @param Product $product
     * @return void
     */
    private function resyncParentsAfterDelete(Product $product): void
    {
        $productId = (int) $product->getId();
        $parentIds = [
            ...array_map('intval', $this->configurableType->getParentIdsByChild($productId)),
            ...$this->compositeParents?->ofChildren([$productId]) ?? [],
        ];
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
                $this->logger->error('Emporiqa: failed to queue the parents of a deleted product', [
                    'parent_ids' => $parentIds,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
