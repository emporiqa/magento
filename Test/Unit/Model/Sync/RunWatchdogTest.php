<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\MessageProcessor;
use Emporiqa\ChatAssistant\Model\Sync\RunStateStorage;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\RunWatchdog;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RunWatchdogTest extends TestCase
{
    private const NOW = 1_000_000;

    private RunWatchdog $watchdog;
    private RunTracker&MockObject $runTracker;

    /** @var array<string, mixed>|null */
    private ?array $state;

    /** @var SyncMessage[] */
    private array $published = [];

    protected function setUp(): void
    {
        $this->state = [
            'session' => 'products-abc',
            'status' => RunStateStorage::STATUS_RUNNING,
            'chunks' => 8,
            'started_at' => self::NOW - 3600,
            'nonce' => 'old',
        ];

        $runState = $this->createMock(RunStateStorage::class);
        $runState->method('load')->willReturnCallback(fn () => $this->state);
        $runState->method('update')->willReturnCallback(
            function (string $entity, string $session, array $changes): ?array {
                $this->state = array_merge((array) $this->state, $changes);
                return $this->state;
            }
        );

        $this->runTracker = $this->createMock(RunTracker::class);

        $publisher = $this->createMock(SyncPublisher::class);
        $publisher->method('publish')->willReturnCallback(function (SyncMessage $message): void {
            $this->published[] = $message;
        });

        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(self::NOW);

        $this->watchdog = new RunWatchdog(
            $runState,
            $this->runTracker,
            $publisher,
            $clock,
            $this->createMock(LoggerInterface::class),
        );
    }

    public function testLeavesAHealthyRunAlone(): void
    {
        $this->runTracker->method('getLatestFinish')->willReturn(
            ['id' => 10, 'status' => RunTracker::STATUS_NEW, 'age' => 5]
        );

        $this->watchdog->check('products');

        $this->assertSame([], $this->published);
        $this->assertSame('old', $this->state['nonce']);
    }

    public function testRestartsTheFinishCheckWhenItsMessageFailed(): void
    {
        $this->runTracker->method('getLatestFinish')->willReturn(
            ['id' => 10, 'status' => RunTracker::STATUS_ERROR, 'age' => 5]
        );

        $this->watchdog->check('products');

        $this->assertCount(1, $this->published);
        $this->assertSame(SyncMessage::KIND_FINISH, $this->published[0]->getKind());
        $this->assertSame(8, $this->published[0]->getNumber());
        $this->assertNotSame('old', $this->state['nonce']);
        $this->assertSame($this->state['nonce'], $this->published[0]->getFlag());
    }

    public function testRestartsTheFinishCheckWhenItsConsumerDied(): void
    {
        $this->runTracker->method('getLatestFinish')->willReturn(
            ['id' => 10, 'status' => RunTracker::STATUS_IN_PROGRESS, 'age' => MessageProcessor::STALE_AFTER_SECONDS + 1]
        );

        $this->watchdog->check('products');

        $this->assertCount(1, $this->published);
    }

    public function testExpiresARunPastTheSessionLifetime(): void
    {
        $this->state['started_at'] = self::NOW - MessageProcessor::RUN_MAX_AGE_SECONDS - 1;

        $this->watchdog->check('products');

        $this->assertSame(RunStateStorage::STATUS_EXPIRED, $this->state['status']);
        $this->assertSame([], $this->published);
    }

    public function testFailsARunWhoseQueueingWasInterrupted(): void
    {
        $this->state['status'] = RunStateStorage::STATUS_QUEUEING;

        $this->watchdog->check('products');

        $this->assertSame(RunStateStorage::STATUS_FAILED, $this->state['status']);
    }

    public function testIgnoresFinishedRuns(): void
    {
        $this->state['status'] = RunStateStorage::STATUS_COMPLETED;
        $this->runTracker->expects($this->never())->method('getLatestFinish');

        $this->watchdog->check('products');
    }
}
