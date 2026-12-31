<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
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
    private CompositeParents&MockObject $compositeParents;
    private ProductDeleteObserver $observer;
    private array $deleteEvents = self::DELETE_EVENTS;
    /** @var callable[] What Magento runs once the delete is committed */
    private array $commitCallbacks = [];

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->webhookPublisher = $this->createMock(WebhookPublisher::class);
        $this->configurableType = $this->createMock(Configurable::class);
        $this->syncPublisher = $this->createMock(SyncPublisher::class);
        $this->runTracker = $this->createMock(RunTracker::class);
        $this->compositeParents = $this->createMock(CompositeParents::class);
        $productFormatter = $this->createMock(ProductFormatter::class);
        $productFormatter->method('formatForDeletion')->willReturnCallback(fn (): array => $this->deleteEvents);

        $this->observer = new ProductDeleteObserver(
            $this->config,
            $productFormatter,
            $this->webhookPublisher,
            $this->createMock(LoggerInterface::class),
            $this->configurableType,
            $this->syncPublisher,
            $this->runTracker,
            $this->compositeParents,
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

    public function testADeletedPartsBundleAndGroupedProductsAreQueuedToo(): void
    {
        $this->enableSync();
        $this->configurableType->method('getParentIdsByChild')->willReturn([]);
        $this->compositeParents->method('ofChildren')->with([42])->willReturn([30]);
        $this->syncPublisher->expects($this->once())->method('publishLive')->with('products', [30]);

        $this->deleteProduct();
        array_map('call_user_func', $this->commitCallbacks);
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

    /**
     * 43 is hidden, 44 has a page of its own, 45 is hidden but belongs to
     * another configurable product too. 44 and 45 go out again once the links
     * are gone, and that message brings their variation deletes.
     */
    public function testVariationsTheShopStillShowsAreSentAgainAfterTheirConfigurableIsDeleted(): void
    {
        $this->enableSync();
        $this->deleteConfigurableWith([43 => 1, 44 => 4, 45 => 1]);
        $this->configurableType->method('getParentIdsByChild')->willReturnCallback(fn (int|array $id): array => match ($id) {
            [43, 44, 45], 45 => ['42', '50'],
            43 => ['42'],
            42 => [],
        });
        $this->webhookPublisher->expects($this->once())->method('publish')->with([
            ['type' => 'product.deleted', 'data' => ['identification_number' => 'product-42']],
            ['type' => 'product.deleted', 'data' => ['identification_number' => 'variation-43']],
        ]);
        $queued = [];
        $this->syncPublisher->method('publishLive')->willReturnCallback(function (...$args) use (&$queued): void {
            $queued[] = $args;
        });

        $this->deleteProduct('configurable');
        $this->assertSame([], $queued, 'not before the delete has succeeded');

        array_map('call_user_func', $this->commitCallbacks);
        $this->assertSame([['products', [44, 45], false, true]], $queued);
    }

    public function testAnOrdinaryConfigurableQueuesNothingMore(): void
    {
        $this->enableSync();
        $this->deleteConfigurableWith([43 => 1, 44 => 1]);
        // Once for all variations, once for the product's own parents.
        $this->configurableType->expects($this->exactly(2))->method('getParentIdsByChild')
            ->willReturnCallback(fn (int|array $id): array => $id === [43, 44] ? ['42', '42'] : []);
        $this->webhookPublisher->expects($this->once())->method('publish')->with($this->deleteEvents);

        $this->deleteProduct('configurable');

        $this->assertSame([], $this->commitCallbacks);
    }

    public function testAFailedVariationLookupStillSendsEveryDelete(): void
    {
        $this->enableSync();
        $this->deleteConfigurableWith([44 => 4]);
        $this->configurableType->method('getParentIdsByChild')->willReturnCallback(
            fn (int|array $id): array => is_array($id) ? throw new \Error('extension') : []
        );
        $this->webhookPublisher->expects($this->once())->method('publish')->with($this->deleteEvents);

        $this->deleteProduct('configurable');

        $this->assertSame([], $this->commitCallbacks);
    }

    /** @param array<int, int> $variations ID => visibility */
    private function deleteConfigurableWith(array $variations): void
    {
        $children = [];
        foreach ($variations as $id => $visibility) {
            $child = $this->createMock(Product::class);
            $child->method('getId')->willReturn((string) $id);
            $child->method('getVisibility')->willReturn((string) $visibility);
            $children[] = $child;
            $this->deleteEvents[] = [
                'type' => 'product.deleted',
                'data' => ['identification_number' => 'variation-' . $id],
            ];
        }
        $this->configurableType->method('getUsedProducts')->willReturn($children);
    }

    private function enableSync(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
    }

    private function deleteProduct(string $type = 'simple'): void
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
        $product->method('getTypeId')->willReturn($type);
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
