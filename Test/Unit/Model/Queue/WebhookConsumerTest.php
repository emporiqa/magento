<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Queue;

use Emporiqa\ChatAssistant\Model\Queue\WebhookConsumer;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\EventSender;
use Emporiqa\ChatAssistant\Model\Sync\MessageProcessor;
use Emporiqa\ChatAssistant\Model\Sync\SendReport;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebhookConsumerTest extends TestCase
{
    private const NOW = 1_000_000;

    private WebhookConsumer $consumer;
    private EventSender&MockObject $eventSender;
    private WebhookPublisher&MockObject $webhookPublisher;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->eventSender = $this->createMock(EventSender::class);
        $this->webhookPublisher = $this->createMock(WebhookPublisher::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(self::NOW);

        $this->consumer = new WebhookConsumer(
            $this->eventSender,
            $this->webhookPublisher,
            $this->logger,
            $clock,
        );
    }

    public function testSendsLegacyEventListDecodedAsObjects(): void
    {
        $events = [
            ['type' => 'product.deleted', 'data' => ['identification_number' => 'product-1', 'attributes' => (object) []]],
        ];

        // Decoded as objects so `{}` stays an object on the way back out.
        $expected = json_decode(json_encode($events), false);

        $this->eventSender->expects($this->once())
            ->method('send')
            ->with($expected, $this->greaterThan(0), 0)
            ->willReturn($this->report(SendReport::DELIVERED));
        $this->webhookPublisher->expects($this->never())->method('publishOrFail');

        $this->consumer->process(json_encode($events));
    }

    public function testReadsAttemptFromWrappedMessage(): void
    {
        $message = json_encode([
            'attempt' => 2,
            'events' => [['type' => 'product.deleted', 'data' => ['identification_number' => 'product-1']]],
        ]);

        $this->eventSender->expects($this->once())
            ->method('send')
            ->with($this->isType('array'), $this->greaterThan(0), 2)
            ->willReturn($this->report(SendReport::DELIVERED));

        $this->consumer->process($message);
    }

    public function testThrottledRequeuesWithoutCountingAnAttempt(): void
    {
        $this->eventSender->method('send')->willReturn($this->report(SendReport::THROTTLED));
        $this->webhookPublisher->expects($this->once())
            ->method('publishOrFail')
            ->with($this->isType('array'), 0, 0);

        $this->consumer->process($this->singleEventMessage());
    }

    public function testTemporaryFailureRequeuesWithNextAttempt(): void
    {
        $this->eventSender->method('send')->willReturn($this->report(SendReport::FAILED, 'HTTP 502'));
        $this->webhookPublisher->expects($this->once())
            ->method('publishOrFail')
            ->with($this->isType('array'), 1, self::NOW);

        $this->consumer->process($this->singleEventMessage());
    }

    public function testKeepsRetryingAShortOutageEvenAfterMaxAttempts(): void
    {
        $message = json_encode([
            'attempt' => MessageProcessor::MAX_ATTEMPTS + 3,
            'since' => self::NOW - 60,
            'events' => [['type' => 'product.deleted', 'data' => ['identification_number' => 'product-1']]],
        ]);

        $this->eventSender->method('send')->willReturn($this->report(SendReport::FAILED, 'HTTP 502'));
        $this->webhookPublisher->expects($this->once())
            ->method('publishOrFail')
            ->with($this->isType('array'), MessageProcessor::MAX_ATTEMPTS + 4, self::NOW - 60);

        $this->consumer->process($message);
    }

    public function testGivesUpAfterMaxAttemptsOverTheFailureWindow(): void
    {
        $message = json_encode([
            'attempt' => MessageProcessor::MAX_ATTEMPTS - 1,
            'since' => self::NOW - MessageProcessor::FAILURE_WINDOW_SECONDS,
            'events' => [['type' => 'product.deleted', 'data' => ['identification_number' => 'product-1']]],
        ]);

        $this->eventSender->method('send')->willReturn($this->report(SendReport::FAILED, 'HTTP 502'));
        $this->webhookPublisher->expects($this->never())->method('publishOrFail');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 502');

        $this->consumer->process($message);
    }

    public function testFatalErrorThrowsSoTheMessageIsKeptAsFailed(): void
    {
        $this->eventSender->method('send')->willReturn($this->report(SendReport::FATAL, 'HTTP 401: bad signature'));
        $this->webhookPublisher->expects($this->never())->method('publishOrFail');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 401');

        $this->consumer->process($this->singleEventMessage());
    }

    public function testRejectedEventsThrow(): void
    {
        $report = $this->report(SendReport::DELIVERED);
        $report->reject('product-1', 'Validation failed');
        $this->eventSender->method('send')->willReturn($report);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('product-1');

        $this->consumer->process($this->singleEventMessage());
    }

    public function testInvalidJsonLogsErrorAndReturns(): void
    {
        $this->eventSender->expects($this->never())->method('send');
        $this->logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Failed to decode'), $this->isType('array'));

        $this->consumer->process('not valid json {{{');
    }

    public function testEmptyOrUnexpectedPayloadSkipsSending(): void
    {
        $this->eventSender->expects($this->never())->method('send');

        $this->consumer->process('[]');
        $this->consumer->process('"just a string"');
        $this->consumer->process('{"foo": "bar"}');
    }

    private function singleEventMessage(): string
    {
        return json_encode([['type' => 'product.deleted', 'data' => ['identification_number' => 'product-1']]]);
    }

    private function report(string $outcome, ?string $error = null): SendReport
    {
        $report = new SendReport();
        $report->setOutcome($outcome, $error);

        return $report;
    }
}
