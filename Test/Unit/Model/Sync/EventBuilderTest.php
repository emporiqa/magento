<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\Sync\EventBuilder;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\Page;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventBuilderTest extends TestCase
{
    private EventBuilder $builder;
    private ProductCollectionFactory&MockObject $productCollectionFactory;
    private ProductRepositoryInterface&MockObject $productRepository;
    private ProductFormatter&MockObject $productFormatter;
    private Configurable&MockObject $configurableType;
    private PageRepositoryInterface&MockObject $pageRepository;
    private PageFormatter&MockObject $pageFormatter;

    protected function setUp(): void
    {
        $this->productCollectionFactory = $this->createMock(ProductCollectionFactory::class);
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->productFormatter = $this->createMock(ProductFormatter::class);
        $this->configurableType = $this->createMock(Configurable::class);
        $this->pageRepository = $this->createMock(PageRepositoryInterface::class);
        $this->pageFormatter = $this->createMock(PageFormatter::class);

        $this->builder = new EventBuilder(
            $this->productCollectionFactory,
            $this->productRepository,
            $this->productFormatter,
            $this->configurableType,
            $this->createMock(PageCollectionFactory::class),
            $this->pageRepository,
            $this->pageFormatter,
            $this->createMock(LoggerInterface::class),
        );
    }

    public function testLiveProductIsLoadedFreshAndFormatted(): void
    {
        $product = $this->product(5, Status::STATUS_ENABLED);
        $this->productRepository->expects($this->once())
            ->method('getById')
            ->with(5, false, null, true)
            ->willReturn($product);
        $this->productFormatter->expects($this->once())
            ->method('format')
            ->with($product, true)
            ->willReturn([['type' => 'product.created', 'data' => ['identification_number' => 'product-5']]]);

        $built = $this->builder->buildForLive('products', [5], true);

        $this->assertSame('product.created', $built['events'][0]['type']);
        $this->assertSame([], $built['failed']);
    }

    public function testLiveProductThatNoLongerExistsIsDeleted(): void
    {
        $this->productRepository->method('getById')->willThrowException(new NoSuchEntityException());

        $built = $this->builder->buildForLive('products', [7], false);

        $this->assertSame(
            ['product-7', 'variation-7'],
            array_map(fn (array $e) => $e['data']['identification_number'], $built['events'])
        );
        $this->assertSame(['product.deleted', 'product.deleted'], array_column($built['events'], 'type'));
    }

    public function testDisabledVariationIsRemovedAndItsParentRefreshed(): void
    {
        $child = $this->product(11, Status::STATUS_DISABLED);
        $this->productRepository->method('getById')->willReturn($child);
        $this->configurableType->method('getParentIdsByChild')->with(11)->willReturn([10]);
        $this->productFormatter->expects($this->never())->method('formatDisabledAsDelete');
        $this->productFormatter->expects($this->once())
            ->method('format')
            ->with($child)
            ->willReturn([['type' => 'product.updated', 'data' => ['identification_number' => 'product-10']]]);

        $built = $this->builder->buildForLive('products', [11], false);

        $this->assertSame('product.deleted', $built['events'][0]['type']);
        $this->assertSame('variation-11', $built['events'][0]['data']['identification_number']);
        $this->assertSame('product-10', $built['events'][1]['data']['identification_number']);
    }

    public function testProductVisibleInNoStoreViewIsDeleted(): void
    {
        // Disabled in every enabled store view: the formatter returns nothing.
        $product = $this->product(12, Status::STATUS_DISABLED);
        $this->productRepository->method('getById')->willReturn($product);
        $this->configurableType->method('getParentIdsByChild')->willReturn([]);
        $this->productFormatter->method('format')->willReturn([]);
        $this->productFormatter->expects($this->once())
            ->method('formatForDeletion')
            ->with($product)
            ->willReturn([['type' => 'product.deleted', 'data' => ['identification_number' => 'product-12']]]);

        $built = $this->builder->buildForLive('products', [12], false);

        $this->assertSame('product-12', $built['events'][0]['data']['identification_number']);
    }

    public function testProductDisabledGloballyButEnabledInAStoreViewIsUpdated(): void
    {
        // Status is website-scoped; the formatter still returns the store views where it's enabled.
        $product = $this->product(16, Status::STATUS_DISABLED);
        $this->productRepository->method('getById')->willReturn($product);
        $this->configurableType->method('getParentIdsByChild')->willReturn([]);
        $this->productFormatter->method('format')
            ->willReturn([['type' => 'product.updated', 'data' => ['identification_number' => 'product-16']]]);
        $this->productFormatter->expects($this->never())->method('formatForDeletion');

        $built = $this->builder->buildForLive('products', [16], false);

        $this->assertSame('product.updated', $built['events'][0]['type']);
    }

    public function testVariationStillShownUnderItsParentIsNotDeleted(): void
    {
        $child = $this->product(17, Status::STATUS_ENABLED);
        $this->productRepository->method('getById')->willReturn($child);
        $this->configurableType->method('getParentIdsByChild')->willReturn([10]);
        $this->productFormatter->method('format')->willReturn([
            ['type' => 'product.updated', 'data' => ['identification_number' => 'product-10']],
            ['type' => 'product.updated', 'data' => ['identification_number' => 'variation-17']],
        ]);

        $built = $this->builder->buildForLive('products', [17], false);

        $this->assertSame(['product.updated', 'product.updated'], array_column($built['events'], 'type'));
    }

    public function testFormattingErrorIsReportedNotDropped(): void
    {
        $this->productRepository->method('getById')->willReturn($this->product(13, Status::STATUS_ENABLED));
        $this->productFormatter->method('format')->willThrowException(new \RuntimeException('broken attribute'));

        $built = $this->builder->buildForLive('products', [13], false);

        $this->assertSame([], $built['events']);
        $this->assertSame(['product-13' => 'broken attribute'], $built['failed']);
    }

    public function testProductThatFailedInEveryStoreViewIsReportedNotLeftOut(): void
    {
        $this->productRepository->method('getById')->willReturn($this->product(14, Status::STATUS_ENABLED));
        $this->productFormatter->method('getFormatErrorCount')->willReturnOnConsecutiveCalls(3, 5);
        $this->productFormatter->method('format')->willReturn([]);

        $built = $this->builder->buildForLive('products', [14], false);

        $this->assertSame([], $built['events']);
        $this->assertArrayHasKey('product-14', $built['failed']);
    }

    public function testProductLeftOutWithoutErrorsIsNotAFailure(): void
    {
        $this->productRepository->method('getById')->willReturn($this->product(15, Status::STATUS_ENABLED));
        $this->productFormatter->method('getFormatErrorCount')->willReturn(3);
        $this->productFormatter->method('format')->willReturn([]);

        $built = $this->builder->buildForLive('products', [15], false);

        $this->assertSame([], $built['failed']);
    }

    public function testFullSyncFormatsTheQualifyingProductsOfTheChunk(): void
    {
        $product = $this->product(1, Status::STATUS_ENABLED);
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('entity_id', ['in' => [1, 2]])
            ->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$product]));
        $this->productCollectionFactory->method('create')->willReturn($collection);
        $this->productFormatter->method('format')->with($product)
            ->willReturn([['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']]]);

        $built = $this->builder->buildForFullSync('products', [1, 2]);

        $this->assertCount(1, $built['events']);
    }

    public function testLivePageThatNoLongerExistsIsDeleted(): void
    {
        $this->pageRepository->method('getById')->willThrowException(new NoSuchEntityException());

        $built = $this->builder->buildForLive('pages', [4], false);

        $this->assertSame([['type' => 'page.deleted', 'data' => ['identification_number' => 'page-4']]], $built['events']);
    }

    public function testInactivePageIsDeleted(): void
    {
        $page = $this->createMock(Page::class);
        $page->method('isActive')->willReturn(false);
        $this->pageRepository->method('getById')->willReturn($page);
        $this->pageFormatter->expects($this->once())->method('formatForDeletion')->with($page)
            ->willReturn([['type' => 'page.deleted', 'data' => ['identification_number' => 'page-4']]]);
        $this->pageFormatter->expects($this->never())->method('format');

        $this->builder->buildForLive('pages', [4], false);
    }

    private function product(int $id, int $status): Product&MockObject
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getStatus')->willReturn($status);

        return $product;
    }
}
