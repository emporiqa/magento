<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Observer\ProductDeleteObserver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductDeleteObserverTest extends TestCase
{
    private const DELETE_EVENTS = [['type' => 'product.deleted', 'data' => ['identification_number' => 'product-42']]];

    private Config&MockObject $config;
    private WebhookPublisher&MockObject $webhookPublisher;
    private Configurable&MockObject $configurableType;
    private SyncPublisher&MockObject $syncPublisher;
    private RunTracker&MockObject $runTracker;
    private ProductDeleteObserver $observer;
    /** @var callable[] What Magento runs once the delete is committed */
    private array $commitCallbacks = [];

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->webhookPublisher = $this->createMock(WebhookPublisher::class);
        $this->configurableType = $this->createMock(Configurable::class);
        $this->syncPublisher = $this->createMock(SyncPublisher::class);
        $this->runTracker = $this->createMock(RunTracker::class);
        $productFormatter = $this->createMock(ProductFormatter::class);
        $productFormatter->method('formatForDeletion')->willReturn(self::DELETE_EVENTS);

        $this->observer = new ProductDeleteObserver(
            $this->config,
            $productFormatter,
            $this->webhookPublisher,
            $this->createMock(LoggerInterface::class),
            $this->configurableType,
            $this->syncPublisher,
            $this->runTracker,
        );
    }

    public function testSkipsWhenProductSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(false);
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->deleteProduct();

        $this->assertSame([], $this->commitCallbacks);
    }

    public function testAProductWithoutParentsSendsOnlyItsDelete(): void
    {
        $this->enableSync();
        $this->configurableType->method('getParentIdsByChild')->willReturn([]);
        $this->webhookPublisher->expects($this->once())->method('publish')->with(self::DELETE_EVENTS);

        $this->deleteProduct();

        $this->assertSame([], $this->commitCallbacks);
    }

    /** A merchant's delete must go through whatever our own lookups do. */
    public function testAFailedParentLookupNeverBreaksTheDelete(): void
    {
        $this->enableSync();
        $this->configurableType->method('getParentIdsByChild')->willThrowException(new \RuntimeException('lock'));
        $this->webhookPublisher->expects($this->once())->method('publish')->with(self::DELETE_EVENTS);

        $this->deleteProduct();
    }

    /**
     * Before the commit, a consumer would still find the variation under its
     * parent and send it again.
     */
    public function testAVariationsParentsAreQueuedOnceTheDeleteIsCommitted(): void
    {
        $this->enableSync();
        $this->configurableType->method('getParentIdsByChild')->with(42)->willReturn(['7', '8']);
        $this->runTracker->method('findWaitingLiveProductIds')->with([7, 8])->willReturn([8]);
        $queued = [];
        $this->syncPublisher->method('publishLive')->willReturnCallback(
            function (string $entity, array $ids) use (&$queued): void {
                $queued[] = [$entity, $ids];
            }
        );

        $this->deleteProduct();
        $this->assertSame([], $queued);

        array_map('call_user_func', $this->commitCallbacks);
        $this->assertSame([['products', [7]]], $queued, 'parent 8 already waits in the queue');
    }

    public function testAQueueProblemNeverBreaksTheDelete(): void
    {
        $this->enableSync();
        $this->configurableType->method('getParentIdsByChild')->willReturn(['7']);
        $this->runTracker->method('findWaitingLiveProductIds')->willThrowException(new \RuntimeException('no table'));
        $this->syncPublisher->expects($this->never())->method('publishLive');

        $this->deleteProduct();
        array_map('call_user_func', $this->commitCallbacks);
    }

    private function enableSync(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
    }

    private function deleteProduct(): void
    {
        $resource = $this->createMock(ProductResource::class);
        $resource->method('addCommitCallback')->willReturnCallback(
            function (callable $callback) use ($resource) {
                $this->commitCallbacks[] = $callback;
                return $resource;
            }
        );
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(42);
        $product->method('getResource')->willReturn($resource);

        $event = $this->getMockBuilder(Event::class)
            ->disableOriginalConstructor()
            ->addMethods(['getProduct'])
            ->getMock();
        $event->method('getProduct')->willReturn($product);
        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        $this->observer->execute($observer);
    }
}
