<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\StockSyncService;
use Emporiqa\ChatAssistant\Observer\OrderStockSyncObserver;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Shipment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderStockSyncObserverTest extends TestCase
{
    private OrderStockSyncObserver $observer;
    private Config&MockObject $config;
    private StockSyncService&MockObject $stockSyncService;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->stockSyncService = $this->createMock(StockSyncService::class);

        $this->observer = new OrderStockSyncObserver(
            $this->config,
            $this->stockSyncService,
        );
    }

    public function testSkipsWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->stockSyncService->expects($this->never())->method('deferSyncByProductIds');

        $this->observer->execute($this->createOrderObserver([5, 10]));
    }

    public function testSkipsWhenProductSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(false);
        $this->stockSyncService->expects($this->never())->method('deferSyncByProductIds');

        $this->observer->execute($this->createOrderObserver([5]));
    }

    public function testSyncsProductsAfterOrderPlacement(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        $this->stockSyncService->expects($this->once())
            ->method('deferSyncByProductIds')
            ->with([5, 10]);

        $this->observer->execute($this->createOrderObserver([5, 10]));
    }

    /**
     * A placed order fires both events with the same order object; the buttons
     * of Adobe Payment Services fire only the first, multishipping only the second.
     */
    public function testAPlacedOrderIsQueuedOnceAndMultishippingInFull(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
        $queued = [];
        $this->stockSyncService->method('deferSyncByProductIds')->willReturnCallback(
            function (array $ids) use (&$queued): void {
                $queued[] = $ids;
            }
        );
        $fire = function (string $name, array $data): void {
            $event = new Event($data);
            $this->observer->execute(new Observer(['event' => $event->setName($name)]));
        };

        $order = $this->placedOrder(5);
        $fire('sales_model_service_quote_submit_success', ['order' => $order]);
        $fire('checkout_submit_all_after', ['order' => $order]);
        $this->assertSame([[5]], $queued);

        $fire('order_cancel_after', ['order' => $order]);
        $this->assertSame([[5], [5]], $queued);

        $fire('checkout_submit_all_after', ['orders' => [$this->placedOrder(7), $this->placedOrder(8)]]);
        $this->assertSame([[5], [5], [7, 8]], $queued);
    }

    private function placedOrder(int $productId): Order
    {
        $item = $this->createMock(Order\Item::class);
        $item->method('getProductId')->willReturn($productId);
        $item->method('getChildrenItems')->willReturn([]);
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllVisibleItems'])
            ->getMock();
        $order->method('getAllVisibleItems')->willReturn([$item]);

        return $order;
    }

    public function testSyncsProductsFromCreditMemo(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        $this->stockSyncService->expects($this->once())
            ->method('deferSyncByProductIds')
            ->with([7, 8]);

        $this->observer->execute($this->createCreditmemoObserver([7, 8]));
    }

    public function testSyncsProductsFromShipment(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        $this->stockSyncService->expects($this->once())
            ->method('deferSyncByProductIds')
            ->with([3]);

        $this->observer->execute($this->createShipmentObserver([3]));
    }

    public function testSyncsOnlyChildVariationNotParentForConfigurable(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        // Configurable parent ID=100 with ordered child simple ID=101.
        // Only the bought variation (101) changed stock — the parent must NOT
        // be synced, or it would fan out to a parent event + every sibling
        // variation when just one variant moved.
        $this->stockSyncService->expects($this->once())
            ->method('deferSyncByProductIds')
            ->with([101]);

        $this->observer->execute($this->createOrderObserverWithChild(100, 101));
    }

    public function testSkipsWhenNoProductIds(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
        $this->stockSyncService->expects($this->never())->method('deferSyncByProductIds');

        // Empty event — no order, creditmemo, or shipment
        $event = $this->getMockBuilder(Event::class)
            ->addMethods(['getOrder', 'getCreditmemo', 'getShipment'])
            ->getMock();
        $event->method('getOrder')->willReturn(null);
        $event->method('getCreditmemo')->willReturn(null);
        $event->method('getShipment')->willReturn(null);

        $eventObserver = $this->createMock(Observer::class);
        $eventObserver->method('getEvent')->willReturn($event);

        $this->observer->execute($eventObserver);
    }

    /**
     * @param int[] $productIds
     */
    private function createOrderObserver(array $productIds): Observer
    {
        $items = [];
        foreach ($productIds as $id) {
            $item = $this->createMock(Order\Item::class);
            $item->method('getProductId')->willReturn($id);
            $item->method('getChildrenItems')->willReturn([]);
            $items[] = $item;
        }

        $order = $this->createMock(Order::class);
        $order->method('getAllVisibleItems')->willReturn($items);

        $event = new Event(['order' => $order]);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }

    private function createOrderObserverWithChild(int $parentProductId, int $childProductId): Observer
    {
        $childItem = $this->createMock(Order\Item::class);
        $childItem->method('getProductId')->willReturn($childProductId);

        $parentItem = $this->createMock(Order\Item::class);
        $parentItem->method('getProductId')->willReturn($parentProductId);
        $parentItem->method('getChildrenItems')->willReturn([$childItem]);

        $order = $this->createMock(Order::class);
        $order->method('getAllVisibleItems')->willReturn([$parentItem]);

        $event = new Event(['order' => $order]);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }

    /**
     * @param int[] $productIds
     */
    private function createCreditmemoObserver(array $productIds): Observer
    {
        $items = [];
        foreach ($productIds as $id) {
            $item = $this->createMock(Creditmemo\Item::class);
            $item->method('getProductId')->willReturn($id);
            $items[] = $item;
        }

        $creditmemo = $this->createMock(Creditmemo::class);
        $creditmemo->method('getAllItems')->willReturn($items);

        $event = new Event(['creditmemo' => $creditmemo]);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }

    /**
     * @param int[] $productIds
     */
    private function createShipmentObserver(array $productIds): Observer
    {
        $items = [];
        foreach ($productIds as $id) {
            $item = $this->createMock(Shipment\Item::class);
            $item->method('getProductId')->willReturn($id);
            $items[] = $item;
        }

        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getAllItems')->willReturn($items);

        $event = new Event(['shipment' => $shipment]);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }
}
