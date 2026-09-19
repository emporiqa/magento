<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\DeliveryResult;
use Emporiqa\ChatAssistant\Model\Sync\EventSender;
use Emporiqa\ChatAssistant\Model\Sync\SendReport;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class EventSenderTest extends TestCase
{
    private EventSender $sender;
    private WebhookClient&MockObject $webhookClient;
    private Clock $clock;

    /** @var int[] */
    private array $sleeps = [];

    /** @var array<int, int> Size of each delivered request */
    private array $requestSizes = [];

    protected function setUp(): void
    {
        $this->webhookClient = $this->createMock(WebhookClient::class);

        $config = $this->createMock(Config::class);
        $config->method('getBatchSize')->willReturn(2);

        $sleeps = &$this->sleeps;
        $this->clock = new class ($sleeps) extends Clock {
            private int $now = 1000;

            /** @param int[] $sleeps */
            public function __construct(private array &$sleeps)
            {
            }

            public function now(): int
            {
                return $this->now;
            }

            public function sleep(int $seconds): void
            {
                $this->sleeps[] = $seconds;
                $this->now += $seconds;
            }
        };

        $this->sender = new EventSender($this->webhookClient, $config, $this->clock);
    }

    public function testSendsInConfiguredBatches(): void
    {
        $this->respondWith([new DeliveryResult(DeliveryResult::OK, 200)]);

        $report = $this->sender->send($this->events(5), 60);

        $this->assertSame(SendReport::DELIVERED, $report->getOutcome());
        $this->assertSame(5, $report->getSent());
        $this->assertSame([2, 2, 1], $this->requestSizes);
    }

    public function testWaitsAsLongAsEmporiqaAsksWhenThrottled(): void
    {
        $this->respondWith([
            new DeliveryResult(DeliveryResult::THROTTLED, 429, 60),
            new DeliveryResult(DeliveryResult::OK, 200),
        ]);

        $report = $this->sender->send($this->events(1), 600);

        $this->assertTrue($report->isDelivered());
        $this->assertSame([60], $this->sleeps);
    }

    public function testStopsWhenBackOffWouldExceedTheBudget(): void
    {
        $this->respondWith([new DeliveryResult(DeliveryResult::THROTTLED, 429, 60, 'HTTP 429')]);

        $report = $this->sender->send($this->events(1), 20);

        $this->assertSame(SendReport::THROTTLED, $report->getOutcome());
        $this->assertSame(60, $report->getRetryAfter());
        $this->assertSame([], $this->sleeps);
    }

    public function testRetriesServerErrorsThenGivesUp(): void
    {
        $this->respondWith([new DeliveryResult(DeliveryResult::TRANSIENT, 502, null, 'HTTP 502')]);

        $report = $this->sender->send($this->events(1), 600);

        $this->assertSame(SendReport::FAILED, $report->getOutcome());
        $this->assertSame('HTTP 502', $report->getError());
        $this->assertSame([5, 15, 30], $this->sleeps);
    }

    public function testBackOffGrowsWithAttempt(): void
    {
        $this->respondWith([
            new DeliveryResult(DeliveryResult::TRANSIENT, 502),
            new DeliveryResult(DeliveryResult::OK, 200),
        ]);

        $this->sender->send($this->events(1), 600, 2);

        $this->assertSame([20], $this->sleeps);
    }

    public function testDropsOnlyTheEventsEmporiqaRejected(): void
    {
        $this->respondWith([
            new DeliveryResult(DeliveryResult::INVALID, 400, null, 'Validation failed', [1 => '["bad name"]']),
            new DeliveryResult(DeliveryResult::OK, 200),
        ]);

        $report = $this->sender->send($this->events(2), 60);

        $this->assertTrue($report->isDelivered());
        $this->assertSame(['product-2' => '["bad name"]'], $report->getRejected());
        $this->assertSame([2, 1], $this->requestSizes);
        $this->assertSame(1, $report->getSent());
    }

    public function testSplitsBatchToIsolateAnUnidentifiedBadEvent(): void
    {
        $this->webhookClient->method('deliver')->willReturnCallback(function (array $batch): DeliveryResult {
            $this->requestSizes[] = count($batch);
            foreach ($batch as $event) {
                if ($event['data']['identification_number'] === 'product-2') {
                    return new DeliveryResult(DeliveryResult::INVALID, 400, null, 'Bad payload');
                }
            }
            return new DeliveryResult(DeliveryResult::OK, 200);
        });

        $report = $this->sender->send($this->events(2), 60);

        $this->assertTrue($report->isDelivered());
        $this->assertSame(['product-2' => 'Bad payload'], $report->getRejected());
        $this->assertSame(1, $report->getSent());
    }

    public function testSplitsTooLargeBatches(): void
    {
        $this->webhookClient->method('deliver')->willReturnCallback(function (array $batch): DeliveryResult {
            $this->requestSizes[] = count($batch);
            return count($batch) > 1
                ? new DeliveryResult(DeliveryResult::TOO_LARGE, 413)
                : new DeliveryResult(DeliveryResult::OK, 200);
        });

        $report = $this->sender->send($this->events(2), 60);

        $this->assertTrue($report->isDelivered());
        $this->assertSame(2, $report->getSent());
        $this->assertSame([2, 1, 1], $this->requestSizes);
    }

    public function testFatalErrorStopsImmediately(): void
    {
        $this->respondWith([new DeliveryResult(DeliveryResult::FATAL, 401, null, 'HTTP 401')]);

        $report = $this->sender->send($this->events(5), 60);

        $this->assertSame(SendReport::FATAL, $report->getOutcome());
        $this->assertSame('HTTP 401', $report->getError());
        $this->assertSame([2], $this->requestSizes);
    }

    public function testEmptyListSendsNothing(): void
    {
        $this->webhookClient->expects($this->never())->method('deliver');

        $this->assertTrue($this->sender->send([], 60)->isDelivered());
    }

    /**
     * @param DeliveryResult[] $results Returned in order; the last one repeats
     */
    private function respondWith(array $results): void
    {
        $this->webhookClient->method('deliver')->willReturnCallback(function (array $batch) use (&$results): DeliveryResult {
            $this->requestSizes[] = count($batch);
            return count($results) > 1 ? array_shift($results) : $results[0];
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function events(int $count): array
    {
        $events = [];
        for ($i = 1; $i <= $count; $i++) {
            $events[] = ['type' => 'product.updated', 'data' => ['identification_number' => 'product-' . $i]];
        }

        return $events;
    }
}
