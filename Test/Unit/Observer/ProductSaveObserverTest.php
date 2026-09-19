<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductSyncRegistry;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Observer\ProductSaveObserver;
use Magento\Catalog\Model\Product;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductSaveObserverTest extends TestCase
{
    private ProductSaveObserver $productSaveObserver;
    private Config&MockObject $config;
    private SyncPublisher&MockObject $syncPublisher;
    private LoggerInterface&MockObject $logger;
    private ProductSyncRegistry $syncRegistry;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->syncPublisher = $this->createMock(SyncPublisher::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->syncRegistry = new ProductSyncRegistry();

        $this->productSaveObserver = new ProductSaveObserver(
            $this->config,
            $this->syncPublisher,
            $this->logger,
            $this->syncRegistry,
        );
    }

    public function testSkipsWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->syncPublisher->expects($this->never())->method('publishLive');

        $this->productSaveObserver->execute($this->createObserverWithProduct());
    }

    public function testSkipsWhenProductSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(false);
        $this->syncPublisher->expects($this->never())->method('publishLive');

        $this->productSaveObserver->execute($this->createObserverWithProduct());
    }

    public function testQueuesProductIdInsteadOfFormatting(): void
    {
        $this->enableSync();

        $this->syncPublisher->expects($this->once())
            ->method('publishLive')
            ->with('products', [42], false);

        $this->productSaveObserver->execute($this->createObserverWithProduct());

        $this->assertTrue($this->syncRegistry->isFullySynced(42));
    }

    public function testFlagsNewProductsAsCreated(): void
    {
        $this->enableSync();

        $this->syncPublisher->expects($this->once())
            ->method('publishLive')
            ->with('products', [42], true);

        $this->productSaveObserver->execute($this->createObserverWithProduct(true));
    }

    public function testLogsErrorOnException(): void
    {
        $this->enableSync();

        $this->syncPublisher->method('publishLive')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Failed to process product save'), $this->isType('array'));

        $this->productSaveObserver->execute($this->createObserverWithProduct());
    }

    private function enableSync(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
    }

    private function createObserverWithProduct(bool $isNew = false): Observer
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(42);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('isObjectNew')->willReturn($isNew);

        $event = $this->getMockBuilder(Event::class)
            ->disableOriginalConstructor()
            ->addMethods(['getProduct'])
            ->getMock();
        $event->method('getProduct')->willReturn($product);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }
}
