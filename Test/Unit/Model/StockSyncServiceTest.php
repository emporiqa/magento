<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\ProductSyncRegistry;
use Emporiqa\ChatAssistant\Model\Queue\StockSyncPublisher;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Emporiqa\ChatAssistant\Model\StockSyncService;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StockSyncServiceTest extends TestCase
{
    private StockSyncService $service;
    private Config&MockObject $config;
    private ProductRepositoryInterface&MockObject $productRepository;
    private ProductFormatter&MockObject $productFormatter;
    private WebhookPublisher&MockObject $webhookPublisher;
    private StockSyncPublisher&MockObject $stockSyncPublisher;
    private Configurable&MockObject $configurableType;
    private LoggerInterface&MockObject $logger;
    private ProductSyncRegistry $syncRegistry;
    private CompositeParents&MockObject $compositeParents;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->productFormatter = $this->createMock(ProductFormatter::class);
        $this->webhookPublisher = $this->createMock(WebhookPublisher::class);
        $this->stockSyncPublisher = $this->createMock(StockSyncPublisher::class);
        $this->configurableType = $this->createMock(Configurable::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->syncRegistry = new ProductSyncRegistry();
        $this->compositeParents = $this->createMock(CompositeParents::class);

        $this->service = new StockSyncService(
            $this->config,
            $this->productRepository,
            $this->productFormatter,
            $this->webhookPublisher,
            $this->stockSyncPublisher,
            $this->configurableType,
            $this->logger,
            $this->syncRegistry,
            $this->compositeParents,
        );
    }

    // --- syncByProductIds (immediate) ---

    public function testSyncSkipsWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->syncByProductIds([1]);
    }

    public function testSyncSkipsWhenProductSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(false);
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->syncByProductIds([1]);
    }

    public function testSyncSkipsEmptyProductIds(): void
    {
        $this->enableSync();
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->syncByProductIds([]);
    }

    public function testSyncsProductById(): void
    {
        $this->enableSync();

        $product = $this->createProductMock(42, Status::STATUS_ENABLED);
        $this->productRepository->method('getById')->with(42)->willReturn($product);

        $events = [['type' => 'product.updated', 'data' => ['identification_number' => 'product-42']]];
        $this->productFormatter->method('format')->with($product, false)->willReturn($events);
        $this->configurableType->method('getParentIdsByChild')->with(42)->willReturn([]);

        $this->webhookPublisher->expects($this->once())->method('publish')->with($events);

        $this->service->syncByProductIds([42]);
    }

    public function testSyncSkipsDisabledProduct(): void
    {
        $this->enableSync();

        $product = $this->createProductMock(7, Status::STATUS_DISABLED);
        $this->productRepository->method('getById')->with(7)->willReturn($product);

        $this->productFormatter->expects($this->never())->method('format');
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->syncByProductIds([7]);
    }

    public function testSyncsConfigurableParent(): void
    {
        $this->enableSync();

        $child = $this->createProductMock(5, Status::STATUS_ENABLED);
        $parent = $this->createProductMock(3, Status::STATUS_ENABLED);

        $this->productRepository->method('getById')
            ->willReturnMap([
                [5, false, null, false, $child],
                [3, false, null, false, $parent],
            ]);

        $childEvents = [['type' => 'product.updated', 'data' => ['identification_number' => 'product-5']]];
        $parentEvents = [['type' => 'product.updated', 'data' => ['identification_number' => 'product-3']]];

        $this->productFormatter->method('format')
            ->willReturnMap([
                [$child, false, $childEvents],
                [$parent, false, $parentEvents],
            ]);

        $this->configurableType->method('getParentIdsByChild')->with(5)->willReturn([3]);

        $this->webhookPublisher->expects($this->once())
            ->method('publish')
            ->with(array_merge($childEvents, $parentEvents));

        $this->service->syncByProductIds([5]);
    }

    public function testDeduplicatesProductIds(): void
    {
        $this->enableSync();

        $product = $this->createProductMock(10, Status::STATUS_ENABLED);

        $this->productRepository->expects($this->once())
            ->method('getById')
            ->with(10)
            ->willReturn($product);

        $this->productFormatter->method('format')->willReturn([['type' => 'product.updated', 'data' => []]]);
        $this->configurableType->method('getParentIdsByChild')->willReturn([]);

        $this->service->syncByProductIds([10, 10, 10]);
    }

    public function testDeduplicatesParentAcrossMultipleChildren(): void
    {
        $this->enableSync();

        $child1 = $this->createProductMock(5, Status::STATUS_ENABLED);
        $child2 = $this->createProductMock(6, Status::STATUS_ENABLED);
        $parent = $this->createProductMock(3, Status::STATUS_ENABLED);

        $this->productRepository->method('getById')
            ->willReturnMap([
                [5, false, null, false, $child1],
                [6, false, null, false, $child2],
                [3, false, null, false, $parent],
            ]);

        $this->productFormatter->method('format')->willReturn([['type' => 'product.updated', 'data' => []]]);

        $this->configurableType->method('getParentIdsByChild')
            ->willReturnMap([
                [5, [3]],
                [6, [3]],
            ]);

        // child1 + parent + child2 = 3 calls (parent not re-formatted for child2)
        $this->productFormatter->expects($this->exactly(3))->method('format');

        $this->service->syncByProductIds([5, 6]);
    }

    public function testLogsErrorOnProductLoadFailure(): void
    {
        $this->enableSync();

        $this->productRepository->method('getById')
            ->willThrowException(new NoSuchEntityException());

        $this->logger->expects($this->once())->method('error');
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->syncByProductIds([99]);
    }

    // --- deferSyncByProductIds ---

    public function testDeferPublishesProductIdsToQueue(): void
    {
        $this->enableSync();

        $this->stockSyncPublisher->expects($this->once())
            ->method('publish')
            ->with([5, 10]);

        // Should NOT call the webhook publisher directly
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->deferSyncByProductIds([5, 10]);
    }

    public function testDeferSkipsWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->stockSyncPublisher->expects($this->never())->method('publish');

        $this->service->deferSyncByProductIds([1]);
    }

    public function testDeferDeduplicatesIds(): void
    {
        $this->enableSync();

        $this->stockSyncPublisher->expects($this->once())
            ->method('publish')
            ->with([5]);

        $this->service->deferSyncByProductIds([5, 5, 5]);
    }

    /**
     * During a stock item's save Magento still sells from the old amount, so nothing may be read or sent yet.
     */
    public function testASavedStockItemIsQueuedNotReadAtOnce(): void
    {
        $this->enableSync();
        $this->productRepository->expects($this->never())->method('getById');
        $this->webhookPublisher->expects($this->never())->method('publish');
        $this->stockSyncPublisher->expects($this->once())->method('publish')->with([5]);

        $this->service->deferSyncAfterStockSave(5);
    }

    public function testAStockItemSavedWithItsProductIsNotQueued(): void
    {
        $this->enableSync();
        $this->syncRegistry->markFullySynced(5);
        $this->stockSyncPublisher->expects($this->never())->method('publish');

        $this->service->deferSyncAfterStockSave(5);
    }

    // --- syncBySkus ---

    public function testSyncBySkusResolvesAndSyncs(): void
    {
        $this->enableSync();

        $product = $this->createProductMock(20, Status::STATUS_ENABLED);
        $this->productRepository->method('get')->with('TEST-SKU')->willReturn($product);
        $this->productRepository->method('getById')->with(20)->willReturn($product);

        $this->productFormatter->method('format')->willReturn([['type' => 'product.updated', 'data' => []]]);
        $this->configurableType->method('getParentIdsByChild')->willReturn([]);

        $this->webhookPublisher->expects($this->once())->method('publish');

        $this->service->syncBySkus(['TEST-SKU']);
    }

    public function testSyncBySkusLogsErrorOnNotFound(): void
    {
        $this->enableSync();

        $this->productRepository->method('get')
            ->willThrowException(new NoSuchEntityException());

        $this->logger->expects($this->once())->method('error');
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->syncBySkus(['NOPE']);
    }

    // --- syncAvailabilityByProductIds (lightweight) ---

    public function testAvailabilitySkipsWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->syncAvailabilityByProductIds([1]);
    }

    public function testAvailabilityEmitsLightweightEvent(): void
    {
        $this->enableSync();

        $product = $this->createProductMock(42, Status::STATUS_ENABLED);
        $this->productRepository->method('getById')->with(42)->willReturn($product);

        $events = [[
            'type' => 'product.availability',
            'data' => [
                'identification_number' => 'product-42',
                'sku' => 'SKU-42',
                'availability_statuses' => ['base' => 'available'],
                'stock_quantities' => ['base' => 7],
            ],
        ]];
        $this->productFormatter->method('formatAvailability')->with($product)->willReturn($events);
        $this->configurableType->method('getParentIdsByChild')->with(42)->willReturn([]);

        // Full format() must never be called on the lightweight path
        $this->productFormatter->expects($this->never())->method('format');
        $this->webhookPublisher->expects($this->once())->method('publish')->with($events);

        $this->service->syncAvailabilityByProductIds([42]);
    }

    public function testAvailabilitySkipsProductAlreadyFullySynced(): void
    {
        $this->enableSync();

        // Simulate ProductSaveObserver having queued a full update this request
        $this->syncRegistry->markFullySynced(42);

        $this->productRepository->expects($this->never())->method('getById');
        $this->productFormatter->expects($this->never())->method('formatAvailability');
        $this->webhookPublisher->expects($this->never())->method('publish');

        $this->service->syncAvailabilityByProductIds([42]);
    }

    public function testAvailabilityDoesNotReEmitConfigurableParent(): void
    {
        $this->enableSync();

        $child = $this->createProductMock(5, Status::STATUS_ENABLED);
        $this->productRepository->method('getById')->with(5)->willReturn($child);

        $childEvents = [['type' => 'product.availability', 'data' => ['identification_number' => 'variation-5']]];
        $this->productFormatter->method('formatAvailability')->with($child)->willReturn($childEvents);

        // A stock-only change must NOT re-emit the configurable parent: Emporiqa
        // derives the parent's aggregate availability/stock on-demand from its
        // children at read time, so the child event alone is sufficient.
        $this->configurableType->expects($this->never())->method('getParentIdsByChild');

        $this->webhookPublisher->expects($this->once())
            ->method('publish')
            ->with($childEvents);

        $this->service->syncAvailabilityByProductIds([5]);
    }

    public function testAvailabilityBySkusResolvesAndEmits(): void
    {
        $this->enableSync();

        $product = $this->createProductMock(20, Status::STATUS_ENABLED);
        $this->productRepository->method('get')->with('TEST-SKU')->willReturn($product);
        $this->productRepository->method('getById')->with(20)->willReturn($product);

        $this->productFormatter->method('formatAvailability')
            ->willReturn([['type' => 'product.availability', 'data' => []]]);
        $this->configurableType->method('getParentIdsByChild')->willReturn([]);

        $this->webhookPublisher->expects($this->once())->method('publish');

        $this->service->syncAvailabilityBySkus(['TEST-SKU']);
    }

    public function testAChildsStockChangeQueuesItsBundleAndGroupedParents(): void
    {
        $this->enableSync();
        $child = $this->createProductMock(5, Status::STATUS_ENABLED);
        $this->productRepository->method('getById')->with(5)->willReturn($child);
        $this->productFormatter->method('formatAvailability')->willReturn([['type' => 'product.availability', 'data' => []]]);
        $this->compositeParents->method('ofChildren')->with([5])->willReturn([30, 31]);

        // Deferred: the parents' stock status is re-indexed after this save.
        $this->stockSyncPublisher->expects($this->once())->method('publish')->with([30, 31]);

        $this->service->syncAvailabilityByProductIds([5]);
    }

    /** Its own message sends them in full after it (MessageProcessorTest); here they would go out twice. */
    public function testAPartSavedInFullLeavesItsParentsToItsOwnMessage(): void
    {
        $this->enableSync();
        $this->syncRegistry->markFullySynced(5);
        $this->compositeParents->method('ofChildren')->willReturnCallback(
            fn (array $ids) => in_array(5, $ids, true) ? [30] : []
        );
        $this->webhookPublisher->expects($this->never())->method('publish');
        $this->stockSyncPublisher->expects($this->never())->method('publish');

        $this->service->syncAvailabilityByProductIds([5]);
        $this->service->deferSyncAfterStockSave(5);
    }

    public function testAMsiSourceItemSaveQueuesCompositeParentsOnce(): void
    {
        $this->enableSync();
        $a = $this->createProductMock(5, Status::STATUS_ENABLED);
        $b = $this->createProductMock(6, Status::STATUS_ENABLED);
        $this->productRepository->method('get')->willReturnMap([['A', false, null, false, $a], ['B', false, null, false, $b]]);
        $this->productRepository->method('getById')->willReturnMap([[5, false, null, false, $a], [6, false, null, false, $b]]);
        $this->productFormatter->method('formatAvailability')->willReturn([]);
        // Both children belong to bundle 30; 6 is also in grouped 31.
        $this->compositeParents->method('ofChildren')->with([5, 6])->willReturn([30, 31]);

        $this->stockSyncPublisher->expects($this->once())->method('publish')->with([30, 31]);

        $this->service->syncAvailabilityBySkus(['A', 'B']);
    }

    public function testNoCompositeParentQueuesNothing(): void
    {
        $this->enableSync();
        $this->compositeParents->method('ofChildren')->willReturn([]);

        $this->stockSyncPublisher->expects($this->never())->method('publish');

        $this->service->syncAvailabilityByProductIds([5]);
    }

    public function testAParentInTheSameBatchIsNotQueuedAgain(): void
    {
        $this->enableSync();
        $this->compositeParents->method('ofChildren')->with([5, 30])->willReturn([30]);

        $this->stockSyncPublisher->expects($this->never())->method('publish');

        $this->service->syncAvailabilityByProductIds([5, 30]);
    }

    private function enableSync(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
    }

    private function createProductMock(int $id, int $status): Product&MockObject
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getStatus')->willReturn($status);
        return $product;
    }
}
