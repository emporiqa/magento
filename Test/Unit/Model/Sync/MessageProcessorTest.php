<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\CacheCleaner;
use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\EventBuilder;
use Emporiqa\ChatAssistant\Model\Sync\EventSender;
use Emporiqa\ChatAssistant\Model\Sync\MessageProcessor;
use Emporiqa\ChatAssistant\Model\Sync\RunStateStorage;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\SendReport;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The finish step is what lets Emporiqa delete unseen items, so most of
 * these tests pin down when it must NOT send sync.complete.
 */
class MessageProcessorTest extends TestCase
{
    private const SESSION = 'products-abc123';
    private const NOW = 1_000_000;

    private MessageProcessor $processor;
    private RunStateStorage&MockObject $runState;
    private RunTracker&MockObject $runTracker;
    private EventBuilder&MockObject $eventBuilder;
    private EventSender&MockObject $eventSender;
    private SyncPublisher&MockObject $publisher;
    private CompositeParents&MockObject $compositeParents;

    /** @var array<string, mixed>|null */
    private ?array $state;

    /** @var array<int, array<string, mixed>> */
    private array $stateUpdates = [];

    /** @var SyncMessage[] */
    private array $published = [];

    /** @var int[] */
    private array $sleeps = [];

    protected function setUp(): void
    {
        $this->runState = $this->createMock(RunStateStorage::class);
        $this->runTracker = $this->createMock(RunTracker::class);
        $this->eventBuilder = $this->createMock(EventBuilder::class);
        $this->eventSender = $this->createMock(EventSender::class);
        $this->publisher = $this->createMock(SyncPublisher::class);
        $this->compositeParents = $this->createMock(CompositeParents::class);

        $this->state = $this->runningState();
        $this->runState->method('load')->willReturnCallback(fn () => $this->state);
        $this->runState->method('update')->willReturnCallback(
            function (string $entity, string $session, array $changes): ?array {
                $this->stateUpdates[] = $changes;
                $this->state = array_merge((array) $this->state, $changes);
                return $this->state;
            }
        );
        $this->runState->method('getActiveSession')->willReturnCallback(
            fn () => RunStateStorage::isActive($this->state) ? $this->state['session'] : null
        );
        $this->publisher->method('publish')->willReturnCallback(function (SyncMessage $message): void {
            $this->published[] = $message;
        });

        $sleeps = &$this->sleeps;
        $clock = new class ($sleeps) extends Clock {
            /** @param int[] $sleeps */
            public function __construct(private array &$sleeps)
            {
            }

            public function now(): int
            {
                return MessageProcessorTest::currentTime();
            }

            public function sleep(int $seconds): void
            {
                $this->sleeps[] = $seconds;
            }
        };

        $this->processor = new MessageProcessor(
            $this->runState,
            $this->runTracker,
            $this->eventBuilder,
            $this->eventSender,
            $this->publisher,
            $this->createMock(CacheCleaner::class),
            $clock,
            $this->createMock(LoggerInterface::class),
            $this->compositeParents,
        );
    }

    /**
     * Their price follows their parts. One that waits in the queue is sent
     * after this change anyway, so an import of many parts sends it once.
     */
    public function testAChangedPartQueuesItsBundleAndGroupedProducts(): void
    {
        $this->eventBuilder->method('buildForLive')->willReturn(['events' => [$this->event('variation-6')], 'failed' => []]);
        $this->eventBuilder->method('getIds')->willReturn([6]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::DELIVERED));
        $this->compositeParents->expects($this->once())->method('ofChildren')->with([5, 6])->willReturn([5, 30, 31]);
        $this->runTracker->method('findWaitingLiveProductIds')->willReturn([31]);
        $queued = [];
        $this->publisher->method('publishLive')->willReturnCallback(
            function (string $entity, array $ids) use (&$queued): void {
                $queued = [...$queued, ...$ids];
            }
        );

        $this->processor->process(SyncMessage::live('products', [5], false), 60);

        $this->assertSame([30], $queued);
    }

    public static function currentTime(): int
    {
        return self::NOW;
    }

    public function testChunkOfCancelledRunIsSkipped(): void
    {
        $this->state['status'] = RunStateStorage::STATUS_CANCELLED;
        $this->eventBuilder->expects($this->never())->method('buildForFullSync');

        $this->assertNull($this->processor->process($this->chunk(), 60));
    }

    public function testChunkOfAnotherSessionIsSkipped(): void
    {
        $this->state['session'] = 'products-newer';
        $this->eventBuilder->expects($this->never())->method('buildForFullSync');

        $this->processor->process($this->chunk(), 60);
    }

    public function testChunkEventsAreTaggedWithTheSession(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $this->eventSender->expects($this->once())
            ->method('send')
            ->with($this->callback(
                fn (array $events) => $events[0]['data']['sync_session_id'] === self::SESSION
            ))
            ->willReturn($this->report(SendReport::DELIVERED));

        $this->assertNull($this->processor->process($this->chunk(), 60));
        $this->assertSame([], $this->published);
    }

    public function testThrottledChunkIsRequeuedWithoutUsingAnAttempt(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $report = $this->report(SendReport::THROTTLED);
        $report->setRetryAfter(60);
        $this->eventSender->method('send')->willReturn($report);

        $this->assertSame(60, $this->processor->process($this->chunk(), 60));
        $this->assertCount(1, $this->published);
        $this->assertSame(0, $this->published[0]->getAttempt());
        $this->assertSame(3, $this->published[0]->getNumber());
    }

    public function testFailedChunkIsRequeuedWithNextAttempt(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::FAILED, 'HTTP 502'));

        $this->processor->process($this->chunk(), 60);

        $this->assertSame(1, $this->published[0]->getAttempt());
    }

    /**
     * A re-queued chunk is not a failure, so the run keeps the error while it
     * lasts: it is all the dashboard has to say why the sync stopped moving.
     */
    public function testRetriedChunkKeepsTheErrorOnTheRunUntilAChunkIsDelivered(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $this->eventSender->method('send')->willReturnOnConsecutiveCalls(
            $this->report(SendReport::FAILED, 'HTTP 502 (no response body)'),
            $this->report(SendReport::DELIVERED)
        );

        $this->processor->process($this->chunk(), 60);
        $this->assertSame('HTTP 502 (no response body)', $this->state['retry_error']);
        $this->assertSame(1, $this->state['retry_attempt']);
        $this->assertSame(RunStateStorage::STATUS_RUNNING, $this->state['status']);

        $this->processor->process($this->published[0], 60);
        $this->assertNull($this->state['retry_error']);
    }

    public function testChunkGivesUpAfterMaxAttemptsAndRecordsTheFailure(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::FAILED, 'HTTP 502'));

        $chunk = new SyncMessage(
            SyncMessage::KIND_CHUNK,
            'products',
            self::SESSION,
            3,
            MessageProcessor::MAX_ATTEMPTS - 1,
            null,
            [1, 2],
            self::NOW - MessageProcessor::FAILURE_WINDOW_SECONDS,
        );

        try {
            $this->processor->process($chunk, 60);
            $this->fail('Expected the chunk to fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 502', $e->getMessage());
        }

        $this->assertSame([], $this->published);
        $this->assertSame([3], $this->state['failed_chunks']);
    }

    public function testFatalErrorFailsTheWholeRun(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::FATAL, 'HTTP 401: bad signature'));

        $this->expectException(\RuntimeException::class);

        try {
            $this->processor->process($this->chunk(), 60);
        } finally {
            $this->assertSame(RunStateStorage::STATUS_FAILED, $this->state['status']);
            $this->assertSame('HTTP 401: bad signature', $this->state['error']);
        }
    }

    public function testShortOutageKeepsRetryingPastMaxAttempts(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::FAILED, 'HTTP 502'));

        $chunk = new SyncMessage(
            SyncMessage::KIND_CHUNK,
            'products',
            self::SESSION,
            3,
            MessageProcessor::MAX_ATTEMPTS + 2,
            null,
            [1, 2],
            self::NOW - 120,
        );

        $this->processor->process($chunk, 60);

        $this->assertCount(1, $this->published);
        $this->assertSame(self::NOW - 120, $this->published[0]->getSince());
        $this->assertSame([], $this->state['failed_chunks']);
    }

    public function testDatabaseErrorWhileLoadingIsRetried(): void
    {
        $this->eventBuilder->method('buildForFullSync')->willThrowException(new \RuntimeException('Deadlock found'));
        $this->eventSender->expects($this->never())->method('send');

        $this->processor->process($this->chunk(), 60);

        $this->assertSame(1, $this->published[0]->getAttempt());
        $this->assertSame([], $this->state['failed_chunks']);
    }

    public function testFormatFailureStillSendsTheRestButFailsTheChunk(): void
    {
        $this->eventBuilder->method('buildForFullSync')->willReturn([
            'events' => [$this->event('product-1')],
            'failed' => ['product-2' => 'boom'],
        ]);
        $this->eventSender->expects($this->once())->method('send')->willReturn($this->report(SendReport::DELIVERED));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('product-2');

        try {
            $this->processor->process($this->chunk(), 60);
        } finally {
            $this->assertSame([3], $this->state['failed_chunks']);
        }
    }

    public function testRejectedEventFailsTheChunk(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $report = $this->report(SendReport::DELIVERED);
        $report->reject('product-1', 'Validation failed');
        $this->eventSender->method('send')->willReturn($report);

        $this->expectException(\RuntimeException::class);

        $this->processor->process($this->chunk(), 60);
    }

    public function testLiveChangeIsTaggedWithTheRunningSession(): void
    {
        $this->eventBuilder->method('buildForLive')->willReturn([
            'events' => [$this->event('product-9')],
            'failed' => [],
        ]);
        $this->eventSender->expects($this->once())
            ->method('send')
            ->with($this->callback(
                fn (array $events) => ($events[0]['data']['sync_session_id'] ?? null) === self::SESSION
            ))
            ->willReturn($this->report(SendReport::DELIVERED));

        $this->processor->process(SyncMessage::live('products', [9]), 60);
    }

    public function testLiveChangeIsNotTaggedWithoutARunningSync(): void
    {
        $this->state['status'] = RunStateStorage::STATUS_COMPLETED;
        $this->eventBuilder->method('buildForLive')->willReturn([
            'events' => [$this->event('product-9')],
            'failed' => [],
        ]);
        $this->eventSender->expects($this->once())
            ->method('send')
            ->with($this->callback(fn (array $events) => !isset($events[0]['data']['sync_session_id'])))
            ->willReturn($this->report(SendReport::DELIVERED));

        $this->processor->process(SyncMessage::live('products', [9]), 60);
    }

    public function testMovedVariationsReachTheBuilderAlsoAfterARetry(): void
    {
        $message = SyncMessage::live('products', [25], false, true)->withNextAttempt(1);
        $this->eventBuilder->expects($this->once())->method('buildForMovedVariations')
            ->with([25])
            ->willReturn(['events' => [], 'failed' => []]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::DELIVERED));

        $this->processor->process(SyncMessage::fromString($message->toString()), 60);
    }

    /**
     * A delete leaves through another queue, so it can overtake a family that
     * was built before it. Whatever became of the sending: a request that timed
     * out may have arrived.
     *
     * @dataProvider sentProductMessages
     */
    public function testAProductDeletedWhileItsEventsWereOnTheWayIsDeletedAgain(
        SyncMessage $message,
        string $outcome
    ): void {
        $built = ['events' => [$this->event('product-7'), $this->event('variation-41')], 'failed' => []];
        $this->eventBuilder->method('buildForLive')->willReturn($built);
        $this->eventBuilder->method('buildForFullSync')->willReturn($built);
        $steps = [];
        $this->eventSender->method('send')->willReturnCallback(function () use (&$steps, $outcome): SendReport {
            $steps[] = 'sent';
            return $this->report($outcome);
        });
        $this->eventBuilder->method('findDeletedProductIds')->willReturnCallback(function () use (&$steps): array {
            $steps[] = 'looked';
            return [41];
        });
        $this->publisher->expects($this->once())->method('publishLive')->with('products', [41]);

        $this->processor->process($message, 60);

        $this->assertSame(['sent', 'looked'], $steps);
    }

    public static function sentProductMessages(): array
    {
        return [
            'live change' => [SyncMessage::live('products', [7]), SendReport::DELIVERED],
            'live change after a timeout' => [SyncMessage::live('products', [7]), SendReport::FAILED],
            'full sync' => [SyncMessage::chunk('products', self::SESSION, 3, [7]), SendReport::DELIVERED],
            'full sync after a timeout' => [SyncMessage::chunk('products', self::SESSION, 3, [7]), SendReport::FAILED],
        ];
    }

    /**
     * An edit made while a chunk is built and sent leaves through the live
     * queue at once, and the chunk's older copy arrives after it.
     */
    public function testWhatChangedDuringAFullSyncChunkIsSentAgain(): void
    {
        $this->builderReturns([$this->event('product-7'), $this->event('variation-41')]);
        $this->eventBuilder->method('getIds')->willReturn([7, 41]);
        $this->eventBuilder->method('findDeletedProductIds')->willReturn([]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::DELIVERED));
        $this->runTracker->expects($this->once())->method('findIdsSentSince')
            ->with('products', [7, 41], 0)->willReturn([41]);
        $this->publisher->expects($this->once())->method('publishLive')->with('products', [41]);

        $this->processor->process($this->chunk(), 60);
    }

    /** A live message always sends the newest state; asking again would never end. */
    public function testALiveMessageDoesNotLookForOtherChanges(): void
    {
        $this->eventBuilder->method('buildForLive')
            ->willReturn(['events' => [$this->event('product-7')], 'failed' => []]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::DELIVERED));
        $this->runTracker->expects($this->never())->method('findIdsSentSince');

        $this->processor->process(SyncMessage::live('products', [7]), 60);
    }

    public function testAFailedLookForDeletedProductsDoesNotFailTheMessage(): void
    {
        $this->builderReturns([$this->event('product-1')]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::DELIVERED));
        $this->eventBuilder->method('findDeletedProductIds')->willThrowException(new \RuntimeException('lost connection'));

        $this->assertNull($this->processor->process($this->chunk(), 60));
        $this->assertSame([], $this->state['failed_chunks']);
    }

    public function testFinishWithReplacedNonceStandsDown(): void
    {
        $this->runTracker->expects($this->never())->method('getChunkStats');

        $this->processor->process(SyncMessage::finish('products', self::SESSION, 4, 'old-nonce'), 60);

        $this->assertSame([], $this->published);
    }

    public function testFinishWaitsAndRequeuesItselfWhileChunksArePending(): void
    {
        $this->statsAre(['found' => 4, 'done' => 2, 'failed' => 0, 'pending' => 2, 'stale' => []]);
        $this->eventSender->expects($this->never())->method('send');

        $this->processor->process($this->finish(), 60, 7);

        $this->assertSame([7], $this->sleeps);
        $this->assertCount(1, $this->published);
        $this->assertSame(SyncMessage::KIND_FINISH, $this->published[0]->getKind());
        $this->assertSame('nonce1', $this->published[0]->getFlag());
        $this->assertSame(0, $this->published[0]->getAttempt());
        $this->assertSame(RunStateStorage::STATUS_RUNNING, $this->state['status']);
    }

    public function testFinishRequeuesChunksWhoseConsumerDied(): void
    {
        $this->statsAre(['found' => 4, 'done' => 3, 'failed' => 0, 'pending' => 1, 'stale' => [555]]);
        $this->runTracker->method('getMessageBody')->with(555)->willReturn($this->chunk()->toString());

        $this->processor->process($this->finish(), 60);

        $this->assertSame(SyncMessage::KIND_CHUNK, $this->published[0]->getKind());
        $this->assertSame(3, $this->published[0]->getNumber());
        $this->assertSame(1, $this->published[0]->getAttempt());
        $this->assertSame(SyncMessage::KIND_FINISH, $this->published[1]->getKind());
    }

    public function testFinishDoesNotCompleteWhenAChunkFailed(): void
    {
        $this->statsAre(['found' => 4, 'done' => 3, 'failed' => 1, 'pending' => 0, 'stale' => []]);
        $this->eventSender->expects($this->never())->method('send');

        $this->processor->process($this->finish(), 60);

        $this->assertSame(RunStateStorage::STATUS_FAILED, $this->state['status']);
        $this->assertStringContainsString('nothing was removed', $this->state['error']);
    }

    public function testFinishRemembersFailuresWhoseQueueRowsWereCleanedUp(): void
    {
        $this->state['failed_chunks'] = [2];
        $this->statsAre(['found' => 3, 'done' => 3, 'failed' => 0, 'pending' => 0, 'stale' => []]);
        $this->eventSender->expects($this->never())->method('send');

        $this->processor->process($this->finish(), 60);

        $this->assertSame(RunStateStorage::STATUS_FAILED, $this->state['status']);
    }

    public function testFinishRefusesWhenNoChunkCanBeFoundInTheQueueTables(): void
    {
        $this->statsAre(['found' => 0, 'done' => 0, 'failed' => 0, 'pending' => 0, 'stale' => []]);
        $this->eventSender->expects($this->never())->method('send');

        $this->processor->process($this->finish(), 60);

        $this->assertSame(RunStateStorage::STATUS_FAILED, $this->state['status']);
        $this->assertStringContainsString('"db" connection', $this->state['error']);
    }

    public function testFinishCompletesTheSessionWhenEveryChunkWasDelivered(): void
    {
        $this->statsAre(['found' => 4, 'done' => 4, 'failed' => 0, 'pending' => 0, 'stale' => []]);
        $this->eventSender->expects($this->once())
            ->method('send')
            ->with([['type' => 'sync.complete', 'data' => ['session_id' => self::SESSION, 'entity' => 'products']]])
            ->willReturn($this->report(SendReport::DELIVERED));

        $this->processor->process($this->finish(), 60);

        $this->assertSame(RunStateStorage::STATUS_COMPLETED, $this->state['status']);
        $this->assertNull($this->state['error']);
    }

    public function testFinishRetriesCompletionWhenThrottled(): void
    {
        $this->statsAre(['found' => 4, 'done' => 4, 'failed' => 0, 'pending' => 0, 'stale' => []]);
        $this->eventSender->method('send')->willReturn($this->report(SendReport::THROTTLED));

        $this->processor->process($this->finish(), 60);

        $this->assertSame(RunStateStorage::STATUS_RUNNING, $this->state['status']);
        $this->assertSame(SyncMessage::KIND_FINISH, $this->published[0]->getKind());
    }

    public function testFinishExpiresARunOlderThanTheSessionLifetime(): void
    {
        $this->state['started_at'] = self::NOW - MessageProcessor::RUN_MAX_AGE_SECONDS - 1;
        $this->runTracker->expects($this->never())->method('getChunkStats');
        $this->eventSender->expects($this->never())->method('send');

        $this->processor->process($this->finish(), 60);

        $this->assertSame(RunStateStorage::STATUS_EXPIRED, $this->state['status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function runningState(): array
    {
        return [
            'session' => self::SESSION,
            'status' => RunStateStorage::STATUS_RUNNING,
            'items' => 200,
            'chunks' => 4,
            'started_at' => self::NOW - 600,
            'finished_at' => null,
            'nonce' => 'nonce1',
            'error' => null,
            'failed_chunks' => [],
        ];
    }

    private function chunk(): SyncMessage
    {
        return SyncMessage::chunk('products', self::SESSION, 3, [1, 2]);
    }

    private function finish(): SyncMessage
    {
        return SyncMessage::finish('products', self::SESSION, 4, 'nonce1');
    }

    /**
     * @param array{found: int, done: int, failed: int, pending: int, stale: int[]} $stats
     */
    private function statsAre(array $stats): void
    {
        $this->runTracker->method('getChunkStats')->willReturn($stats);
    }

    /**
     * @param array<int, array<string, mixed>> $events
     */
    private function builderReturns(array $events): void
    {
        $this->eventBuilder->method('buildForFullSync')->willReturn(['events' => $events, 'failed' => []]);
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $id): array
    {
        return ['type' => 'product.updated', 'data' => ['identification_number' => $id]];
    }

    private function report(string $outcome, ?string $error = null): SendReport
    {
        $report = new SendReport();
        $report->setOutcome($outcome, $error);

        return $report;
    }
}
