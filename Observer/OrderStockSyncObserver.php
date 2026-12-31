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
 * - sales_model_service_quote_submit_success → stock decremented (legacy SQL / MSI reservation)
 * - checkout_submit_all_after  → the same for the orders of multishipping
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
    private const QUEUED = 'emporiqa_stock_queued';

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

        // An order placed, one of several placed together, or one cancelled
        $ids = [];
        foreach ($event->getData('orders') ?: [$event->getData('order')] as $order) {
            if (!$order instanceof Order) {
                continue;
            }
            // Most orders come here twice when they are placed, on both events.
            if ($event->getName() === 'checkout_submit_all_after' && $order->getData(self::QUEUED)) {
                continue;
            }
            $order->setData(self::QUEUED, true);
            array_push($ids, ...$this->getProductIdsFromOrder($order));
        }
        if (!empty($ids)) {
            return $ids;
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
            $children = $item->getChildrenItems();
            if (!empty($children)) {
                // Configurable/bundle: only the ordered simple child variation
                // actually changed stock. Syncing the configurable PARENT here
                // would fan out to a parent availability event plus EVERY
                // sibling variation (via formatAvailabilityConfigurable), when
                // only the bought variant moved. Emporiqa derives a parent's
                // aggregate availability from its variations at read time, so
                // emitting just the changed variation is correct and minimal.
                foreach ($children as $child) {
                    $ids[] = (int) $child->getProductId();
                }
                continue;
            }
            $ids[] = (int) $item->getProductId();
        }
        return $ids;
    }
}
