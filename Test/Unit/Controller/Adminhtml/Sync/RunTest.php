<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Controller\Adminhtml\Sync;

use Emporiqa\ChatAssistant\Controller\Adminhtml\Sync\Run;
use Emporiqa\ChatAssistant\Model\Sync\FullSyncService;
use Emporiqa\ChatAssistant\Model\Sync\QueueDrainer;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RunTest extends TestCase
{
    private Run $controller;
    private FullSyncService&MockObject $fullSyncService;
    private QueueDrainer&MockObject $queueDrainer;

    /** @var array<string, mixed> */
    private array $requestParams = [];

    /** @var array<string, mixed> */
    private array $response = [];

    protected function setUp(): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn (string $key, $default = null) => $this->requestParams[$key] ?? $default
        );

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnCallback(function (array $data) use ($json) {
            $this->response = $data;
            return $json;
        });
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);

        $this->fullSyncService = $this->createMock(FullSyncService::class);
        $this->queueDrainer = $this->createMock(QueueDrainer::class);

        $this->controller = new Run($context, $this->fullSyncService, $this->queueDrainer, $jsonFactory);
    }

    public function testStartQueuesTheSync(): void
    {
        $this->requestParams = ['step' => 'start', 'entity' => 'products'];
        $this->fullSyncService->expects($this->once())
            ->method('start')
            ->with('products')
            ->willReturn(['status' => 'running', 'chunks' => 3]);

        $this->controller->execute();

        $this->assertTrue($this->response['success']);
        $this->assertSame('running', $this->response['status']['status']);
    }

    public function testStartFailureIsReportedNotThrown(): void
    {
        $this->requestParams = ['step' => 'start', 'entity' => 'pages'];
        $this->fullSyncService->method('start')->willThrowException(
            new LocalizedException(__('A page sync is already running.'))
        );

        $this->controller->execute();

        $this->assertFalse($this->response['success']);
        $this->assertStringContainsString('already running', $this->response['error']);
    }

    public function testStatusWithDrainProcessesOneQueuedChunk(): void
    {
        $this->requestParams = ['step' => 'status', 'entity' => 'products', 'drain' => '1'];
        $this->queueDrainer->expects($this->once())
            ->method('processOne')
            ->with(RunTracker::FULL_QUEUE, $this->lessThanOrEqual(30), $this->anything())
            ->willReturn(['processed' => true, 'retry_after' => 60, 'error' => null]);
        $this->fullSyncService->method('getStatus')->willReturn(['status' => 'running']);

        $this->controller->execute();

        $this->assertTrue($this->response['processed']);
        $this->assertSame(60, $this->response['retry_after']);
    }

    public function testStatusWithoutDrainOnlyReports(): void
    {
        $this->requestParams = ['step' => 'status', 'entity' => 'products'];
        $this->queueDrainer->expects($this->never())->method('processOne');
        $this->fullSyncService->method('getStatus')->willReturn(['status' => 'completed']);

        $this->controller->execute();

        $this->assertSame('completed', $this->response['status']['status']);
    }

    public function testCancel(): void
    {
        $this->requestParams = ['step' => 'cancel', 'entity' => 'products'];
        $this->fullSyncService->expects($this->once())->method('cancel')->with('products')
            ->willReturn(['status' => 'cancelled']);

        $this->controller->execute();

        $this->assertSame('cancelled', $this->response['status']['status']);
    }

    public function testRejectsUnknownEntity(): void
    {
        $this->requestParams = ['step' => 'start', 'entity' => 'orders'];
        $this->fullSyncService->expects($this->never())->method('start');

        $this->controller->execute();

        $this->assertFalse($this->response['success']);
    }
}
