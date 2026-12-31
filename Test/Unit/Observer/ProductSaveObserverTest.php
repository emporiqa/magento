<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductSyncRegistry;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Observer\ProductSaveObserver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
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
    /** @var callable[] What Magento runs once the save is committed */
    private array $commitCallbacks = [];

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

    /**
     * Magento's asynchronous REST consumer handles thousands of saves in one
     * process: a stock change hours later must not count as part of this save.
     */
    public function testTheMarksGoWithTheCommitOfTheSave(): void
    {
        $this->enableSync();

        $this->productSaveObserver->execute($this->createObserverWithProduct());
        array_map('call_user_func', $this->commitCallbacks);

        $this->assertFalse($this->syncRegistry->isFullySynced(42));
    }

    /** A save that fails never reaches its commit: its marks must not stay for the rest of the process. */
    public function testAMarkOfAFailedSaveEndsAfterAMinute(): void
    {
        $marks = new \ReflectionProperty(ProductSyncRegistry::class, 'fullySynced');

        $marks->setValue($this->syncRegistry, [42 => time() - 50]);
        $this->assertTrue($this->syncRegistry->isFullySynced(42));

        $marks->setValue($this->syncRegistry, [42 => time() - 70]);
        $this->assertFalse($this->syncRegistry->isFullySynced(42));
    }

    public function testFlagsNewProductsAsCreated(): void
    {
        $this->enableSync();

        $this->syncPublisher->expects($this->once())
            ->method('publishLive')
            ->with('products', [42], true);

        $this->productSaveObserver->execute($this->createObserverWithProduct(true));
    }

    /**
     * Magento changes only the link to a size: the size itself is neither saved nor deleted.
     *
     * @dataProvider childrenAfterTheSave
     */
    public function testVariationsTheSaveRemovedOrAddedAreQueued(array $before, array $after, array $moved): void
    {
        $this->enableSync();
        $this->syncRegistry->setChildIdsBeforeSave(42, $before);
        $type = $this->createMock(Configurable::class);
        $type->method('getUsedProducts')->willReturn([]);
        $type->method('getChildrenIds')->with(42)->willReturn([$after]);
        $queued = [];
        $this->syncPublisher->method('publishLive')->willReturnCallback(
            function (string $entity, array $ids, bool $created = false, bool $moved = false) use (&$queued): void {
                $queued[] = [$ids, $moved];
            }
        );

        $this->productSaveObserver->execute($this->createObserverWithProduct(false, $type));

        $this->assertSame([[$moved, true], [[42], false]], $queued);
    }

    public static function childrenAfterTheSave(): array
    {
        return [
            'one removed' => [[101, 102, 103], ['101' => '101', '103' => '103'], [102]],
            'one removed, one added' => [[101, 102], ['101' => '101', '104' => '104'], [102, '104']],
            'products sold singly put under a new configurable' => [[], ['101' => '101', '102' => '102'], ['101', '102']],
            'none' => [[101, 102], ['101' => '101', '102' => '102'], []],
        ];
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

    private function createObserverWithProduct(bool $isNew = false, ?Configurable $type = null): Observer
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(42);
        $product->method('getTypeId')->willReturn($type ? 'configurable' : 'simple');
        $product->method('getTypeInstance')->willReturn($type);
        $product->method('isObjectNew')->willReturn($isNew);
        $resource = $this->createMock(ProductResource::class);
        $resource->method('addCommitCallback')->willReturnCallback(
            function (callable $callback) use ($resource) {
                $this->commitCallbacks[] = $callback;
                return $resource;
            }
        );
        $product->method('getResource')->willReturn($resource);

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
