<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\StockSyncService;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;

/**
 * Re-syncs product stock data after order lifecycle events that affect
 * inventory but do NOT trigger cataloginventory_stock_item_save_after
 * or MSI SourceItemsSave.
 *
 * Covers:
 * - checkout_submit_all_after  → stock decremented (legacy SQL / MSI reservation)
 * - order_cancel_after         → stock returned
 * - sales_order_creditmemo_save_after → refund stock return (MSI reservation)
 * - sales_order_shipment_save_after   → MSI source deduction
 *
 * Because ProductFormatter::getStockInfo() always reads the current state
 * (MSI salable qty or legacy stock item), the formatted data is accurate
 * regardless of which internal mechanism changed the stock.
 */
class OrderStockSyncObserver implements ObserverInterface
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

        $productIds = $this->extractProductIds($observer);

        if (!empty($productIds)) {
            $this->stockSyncService->deferSyncByProductIds($productIds);
        }
    }

    /**
     * Extract product IDs from whichever event dispatched this observer.
     *
     * @return int[]
     */
    private function extractProductIds(Observer $observer): array
    {
        $event = $observer->getEvent();

        // checkout_submit_all_after / order_cancel_after
        $order = $event->getData('order');
        if ($order instanceof Order) {
            return $this->getProductIdsFromOrder($order);
        }

        // sales_order_creditmemo_save_after
        $creditmemo = $event->getData('creditmemo');
        if ($creditmemo !== null) {
            $ids = [];
            foreach ($creditmemo->getAllItems() as $item) {
                $ids[] = (int) $item->getProductId();
            }
            return $ids;
        }

        // sales_order_shipment_save_after
        $shipment = $event->getData('shipment');
        if ($shipment !== null) {
            $ids = [];
            foreach ($shipment->getAllItems() as $item) {
                $ids[] = (int) $item->getProductId();
            }
            return $ids;
        }

        return [];
    }

    /**
     * @return int[]
     */
    private function getProductIdsFromOrder(Order $order): array
    {
        $ids = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $ids[] = (int) $item->getProductId();
            // For configurable items, also include the simple child
            $children = $item->getChildrenItems();
            if (!empty($children)) {
                foreach ($children as $child) {
                    $ids[] = (int) $child->getProductId();
                }
            }
        }
        return $ids;
    }
}
