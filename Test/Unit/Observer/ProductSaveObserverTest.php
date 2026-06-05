<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\ProductSyncRegistry;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Emporiqa\ChatAssistant\Observer\ProductSaveObserver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductSaveObserverTest extends TestCase
{
    private ProductSaveObserver $productSaveObserver;
    private Config&MockObject $config;
    private ProductFormatter&MockObject $productFormatter;
    private WebhookPublisher&MockObject $webhookPublisher;
    private LoggerInterface&MockObject $logger;
    private ProductSyncRegistry $syncRegistry;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->productFormatter = $this->createMock(ProductFormatter::class);
        $this->webhookPublisher = $this->createMock(WebhookPublisher::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->syncRegistry = new ProductSyncRegistry();

        $this->productSaveObserver = new ProductSaveObserver(
            $this->config,
            $this->productFormatter,
            $this->webhookPublisher,
            $this->logger,
            $this->syncRegistry,
        );
    }

    public function testSkipsWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->productFormatter->expects($this->never())->method('format');

        $observer = $this->createObserverWithProduct();
        $this->productSaveObserver->execute($observer);
    }

    public function testSkipsWhenProductSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(false);
        $this->productFormatter->expects($this->never())->method('format');

        $observer = $this->createObserverWithProduct();
        $this->productSaveObserver->execute($observer);
    }

    public function testFormatsAndPublishesEnabledProduct(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        $events = [
            ['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']],
        ];

        $this->productFormatter->expects($this->once())
            ->method('format')
            ->willReturn($events);

        $this->webhookPublisher->expects($this->once())
            ->method('publish')
            ->with($events);

        $observer = $this->createObserverWithProduct(1, Status::STATUS_ENABLED);
        $this->productSaveObserver->execute($observer);
    }

    public function testFormatsDisabledProductAsDelete(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        $events = [
            ['type' => 'product.deleted', 'data' => ['identification_number' => 'product-1']],
        ];

        $this->productFormatter->expects($this->once())
            ->method('formatDisabledAsDelete')
            ->willReturn($events);

        $this->webhookPublisher->expects($this->once())
            ->method('publish')
            ->with($events);

        $observer = $this->createObserverWithProduct(1, Status::STATUS_DISABLED);
        $this->productSaveObserver->execute($observer);
    }

    public function testLogsErrorOnException(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);

        $this->productFormatter->method('format')
            ->willThrowException(new \RuntimeException('Test error'));

        $this->logger->expects($this->once())->method('error');

        $observer = $this->createObserverWithProduct();
        $this->productSaveObserver->execute($observer);
    }

    private function createObserverWithProduct(int $id = 1, int $status = Status::STATUS_ENABLED): Observer
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getStatus')->willReturn($status);

        $event = $this->getMockBuilder(Event::class)
            ->addMethods(['getProduct'])
            ->getMock();
        $event->method('getProduct')->willReturn($product);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }
}
