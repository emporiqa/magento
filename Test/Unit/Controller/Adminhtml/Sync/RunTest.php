<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Controller\Adminhtml\Sync;

use Emporiqa\ChatAssistant\Controller\Adminhtml\Sync\Run;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Backend\App\Action\Context;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Locks in the sync.complete data-loss guard: completing a session tells
 * Emporiqa to delete every item not seen during the session, so the
 * controller must refuse to finalize a session with failed batches (or
 * with nothing synced) — even if the driving JS asks it to.
 */
class RunTest extends TestCase
{
    private Run $controller;
    private WebhookClient&MockObject $webhookClient;
    private ProductFormatter&MockObject $productFormatter;
    private ProductCollectionFactory&MockObject $productCollectionFactory;

    /** @var array<string, mixed> */
    private array $requestParams = [];

    /** @var array<int, array<string, mixed>> */
    private array $responses = [];

    protected function setUp(): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn (string $key, $default = null) => $this->requestParams[$key] ?? $default
        );

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);

        $config = $this->createMock(Config::class);
        $config->method('getBatchSize')->willReturn(100);

        $this->webhookClient = $this->createMock(WebhookClient::class);
        $this->productFormatter = $this->createMock(ProductFormatter::class);
        $this->productCollectionFactory = $this->createMock(ProductCollectionFactory::class);

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnCallback(function (array $data) use ($json) {
            $this->responses[] = $data;
            return $json;
        });
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);

        // In-memory cache so batch and complete steps share session counters
        // the way separate HTTP requests share the real cache backend.
        $cache = new class implements CacheInterface {
            /** @var array<string, string> */
            private array $storage = [];

            public function getFrontend()
            {
                return null;
            }

            public function load($identifier)
            {
                return $this->storage[$identifier] ?? false;
            }

            public function save($data, $identifier, $tags = [], $lifeTime = null)
            {
                $this->storage[$identifier] = $data;
                return true;
            }

            public function remove($identifier)
            {
                unset($this->storage[$identifier]);
                return true;
            }

            public function clean($tags = [])
            {
                $this->storage = [];
                return true;
            }
        };

        $this->controller = new Run(
            $context,
            $config,
            $this->webhookClient,
            $this->productFormatter,
            $this->createMock(PageFormatter::class),
            $this->productCollectionFactory,
            $this->createMock(PageCollectionFactory::class),
            $jsonFactory,
            $cache,
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function runStep(array $params): array
    {
        $this->requestParams = $params;
        $this->controller->execute();
        return end($this->responses) ?: [];
    }

    private function givenOneProductBatch(): void
    {
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('getIterator')->willReturn(
            new \ArrayIterator([$this->createMock(Product::class)])
        );
        $this->productCollectionFactory->method('create')->willReturn($collection);
        $this->productFormatter->method('format')->willReturn([
            ['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']],
        ]);
    }

    public function testCompleteIsSkippedAfterFailedBatch(): void
    {
        $this->givenOneProductBatch();
        $this->webhookClient->method('sendBatchEvents')->willReturn(false);
        $this->webhookClient->expects($this->never())->method('completeSyncSession');

        $batch = $this->runStep([
            'step' => 'batch',
            'entity' => 'products',
            'session_id' => 'products-abc',
            'offset' => 0,
        ]);
        $this->assertFalse($batch['success']);

        $complete = $this->runStep([
            'step' => 'complete',
            'entity' => 'products',
            'session_id' => 'products-abc',
        ]);
        $this->assertFalse($complete['success']);
        $this->assertTrue($complete['completion_skipped']);
        $this->assertStringContainsString('NOT removed from Emporiqa', $complete['error']);
    }

    public function testCompleteIsSentWhenAllBatchesSucceeded(): void
    {
        $this->givenOneProductBatch();
        $this->webhookClient->method('sendBatchEvents')->willReturn(true);
        $this->webhookClient->expects($this->once())->method('completeSyncSession')
            ->with('products-abc', 'products')
            ->willReturn(true);

        $this->runStep([
            'step' => 'batch',
            'entity' => 'products',
            'session_id' => 'products-abc',
            'offset' => 0,
        ]);
        $complete = $this->runStep([
            'step' => 'complete',
            'entity' => 'products',
            'session_id' => 'products-abc',
        ]);
        $this->assertTrue($complete['success']);
    }

    public function testCompleteIsSkippedWhenNothingWasSynced(): void
    {
        $this->webhookClient->expects($this->never())->method('completeSyncSession');

        $complete = $this->runStep([
            'step' => 'complete',
            'entity' => 'products',
            'session_id' => 'products-abc',
        ]);
        $this->assertFalse($complete['success']);
        $this->assertTrue($complete['completion_skipped']);
    }

    public function testCompleteWithoutSessionOnlyReleasesLock(): void
    {
        $this->webhookClient->expects($this->never())->method('completeSyncSession');

        $complete = $this->runStep(['step' => 'complete', 'entity' => 'products']);
        $this->assertTrue($complete['success']);
    }

    public function testExceptionDuringBatchCountsAsFailedBatch(): void
    {
        $this->givenOneProductBatch();
        $this->webhookClient->method('sendBatchEvents')
            ->willThrowException(new \RuntimeException('formatter exploded'));
        $this->webhookClient->expects($this->never())->method('completeSyncSession');

        $this->runStep([
            'step' => 'batch',
            'entity' => 'products',
            'session_id' => 'products-abc',
            'offset' => 0,
        ]);
        $complete = $this->runStep([
            'step' => 'complete',
            'entity' => 'products',
            'session_id' => 'products-abc',
        ]);
        $this->assertFalse($complete['success']);
        $this->assertTrue($complete['completion_skipped']);
    }
}
