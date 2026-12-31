<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Framework\ObjectManagerInterface;

/**
 * Clears Magento's in-process product, stock and price caches before a queue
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

    /**
     * Price caches Magento has no reset for in every supported version: class => property.
     * They keep a catalog rule price (or that there is none), a configurable
     * product's variations and the tax rates of the first time they were read.
     */
    private const PRIVATE_CACHES = [
        'Magento\CatalogRule\Observer\RulePricesStorage' => 'rulePrices',
        'Magento\ConfigurableProduct\Pricing\Price\LowestPriceOptionsProvider' => 'linkedProductMap',
        'Magento\Tax\Model\Calculation' => '_rateCache',
        'Magento\Tax\Model\ResourceModel\Calculation' => '_ratesCache',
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

        foreach (self::PRIVATE_CACHES as $class => $property) {
            if (!property_exists($class, $property)) {
                continue;
            }
            $cache = $this->objectManager->get($class);
            if ($cache instanceof $class) {
                (new \ReflectionProperty($class, $property))->setValue($cache, []);
            }
        }
    }
}
