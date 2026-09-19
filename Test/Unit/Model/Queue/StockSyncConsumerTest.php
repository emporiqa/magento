<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Queue;

use Emporiqa\ChatAssistant\Model\Queue\StockSyncConsumer;
use Emporiqa\ChatAssistant\Model\StockSyncService;
use Emporiqa\ChatAssistant\Model\Sync\CacheCleaner;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StockSyncConsumerTest extends TestCase
{
    private StockSyncConsumer $consumer;
    private StockSyncService&MockObject $stockSyncService;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->stockSyncService = $this->createMock(StockSyncService::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->consumer = new StockSyncConsumer(
            $this->stockSyncService,
            $this->logger,
            $this->createMock(CacheCleaner::class),
        );
    }

    public function testProcessesDeferredProductIds(): void
    {
        $this->stockSyncService->expects($this->once())
            ->method('syncAvailabilityByProductIds')
            ->with([5, 10, 15]);

        $this->consumer->process(json_encode([5, 10, 15]));
    }

    public function testSkipsInvalidJson(): void
    {
        $this->logger->expects($this->once())->method('error');
        $this->stockSyncService->expects($this->never())->method('syncAvailabilityByProductIds');

        $this->consumer->process('not-json');
    }

    public function testSkipsEmptyArray(): void
    {
        $this->stockSyncService->expects($this->never())->method('syncAvailabilityByProductIds');

        $this->consumer->process('[]');
    }

    public function testSkipsNonArray(): void
    {
        $this->stockSyncService->expects($this->never())->method('syncAvailabilityByProductIds');

        $this->consumer->process('"just a string"');
    }
}
