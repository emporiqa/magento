<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\StockSyncService;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Observes cataloginventory_stock_item_save_after to emit a lightweight
 * `product.availability` event when legacy stock data (qty, in-stock status)
 * changes outside of a normal product save — e.g. direct API call, admin
 * inventory grid, CSV import, or credit-memo "return to stock".
 *
 * This sends only availability + quantity (not the full product), saving the
 * merchant's server the cost of rebuilding names/prices/categories/images.
 * If the same product is also being saved fully this request, the full path
 * takes precedence (see ProductSyncRegistry).
 */
class StockChangeObserver implements ObserverInterface
{
    public function __construct(
        private Config $config,
        private StockSyncService $stockSyncService,
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        $stockItem = $observer->getEvent()->getItem();
        if (!$stockItem || !$stockItem->getProductId()) {
            return;
        }

        // Only sync when stock-relevant fields actually changed.
        // This avoids a redundant sync when the stock item is re-saved as
        // part of a product save that ProductSaveObserver already handles.
        if (!$stockItem->dataHasChangedFor('qty')
            && !$stockItem->dataHasChangedFor('is_in_stock')
        ) {
            return;
        }

        $this->stockSyncService->syncAvailabilityByProductIds([(int) $stockItem->getProductId()]);
    }
}
