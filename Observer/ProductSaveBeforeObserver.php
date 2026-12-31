<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductSyncRegistry;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Marks a product as "fully synced this request" BEFORE the product save
 * transaction runs.
 *
 * Magento saves the product's stock item *inside* the product save
 * transaction, so `cataloginventory_stock_item_save_after` (and MSI source
 * item saves) fire BEFORE `catalog_product_save_after`. If we only marked the
 * registry in ProductSaveObserver (save_after), the lightweight stock path
 * would already have emitted a redundant `product.availability` event by then.
 *
 * By marking on `catalog_product_save_before`, the registry is populated
 * first, so StockChangeObserver / SourceItemsSavePlugin see the product as
 * already-handled and skip it. The full product.updated event (from
 * ProductSaveObserver) is the single source of truth for this save.
 */
class ProductSaveBeforeObserver implements ObserverInterface
{
    public function __construct(
        private Config $config,
        private ProductSyncRegistry $syncRegistry,
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        /** @var Product|null $product */
        $product = $observer->getEvent()->getProduct();
        if (!$product || !$product->getId()) {
            return;
        }

        $this->syncRegistry->markFullySynced((int) $product->getId());

        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            return;
        }

        try {
            $children = $product->getTypeInstance()->getUsedProducts($product);
            foreach ($children as $child) {
                $this->syncRegistry->markFullySynced((int) $child->getId());
            }
            $this->syncRegistry->setChildIdsBeforeSave(
                (int) $product->getId(),
                $product->getTypeInstance()->getChildrenIds((int) $product->getId())[0] ?? []
            );
        } catch (\Throwable $e) {
            // Best-effort: parent is still marked.
        }
    }
}
