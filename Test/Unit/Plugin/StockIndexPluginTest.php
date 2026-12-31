<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Plugin;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\StockSyncService;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Emporiqa\ChatAssistant\Plugin\StockIndexPlugin;
use Magento\CatalogInventory\Model\Indexer\Stock;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class StockIndexPluginTest extends TestCase
{
    private Status&MockObject $stockStatus;
    private StockSyncService&MockObject $stockSyncService;
    private Configurable&MockObject $configurableType;
    private SyncPublisher&MockObject $syncPublisher;
    private RunTracker&MockObject $runTracker;
    private StockIndexPlugin $plugin;

    /** @var array<int, string> */
    private array $index = [];

    protected function setUp(): void
    {
        $this->stockStatus = $this->createMock(Status::class);
        $this->stockSyncService = $this->createMock(StockSyncService::class);
        $compositeParents = $this->createMock(CompositeParents::class);
        $compositeParents->method('ofChildren')->willReturn([90]);
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('isSyncProductsEnabled')->willReturn(true);
        $this->configurableType = $this->createMock(Configurable::class);
        $this->syncPublisher = $this->createMock(SyncPublisher::class);
        $this->runTracker = $this->createMock(RunTracker::class);
        $this->plugin = new StockIndexPlugin(
            $this->stockStatus,
            $compositeParents,
            $this->stockSyncService,
            $config,
            $this->configurableType,
            $this->syncPublisher,
            $this->runTracker,
        );
    }

    /** 1 is new, 2 back in stock, 3 sold out, 4 unchanged, 5 disabled; bundle 90 follows its part. */
    public function testOnlyProductsWhoseIndexedStatusChangedAreSentAgain(): void
    {
        $this->stockStatus->method('getProductsStockStatuses')
            ->with([1, 2, 3, 4, 5, 90], 0)
            ->willReturnCallback(fn () => $this->index);
        $this->stockSyncService->expects($this->once())->method('deferSyncByProductIds')->with([1, 2, 3, 90]);

        $this->index = [2 => '0', 3 => '1', 4 => '1', 5 => '1', 90 => '0'];
        $this->runIndex([1, 2, 3, 4, 5], [1 => '1', 2 => '1', 3 => '0', 4 => '1', 90 => '1']);
    }

    /**
     * A configurable sent before the index knew its sizes went out without a
     * price, so it is sent in full again: once for all its new sizes on sale
     * (1, 2 of configurable 70), not for a sold-out new one (3), nor for one
     * that was in the index already (4), nor when it still waits in the queue
     * (71). Every size keeps its stock message.
     */
    public function testConfigurablesOfNewVariationsOnSaleAreSentInFull(): void
    {
        $this->stockStatus->method('getProductsStockStatuses')->willReturnCallback(fn () => $this->index);
        $this->configurableType->expects($this->once())->method('getParentIdsByChild')
            ->with([1, 2])->willReturn(['70', '70', '71']);
        $this->runTracker->method('findWaitingLiveProductIds')->willReturn([71]);
        $this->syncPublisher->expects($this->once())->method('publishLive')->with(SyncMessage::ENTITY_PRODUCTS, ['70']);
        $this->stockSyncService->expects($this->once())->method('deferSyncByProductIds')->with([1, 2, 3, 4]);

        $this->index = [4 => '0'];
        $this->runIndex([1, 2, 3, 4], [1 => '1', 2 => '1', 3 => '0', 4 => '1']);
    }

    public function testKnownProductsNeverSendTheirConfigurable(): void
    {
        $this->stockStatus->method('getProductsStockStatuses')->willReturnCallback(fn () => $this->index);
        $this->configurableType->expects($this->never())->method('getParentIdsByChild');
        $this->syncPublisher->expects($this->never())->method('publishLive');

        $this->index = [4 => '0', 5 => '1'];
        $this->runIndex([4, 5], [4 => '1', 5 => '0']);
    }

    public function testAFailedLookupNeverStopsMagentosIndexer(): void
    {
        $this->stockStatus->method('getProductsStockStatuses')->willReturnCallback(fn () => $this->index);
        $this->configurableType->method('getParentIdsByChild')->willThrowException(new \RuntimeException('gone'));
        $this->stockSyncService->expects($this->once())->method('deferSyncByProductIds')->with([1]);

        $this->runIndex([1], [1 => '1']);

        $this->assertSame([1 => '1'], $this->index);
    }

    public function testAnUnchangedIndexQueuesNothing(): void
    {
        $this->stockStatus->method('getProductsStockStatuses')->willReturnCallback(fn () => $this->index);
        $this->stockSyncService->expects($this->never())->method('deferSyncByProductIds');

        $this->index = [4 => '1'];
        $this->runIndex([4], [4 => '1']);
    }

    public function testMagentosIndexRunsEvenWhenTheStatusesCannotBeRead(): void
    {
        $this->stockStatus->method('getProductsStockStatuses')->willThrowException(new \RuntimeException('gone'));
        $this->stockSyncService->expects($this->never())->method('deferSyncByProductIds');

        $this->runIndex([4], [4 => '1']);

        $this->assertSame([4 => '1'], $this->index);
    }

    /**
     * @param int[] $ids
     * @param array<int, string> $after What Magento's index holds afterwards
     */
    private function runIndex(array $ids, array $after): void
    {
        $this->plugin->aroundExecute($this->createMock(Stock::class), function (array $indexed) use ($ids, $after): void {
            $this->assertSame($ids, $indexed);
            $this->index = $after;
        }, $ids);
    }
}
