<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Plugin;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\StockSyncService;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\CatalogInventory\Model\Indexer\Stock;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status;
use Magento\CatalogInventory\Model\Stock as StockModel;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;

/**
 * Sends the stock again of products the stock index has just put in or out of
 * stock. With indexers on "Update by Schedule" a new product, or on some
 * Magento versions one that is back in stock, reads as out of stock until the
 * index cron has run, and its own message can be sent before that.
 *
 * Magento calls execute() only for scheduled updates: "Update on Save" and a
 * full reindex use other methods and queue nothing here.
 */
class StockIndexPlugin
{
    public function __construct(
        private Status $stockStatus,
        private CompositeParents $compositeParents,
        private StockSyncService $stockSyncService,
        private Config $config,
        private Configurable $configurableType,
        private SyncPublisher $syncPublisher,
        private RunTracker $runTracker,
    ) {}

    /**
     * @param Stock $subject
     * @param callable $proceed
     * @param int[] $ids
     * @return void
     */
    public function aroundExecute(Stock $subject, callable $proceed, $ids): void
    {
        // Magento updates the bundle and grouped products of these IDs too.
        $changing = array_values((array) $ids);
        $all = [...$changing, ...$this->compositeParents->ofChildren($changing)];
        $before = $this->getStatuses($all);
        $proceed($ids);

        $after = $this->getStatuses($all);
        foreach (array_chunk(array_keys(array_diff_assoc($after, $before)), 100) as $chunk) {
            $this->stockSyncService->deferSyncByProductIds($chunk);
        }

        $new = array_diff_key($after, $before);
        $this->queueConfigurablesOf(array_keys($new, StockModel::STOCK_IN_STOCK));
    }

    /**
     * Queue the configurable products of variations that are new in the index
     * and on sale. Sent before that, they had no variation on sale to take a
     * price from, and a stock message carries no price. One that still waits
     * in the queue is read after this anyway.
     *
     * @param int[] $ids
     * @return void
     */
    private function queueConfigurablesOf(array $ids): void
    {
        if (empty($ids) || !$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        try {
            $parents = array_unique($this->configurableType->getParentIdsByChild($ids));
            foreach (array_chunk($parents, 100) as $chunk) {
                $this->syncPublisher->publishLive(
                    SyncMessage::ENTITY_PRODUCTS,
                    array_diff($chunk, $this->runTracker->findWaitingLiveProductIds($chunk))
                );
            }
        } catch (\Throwable $e) {
            // Magento's index is done: it must not fail for a message of ours.
            return;
        }
    }

    /**
     * @param int[] $ids
     * @return array<int, string> Product ID => stock status, without the products that have none yet
     */
    private function getStatuses(array $ids): array
    {
        try {
            return $this->stockStatus->getProductsStockStatuses($ids, 0);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
