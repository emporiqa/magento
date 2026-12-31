<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Plugin;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Plugin\ProductActionPlugin;
use Magento\Catalog\Model\Product\Action;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Magento's mass actions fire no product save event: this plugin is the only way their products reach Emporiqa.
 */
class ProductActionPluginTest extends TestCase
{
    private Config&MockObject $config;
    private SyncPublisher&MockObject $syncPublisher;
    private Action&MockObject $action;
    private ProductActionPlugin $plugin;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->syncPublisher = $this->createMock(SyncPublisher::class);
        $this->action = $this->createMock(Action::class);
        $this->plugin = new ProductActionPlugin($this->config, $this->syncPublisher);
    }

    public function testMassActionsQueueTheirProducts(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
        $queued = [];
        $this->syncPublisher->method('publishLive')->willReturnCallback(function ($entity, $ids) use (&$queued): void {
            $queued[] = [$entity, $ids];
        });

        $this->assertSame($this->action, $this->plugin->afterUpdateAttributes($this->action, $this->action, ['5', '6']));
        $this->plugin->afterUpdateWebsites($this->action, null, ['7']);

        $this->assertSame([['products', ['5', '6']], ['products', ['7']]], $queued);
    }

    /**
     * @dataProvider switchedOff
     */
    public function testNothingIsQueuedWhenProductSyncIsOff(bool $enabled, bool $syncProducts): void
    {
        $this->config->method('isEnabled')->willReturn($enabled);
        $this->config->method('isSyncProductsEnabled')->willReturn($syncProducts);
        $this->syncPublisher->expects($this->never())->method('publishLive');

        $this->plugin->afterUpdateAttributes($this->action, $this->action, ['5']);
    }

    public static function switchedOff(): array
    {
        return ['no connection' => [false, true], 'products switched off' => [true, false]];
    }
}
