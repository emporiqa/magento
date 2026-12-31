<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Plugin;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Catalog\Model\Product\Action;

/**
 * Queues the products of a mass action (Change status, Update attributes, websites).
 *
 * Magento writes these directly to the database, without a product save event.
 */
class ProductActionPlugin
{
    public function __construct(
        private Config $config,
        private SyncPublisher $syncPublisher,
    ) {}

    /**
     * @param Action $subject
     * @param Action $result
     * @param int[] $productIds
     * @return Action
     */
    public function afterUpdateAttributes(Action $subject, $result, $productIds)
    {
        $this->queue($productIds);

        return $result;
    }

    /**
     * @param Action $subject
     * @param void $result
     * @param int[] $productIds
     * @return void
     */
    public function afterUpdateWebsites(Action $subject, $result, $productIds): void
    {
        $this->queue($productIds);
    }

    /**
     * @param int[] $productIds
     * @return void
     */
    private function queue($productIds): void
    {
        if ($this->config->isEnabled() && $this->config->isSyncProductsEnabled()) {
            $this->syncPublisher->publishLive(SyncMessage::ENTITY_PRODUCTS, (array) $productIds);
        }
    }
}
