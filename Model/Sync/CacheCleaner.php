<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Framework\ObjectManagerInterface;

/**
 * Clears Magento's in-process product and stock caches before a queue
 * consumer formats a message.
 *
 * A consumer process lives for many messages. Without this, a product saved
 * twice in that time would be formatted from the copy cached the first time,
 * and the second change would reach Emporiqa as stale data.
 */
class CacheCleaner
{
    /** MSI caches that exist only when the Inventory modules are installed. */
    private const OPTIONAL_CACHES = [
        'Magento\InventoryIndexer\Model\GetStockItemData\CacheStorage',
        'Magento\InventoryConfiguration\Model\LegacyStockItem\CacheStorage',
    ];

    public function __construct(
        private ProductRepositoryInterface $productRepository,
        private StockRegistryStorage $stockRegistryStorage,
        private ObjectManagerInterface $objectManager,
    ) {}

    public function clean(): void
    {
        if (method_exists($this->productRepository, 'cleanCache')) {
            $this->productRepository->cleanCache();
        }

        $this->stockRegistryStorage->clean();

        foreach (self::OPTIONAL_CACHES as $class) {
            if (!class_exists($class)) {
                continue;
            }
            $cache = $this->objectManager->get($class);
            if (method_exists($cache, '_resetState')) {
                $cache->_resetState();
            }
        }
    }
}
