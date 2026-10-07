<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\MessageProcessor;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\StaleMessageRecovery;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A live or stock-sync message left "in progress" by a consumer that died
 * gets a fresh copy after 30 minutes instead of waiting a day for Magento's
 * own retry; nothing is copied twice and a message that keeps killing its
 * consumer is given up.
 */
class StaleMessageRecoveryTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @var array<int, array{0: string, 1: mixed}> */
    private array $where = [];
    private SyncPublisher&MockObject $publisher;
    private FlagManager&MockObject $flags;
    private LoggerInterface&MockObject $logger;
    /** @var SyncMessage[] */
    private array $published = [];

    private function recovery(array $rows, ?int $lastHandled = null): StaleMessageRecovery
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'joinInner', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select) {
            $this->where[] = [$cond, $value];
            return $select;
        });
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn($rows);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->publisher = $this->createMock(SyncPublisher::class);
        $this->publisher->method('publish')->willReturnCallback(function (SyncMessage $message) {
            $this->published[] = $message;
        });
        $this->flags = $this->createMock(FlagManager::class);
        $this->flags->method('getFlagData')->with(StaleMessageRecovery::FLAG_CODE)->willReturn($lastHandled);
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(self::NOW);
        $this->logger = $this->createMock(LoggerInterface::class);

        return new StaleMessageRecovery($resource, $this->publisher, $this->flags, $clock, $this->logger);
    }

    /** A body as Magento stores it: the message string, JSON-encoded. */
    private static function row(int $id, string $queue, string $message): array
    {
        return ['id' => (string) $id, 'name' => $queue, 'body' => (string) json_encode($message)];
    }

    public function testAStuckLiveMessageIsCopiedAsTheNextAttempt(): void
    {
        $recovery = $this->recovery([self::row(2798, RunTracker::LIVE_QUEUE, 'v1|live|products|-|0|0|0|-|832')]);
        $this->flags->expects($this->once())->method('saveFlag')->with(StaleMessageRecovery::FLAG_CODE, 2798);
        $this->logger->expects($this->once())->method('warning');

        $this->assertSame(1, $recovery->recover());

        $this->assertCount(1, $this->published);
        $this->assertSame('v1|live|products|-|0|1|' . self::NOW . '|-|832', $this->published[0]->toString());
    }

    public function testACreatedPageKeepsItsFlag(): void
    {
        $this->recovery([self::row(10, RunTracker::LIVE_QUEUE, 'v1|live|pages|-|0|0|0|c|187')])->recover();

        $this->assertTrue($this->published[0]->isCreated());
        $this->assertSame([187], $this->published[0]->getIds());
        $this->assertSame(SyncMessage::ENTITY_PAGES, $this->published[0]->getEntity());
    }

    public function testAStuckStockMessageBecomesALiveProductUpdate(): void
    {
        $this->recovery([self::row(11, RunTracker::STOCK_QUEUE, '[834,835]')])->recover();

        $this->assertSame(SyncMessage::KIND_LIVE, $this->published[0]->getKind());
        $this->assertSame(SyncMessage::ENTITY_PRODUCTS, $this->published[0]->getEntity());
        $this->assertSame([834, 835], $this->published[0]->getIds());
    }

    public function testAMessageThatKeepsStoppingItsConsumerIsGivenUp(): void
    {
        $attempt = MessageProcessor::MAX_ATTEMPTS - 1;
        $recovery = $this->recovery([self::row(12, RunTracker::LIVE_QUEUE, "v1|live|products|-|0|$attempt|100|-|5")]);
        $this->logger->expects($this->once())->method('error');
        $this->flags->expects($this->once())->method('saveFlag')->with(StaleMessageRecovery::FLAG_CODE, 12);

        $this->assertSame(0, $recovery->recover());
        $this->assertSame([], $this->published);
    }

    public function testUnreadableMessagesAreSkippedButNotLookedAtAgain(): void
    {
        $recovery = $this->recovery([
            self::row(13, RunTracker::LIVE_QUEUE, 'garbage'),
            self::row(14, RunTracker::STOCK_QUEUE, 'not json'),
            self::row(15, RunTracker::LIVE_QUEUE, 'v1|chunk|products|s-1|1|0|0|-|5'),
        ]);
        $this->flags->expects($this->once())->method('saveFlag')->with(StaleMessageRecovery::FLAG_CODE, 15);

        $this->assertSame(0, $recovery->recover());
        $this->assertSame([], $this->published);
    }

    public function testNothingStuckChangesNothing(): void
    {
        $recovery = $this->recovery([], 2798);
        $this->flags->expects($this->never())->method('saveFlag');

        $this->assertSame(0, $recovery->recover());
    }

    public function testOnlyLiveAndStockMessagesInProgressForHalfAnHourAfterTheLastHandledAreRead(): void
    {
        $this->recovery([], 2798)->recover();

        $this->assertContains(['q.name IN (?)', [RunTracker::LIVE_QUEUE, RunTracker::STOCK_QUEUE]], $this->where);
        $this->assertContains(['s.status = ?', RunTracker::STATUS_IN_PROGRESS], $this->where);
        $this->assertContains(['s.updated_at < NOW() - INTERVAL ? SECOND', MessageProcessor::STALE_AFTER_SECONDS], $this->where);
        $this->assertContains(['m.id > ?', 2798], $this->where);
        $this->assertNotContains(RunTracker::WEBHOOK_QUEUE, $this->where[0][1] ?? []);
    }
}
