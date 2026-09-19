<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Sync\MessageProcessor;
use Emporiqa\ChatAssistant\Model\Sync\QueueDrainer;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Framework\MessageQueue\EnvelopeInterface;
use Magento\Framework\MessageQueue\MessageEncoder;
use Magento\Framework\MessageQueue\QueueInterface;
use Magento\Framework\MessageQueue\QueueRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class QueueDrainerTest extends TestCase
{
    private QueueDrainer $drainer;
    private QueueInterface&MockObject $queue;
    private MessageProcessor&MockObject $processor;

    protected function setUp(): void
    {
        $this->queue = $this->createMock(QueueInterface::class);
        $queueRepository = $this->createMock(QueueRepository::class);
        $queueRepository->method('get')->with('db', 'emporiqa.sync.full.queue')->willReturn($this->queue);

        $encoder = $this->createMock(MessageEncoder::class);
        $encoder->method('decode')->willReturnCallback(fn (string $topic, string $body) => json_decode($body, true));

        $this->processor = $this->createMock(MessageProcessor::class);

        $this->drainer = new QueueDrainer($queueRepository, $encoder, $this->processor);
    }

    public function testNothingWaiting(): void
    {
        $this->queue->method('dequeue')->willReturn(null);
        $this->processor->expects($this->never())->method('process');

        $this->assertFalse($this->drainer->processOne('emporiqa.sync.full.queue', 20, 2)['processed']);
    }

    public function testProcessesAndAcknowledges(): void
    {
        $envelope = $this->envelope(SyncMessage::chunk('products', 'products-a', 1, [1])->toString());
        $this->queue->method('dequeue')->willReturn($envelope);
        $this->processor->expects($this->once())->method('process')->willReturn(45);
        $this->queue->expects($this->once())->method('acknowledge')->with($envelope);
        $this->queue->expects($this->never())->method('reject');

        $result = $this->drainer->processOne('emporiqa.sync.full.queue', 20, 2);

        $this->assertTrue($result['processed']);
        $this->assertSame(45, $result['retry_after']);
    }

    public function testFailureRejectsSoTheMessageIsKeptAsAnError(): void
    {
        $envelope = $this->envelope(SyncMessage::chunk('products', 'products-a', 1, [1])->toString());
        $this->queue->method('dequeue')->willReturn($envelope);
        $this->processor->method('process')->willThrowException(new \RuntimeException('chunk failed'));
        $this->queue->expects($this->never())->method('acknowledge');
        $this->queue->expects($this->once())->method('reject')->with($envelope, false, 'chunk failed');

        $result = $this->drainer->processOne('emporiqa.sync.full.queue', 20, 2);

        $this->assertSame('chunk failed', $result['error']);
    }

    private function envelope(string $message): EnvelopeInterface
    {
        $envelope = $this->createMock(EnvelopeInterface::class);
        $envelope->method('getBody')->willReturn(json_encode($message));
        $envelope->method('getProperties')->willReturn(['topic_name' => 'emporiqa.sync.full']);

        return $envelope;
    }
}
