<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\Sync\EventBuilder;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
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
    /**
     * @var RunTracker&MockObject
     */
    private MockObject $runTracker;

    protected function setUp(): void
    {
        $this->productCollectionFactory = $this->createMock(ProductCollectionFactory::class);
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->productFormatter = $this->createMock(ProductFormatter::class);
        $this->configurableType = $this->createMock(Configurable::class);
        $this->pageRepository = $this->createMock(PageRepositoryInterface::class);
        $this->pageFormatter = $this->createMock(PageFormatter::class);
        $this->runTracker = $this->createMock(RunTracker::class);

        $this->builder = new EventBuilder(
            $this->productCollectionFactory,
            $this->productRepository,
            $this->productFormatter,
            $this->configurableType,
            $this->createMock(PageCollectionFactory::class),
            $this->pageRepository,
            $this->pageFormatter,
            $this->createMock(LoggerInterface::class),
            $this->runTracker,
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
        // Disabled or Not Visible Individually in every enabled store view (e.g. its
        // visibility was just set to hidden): the formatter returns nothing.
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

    /**
     * Creating a configurable saves each new child and then the parent, so one
     * message (or several) holds the children and the parent. The family goes
     * out once, from the parent, not once more per child.
     */
    public function testFamilyIsSentOncePerMessageWhenChildrenComeWithTheirParent(): void
    {
        $products = [
            25 => $this->product(25, Status::STATUS_ENABLED),
            26 => $this->product(26, Status::STATUS_ENABLED),
            27 => $this->product(27, Status::STATUS_ENABLED),
        ];
        $this->productRepository->method('getById')->willReturnCallback(fn ($id) => $products[$id]);
        $this->configurableType->method('getParentIdsByChild')
            ->willReturnCallback(fn ($id) => $id === 27 ? [] : [27]);
        $this->runTracker->expects($this->never())->method('findWaitingLiveProductIds');
        $this->productFormatter->expects($this->once())->method('format')->with($products[27], true)
            ->willReturn($this->family(27, [25, 26], 'product.created'));

        $built = $this->builder->buildForLive('products', [25, 26, 27], true);

        $this->assertSame(
            ['product-27', 'variation-25', 'variation-26'],
            array_map(fn (array $e) => $e['data']['identification_number'], $built['events'])
        );
    }

    public function testChildWhoseParentIsStillWaitingInTheQueueIsLeftToTheParent(): void
    {
        $this->productRepository->method('getById')->willReturn($this->product(25, Status::STATUS_ENABLED));
        $this->configurableType->method('getParentIdsByChild')->willReturn([27]);
        $this->runTracker->expects($this->once())->method('findWaitingLiveProductIds')->with([27])->willReturn([27]);
        $this->productFormatter->expects($this->never())->method('format');

        $built = $this->builder->buildForLive('products', [25], true);

        $this->assertSame(['events' => [], 'failed' => []], $built);
    }

    /** A single edit of a variation sends its family, as before. */
    public function testChildEditedAloneSendsItsFamily(): void
    {
        $child = $this->product(25, Status::STATUS_ENABLED);
        $this->productRepository->method('getById')->willReturn($child);
        $this->configurableType->method('getParentIdsByChild')->willReturn([27]);
        $this->runTracker->method('findWaitingLiveProductIds')->willReturn([]);
        $this->productFormatter->expects($this->once())->method('format')->with($child)
            ->willReturn($this->family(27, [25, 26]));

        $built = $this->builder->buildForLive('products', [25], false);

        $this->assertCount(3, $built['events']);
    }

    public function testSiblingsInOneMessageSendTheirFamilyOnce(): void
    {
        $products = [
            25 => $this->product(25, Status::STATUS_ENABLED),
            26 => $this->product(26, Status::STATUS_ENABLED),
        ];
        $this->productRepository->method('getById')->willReturnCallback(fn ($id) => $products[$id]);
        $this->configurableType->method('getParentIdsByChild')->willReturn([27]);
        $this->runTracker->method('findWaitingLiveProductIds')->willReturn([]);
        $this->productFormatter->expects($this->once())->method('format')->willReturn($this->family(27, [25, 26]));

        $this->builder->buildForLive('products', [25, 26], false);
    }

    /** Only a disabled variation's own message sends its delete, so it is never skipped. */
    public function testDisabledChildIsProcessedEvenWhenItsParentIsWaiting(): void
    {
        $this->productRepository->method('getById')->willReturn($this->product(25, Status::STATUS_DISABLED));
        $this->configurableType->method('getParentIdsByChild')->willReturn([27]);
        $this->runTracker->expects($this->never())->method('findWaitingLiveProductIds');
        $this->productFormatter->method('format')->willReturn($this->family(27, [26]));

        $built = $this->builder->buildForLive('products', [25], false);

        $this->assertSame('variation-25', $built['events'][0]['data']['identification_number']);
        $this->assertSame('product.deleted', $built['events'][0]['type']);
    }

    public function testQueueReadErrorSendsTheFamily(): void
    {
        $this->productRepository->method('getById')->willReturn($this->product(25, Status::STATUS_ENABLED));
        $this->configurableType->method('getParentIdsByChild')->willReturn([27]);
        $this->runTracker->method('findWaitingLiveProductIds')->willThrowException(new \RuntimeException('db gone'));
        $this->productFormatter->expects($this->once())->method('format')->willReturn($this->family(27, [25]));

        $this->builder->buildForLive('products', [25], false);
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

    public function testProductsDeletedAfterTheirEventsWereBuiltAreFound(): void
    {
        $event = fn (string $type, string $id): array => ['type' => $type, 'data' => ['identification_number' => $id]];
        $this->productTableHas([7, 42], [7, 41, 42]);

        $this->assertSame([41], $this->builder->findDeletedProductIds([
            $event('product.updated', 'product-7'),
            $event('product.updated', 'variation-41'),
            $event('product.created', 'variation-42'),
            $event('product.deleted', 'variation-43'),
        ]));
    }

    /** Called deleted, it would be loaded, sent and looked up again without end. */
    public function testAProductAnExtensionHidesFromCollectionsIsNotDeleted(): void
    {
        $this->productTableHas([7], [7])->method('getAllIds')->willReturn([]);

        $this->assertSame([], $this->builder->findDeletedProductIds(
            [['type' => 'product.updated', 'data' => ['identification_number' => 'product-7']]]
        ));
    }

    private function productTableHas(array $found, array $asked): ProductCollection&MockObject
    {
        $rows = array_map(fn (int $id): array => ['entity_id' => (string) $id, 'sku' => "sku-$id"], $found);
        $resource = $this->createMock(ProductResource::class);
        $resource->expects($this->once())->method('getProductsSku')->with($asked)->willReturn($rows);
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('getEntity')->willReturn($resource);
        $this->productCollectionFactory->method('create')->willReturn($collection);

        return $collection;
    }

    public function testADeleteAloneNeedsNoLookup(): void
    {
        $this->productCollectionFactory->expects($this->never())->method('create');

        $this->assertSame([], $this->builder->findDeletedProductIds(
            [['type' => 'product.deleted', 'data' => ['identification_number' => 'product-43']]]
        ));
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

    public function testAnActivePageLeftOutOfEveryStoreViewIsDeleted(): void
    {
        // A 404 or "Enable Cookies" page, or one without text: an earlier
        // version sent it, so a save removes it from Emporiqa.
        $page = $this->createMock(Page::class);
        $page->method('isActive')->willReturn(true);
        $this->pageRepository->method('getById')->willReturn($page);
        $this->pageFormatter->method('format')->with($page)->willReturn([]);
        $this->pageFormatter->expects($this->once())->method('formatForDeletion')->with($page)
            ->willReturn([['type' => 'page.deleted', 'data' => ['identification_number' => 'page-1']]]);

        $built = $this->builder->buildForLive('pages', [1], false);

        $this->assertSame([['type' => 'page.deleted', 'data' => ['identification_number' => 'page-1']]], $built['events']);
        $this->assertSame([], $built['failed']);
    }

    public function testAPageThatFailedToFormatIsNotDeleted(): void
    {
        $page = $this->createMock(Page::class);
        $page->method('isActive')->willReturn(true);
        $this->pageRepository->method('getById')->willReturn($page);
        $errors = 0;
        $this->pageFormatter->method('getFormatErrorCount')->willReturnCallback(function () use (&$errors) {
            return $errors;
        });
        $this->pageFormatter->method('format')->willReturnCallback(function () use (&$errors) {
            $errors++;
            return [];
        });
        $this->pageFormatter->expects($this->never())->method('formatForDeletion');

        $built = $this->builder->buildForLive('pages', [1], false);

        $this->assertSame([], $built['events']);
        $this->assertArrayHasKey('page-1', $built['failed']);
    }

    /**
     * @param int[] $childIds
     * @return array<int, array<string, mixed>>
     */
    private function family(int $parentId, array $childIds, string $type = 'product.updated'): array
    {
        $events = [['type' => $type, 'data' => ['identification_number' => 'product-' . $parentId]]];
        foreach ($childIds as $childId) {
            $events[] = ['type' => $type, 'data' => ['identification_number' => 'variation-' . $childId]];
        }

        return $events;
    }

    private function product(int $id, int $status): Product&MockObject
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getStatus')->willReturn($status);

        return $product;
    }
}
