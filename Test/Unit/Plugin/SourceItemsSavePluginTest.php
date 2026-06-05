<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Plugin;

use Emporiqa\ChatAssistant\Model\StockSyncService;
use Emporiqa\ChatAssistant\Plugin\SourceItemsSavePlugin;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SourceItemsSavePluginTest extends TestCase
{
    private SourceItemsSavePlugin $plugin;
    private StockSyncService&MockObject $stockSyncService;

    protected function setUp(): void
    {
        $this->stockSyncService = $this->createMock(StockSyncService::class);
        $this->plugin = new SourceItemsSavePlugin($this->stockSyncService);
    }

    public function testSyncsBySkuOnSourceItemSave(): void
    {
        $this->stockSyncService->expects($this->once())
            ->method('syncAvailabilityBySkus')
            ->with(['SKU-1', 'SKU-2']);

        $this->plugin->afterExecute(
            new \stdClass(),
            null,
            [$this->createSourceItem('SKU-1'), $this->createSourceItem('SKU-2')],
        );
    }

    public function testPassesEmptyArrayWhenNoItems(): void
    {
        $this->stockSyncService->expects($this->once())
            ->method('syncAvailabilityBySkus')
            ->with([]);

        $this->plugin->afterExecute(new \stdClass(), null, []);
    }

    public function testFiltersEmptySkus(): void
    {
        $this->stockSyncService->expects($this->once())
            ->method('syncAvailabilityBySkus')
            ->with(['VALID']);

        $emptyItem = new class {
            public function getSku(): string { return ''; }
        };

        $this->plugin->afterExecute(
            new \stdClass(),
            null,
            [$this->createSourceItem('VALID'), $emptyItem],
        );
    }

    private function createSourceItem(string $sku): object
    {
        return new class ($sku) {
            public function __construct(private string $sku) {}
            public function getSku(): string { return $this->sku; }
        };
    }
}
