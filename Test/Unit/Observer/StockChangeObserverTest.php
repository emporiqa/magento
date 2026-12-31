<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\StockSyncService;
use Emporiqa\ChatAssistant\Observer\StockChangeObserver;
use Magento\CatalogInventory\Model\Stock\Item as StockItem;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class StockChangeObserverTest extends TestCase
{
    private StockChangeObserver $observer;
    private Config&MockObject $config;
    private StockSyncService&MockObject $stockSyncService;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->stockSyncService = $this->createMock(StockSyncService::class);

        $this->observer = new StockChangeObserver(
            $this->config,
            $this->stockSyncService,
        );
    }

    public function testSkipsWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->stockSyncService->expects($this->never())->method('deferSyncAfterStockSave');

        $this->observer->execute($this->createObserverWithStockItem(1));
    }

    public function testSkipsWhenProductSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(false);
        $this->stockSyncService->expects($this->never())->method('deferSyncAfterStockSave');

        $this->observer->execute($this->createObserverWithStockItem(1));
    }

    public function testSkipsWhenNoQtyOrStatusChange(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
        $this->stockSyncService->expects($this->never())->method('deferSyncAfterStockSave');

        $this->observer->execute($this->createObserverWithStockItem(1, false, false));
    }

    public function testSyncsOnQtyChange(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        $this->stockSyncService->expects($this->once())
            ->method('deferSyncAfterStockSave')
            ->with(42);

        $this->observer->execute($this->createObserverWithStockItem(42, true, false));
    }

    public function testSyncsOnStockStatusChange(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        $this->stockSyncService->expects($this->once())
            ->method('deferSyncAfterStockSave')
            ->with(10);

        $this->observer->execute($this->createObserverWithStockItem(10, false, true));
    }

    /** PUT /V1/products/{sku}/stockItems/{id} saves the item this way: sold out must not pass for unchanged. */
    public function testSyncsAnItemSavedWithoutItsOriginalData(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
        $this->stockSyncService->expects($this->once())->method('deferSyncAfterStockSave')->with(10);

        $this->observer->execute($this->createObserverWithStockItem(10, false, false, null));
    }

    private function createObserverWithStockItem(
        int $productId,
        bool $qtyChanged = true,
        bool $stockStatusChanged = false,
        ?float $originalQty = 5.0,
    ): Observer {
        $stockItem = $this->getMockBuilder(StockItem::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProductId', 'dataHasChangedFor', 'getOrigData'])
            ->getMock();

        $stockItem->method('getProductId')->willReturn($productId);
        $stockItem->method('getOrigData')->with('qty')->willReturn($originalQty);
        $stockItem->method('dataHasChangedFor')->willReturnMap([
            ['qty', $qtyChanged],
            ['is_in_stock', $stockStatusChanged],
        ]);

        $event = $this->getMockBuilder(Event::class)
            ->addMethods(['getItem'])
            ->getMock();
        $event->method('getItem')->willReturn($stockItem);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }
}
