<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Queue;

use Emporiqa\ChatAssistant\Model\Queue\WebhookConsumer;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebhookConsumerTest extends TestCase
{
    private WebhookConsumer $consumer;
    private WebhookClient&MockObject $webhookClient;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->webhookClient = $this->createMock(WebhookClient::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->consumer = new WebhookConsumer(
            $this->webhookClient,
            $this->logger,
        );
    }

    public function testProcessSuccessfulDelivery(): void
    {
        $events = [
            ['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']],
        ];

        // Consumer decodes with associative=false to preserve empty objects `{}`
        // (see 1.0.1 fix), so events reach the client as stdClass instances.
        $expected = json_decode(json_encode($events), false);

        $this->webhookClient->expects($this->once())
            ->method('sendBatchEvents')
            ->with($expected)
            ->willReturn(true);

        $this->logger->expects($this->never())->method('error');

        $this->consumer->process(json_encode($events));
    }

    public function testProcessFailedDeliveryThrowsForRetry(): void
    {
        $events = [
            ['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']],
            ['type' => 'product.updated', 'data' => ['identification_number' => 'product-2']],
        ];

        $this->webhookClient->expects($this->once())
            ->method('sendBatchEvents')
            ->willReturn(false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('2 queued events');

        $this->consumer->process(json_encode($events));
    }

    public function testProcessInvalidJsonLogsErrorAndReturns(): void
    {
        $this->webhookClient->expects($this->never())->method('sendBatchEvents');

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('Failed to decode'),
                $this->isType('array')
            );

        $this->consumer->process('not valid json {{{');
    }

    public function testProcessEmptyArraySkipsSending(): void
    {
        $this->webhookClient->expects($this->never())->method('sendBatchEvents');
        $this->logger->expects($this->never())->method('error');

        $this->consumer->process(json_encode([]));
    }

    public function testProcessNonArrayJsonSkipsSending(): void
    {
        $this->webhookClient->expects($this->never())->method('sendBatchEvents');
        $this->logger->expects($this->never())->method('error');

        $this->consumer->process(json_encode('just a string'));
    }
}
