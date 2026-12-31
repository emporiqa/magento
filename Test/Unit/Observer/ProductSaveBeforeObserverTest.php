<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductSyncRegistry;
use Emporiqa\ChatAssistant\Observer\ProductSaveBeforeObserver;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The before-save observer is what the mutual-exclusion race prevention relies
 * on: it must mark the parent (and configurable child) IDs in the registry
 * *before* the product save transaction fires the stock-item save, so the
 * lightweight availability path sees them as already-handled and skips them.
 */
class ProductSaveBeforeObserverTest extends TestCase
{
    private ProductSaveBeforeObserver $observer;
    private Config&MockObject $config;
    private ProductSyncRegistry $syncRegistry;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->syncRegistry = new ProductSyncRegistry();

        $this->observer = new ProductSaveBeforeObserver(
            $this->config,
            $this->syncRegistry,
        );
    }

    public function testSkipsWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);

        $event = $this->createObserverWithProduct(7, 'simple');
        $this->observer->execute($event);

        $this->assertFalse(
            $this->syncRegistry->isFullySynced(7),
            'Nothing should be marked when the module is disabled'
        );
    }

    public function testSkipsWhenProductSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(false);

        $event = $this->createObserverWithProduct(7, 'simple');
        $this->observer->execute($event);

        $this->assertFalse(
            $this->syncRegistry->isFullySynced(7),
            'Nothing should be marked when product sync is disabled'
        );
    }

    public function testSkipsWhenProductHasNoId(): void
    {
        $this->enableSync();

        // New product being saved for the first time — no ID yet.
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getTypeId', 'getTypeInstance'])
            ->getMock();
        $product->method('getId')->willReturn(null);
        $product->expects($this->never())->method('getTypeInstance');

        $observer = $this->wrapProduct($product);

        // Must not throw and must not mark anything.
        $this->observer->execute($observer);
        $this->assertFalse($this->syncRegistry->isFullySynced(0));
    }

    public function testMarksSimpleProductParentId(): void
    {
        $this->enableSync();

        $event = $this->createObserverWithProduct(42, 'simple');
        $this->observer->execute($event);

        $this->assertTrue(
            $this->syncRegistry->isFullySynced(42),
            'A saved simple product must be marked fully-synced'
        );
    }

    public function testMarksConfigurableParentAndChildIds(): void
    {
        $this->enableSync();

        $child1 = $this->createChildMock(101);
        $child2 = $this->createChildMock(102);

        $typeInstance = $this->getMockBuilder(Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts', 'getChildrenIds'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child1, $child2]);
        $typeInstance->method('getChildrenIds')->with(42)->willReturn([['101' => '101', '102' => '102']]);

        $parent = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getTypeId', 'getTypeInstance'])
            ->getMock();
        $parent->method('getId')->willReturn(42);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);

        $this->observer->execute($this->wrapProduct($parent));

        $this->assertTrue($this->syncRegistry->isFullySynced(42), 'Parent must be marked');
        $this->assertTrue($this->syncRegistry->isFullySynced(101), 'Child 101 must be marked');
        $this->assertTrue($this->syncRegistry->isFullySynced(102), 'Child 102 must be marked');
        $this->assertSame([101, 102], array_values($this->syncRegistry->takeChildIdsBeforeSave(42)));
    }

    public function testStillMarksParentWhenChildrenCannotLoad(): void
    {
        $this->enableSync();

        $typeInstance = $this->getMockBuilder(Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts'])
            ->getMock();
        $typeInstance->method('getUsedProducts')
            ->willThrowException(new \RuntimeException('children unavailable'));

        $parent = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getTypeId', 'getTypeInstance'])
            ->getMock();
        $parent->method('getId')->willReturn(42);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);

        // Must not throw — parent is still marked (best-effort on children).
        $this->observer->execute($this->wrapProduct($parent));

        $this->assertTrue($this->syncRegistry->isFullySynced(42));
    }

    private function enableSync(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
    }

    private function createChildMock(int $id): Product&MockObject
    {
        $child = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $child->method('getId')->willReturn($id);

        return $child;
    }

    private function createObserverWithProduct(int $id, string $typeId): Observer
    {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getTypeId', 'getTypeInstance'])
            ->getMock();
        $product->method('getId')->willReturn($id);
        $product->method('getTypeId')->willReturn($typeId);

        return $this->wrapProduct($product);
    }

    private function wrapProduct(Product $product): Observer
    {
        $event = $this->getMockBuilder(Event::class)
            ->addMethods(['getProduct'])
            ->getMock();
        $event->method('getProduct')->willReturn($product);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }
}
