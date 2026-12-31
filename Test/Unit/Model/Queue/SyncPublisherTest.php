<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Queue;

use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\MessageEncoder;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncPublisherTest extends TestCase
{
    private SyncPublisher $syncPublisher;
    private PublisherInterface&MockObject $publisher;
    private LoggerInterface&MockObject $logger;
    private AdapterInterface&MockObject $connection;

    /** @var string[] */
    private array $existingQueues = RunTracker::ALL_QUEUES;

    protected function setUp(): void
    {
        $this->publisher = $this->createMock(PublisherInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchCol')->willReturnCallback(fn () => $this->existingQueues);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->syncPublisher = new SyncPublisher(
            $this->publisher,
            $this->logger,
            $this->createMock(MessageEncoder::class),
            $this->createMock(ObjectManagerInterface::class),
            $resource,
        );
    }

    public function testCreatesMissingQueuesOncePerProcess(): void
    {
        $this->existingQueues = [RunTracker::WEBHOOK_QUEUE, RunTracker::STOCK_QUEUE];
        $this->connection->expects($this->once())
            ->method('insertOnDuplicate')
            ->with(
                'queue',
                [['name' => RunTracker::FULL_QUEUE], ['name' => RunTracker::LIVE_QUEUE]],
                ['name']
            );

        $this->syncPublisher->publishLive('products', [1]);
        $this->syncPublisher->publishLive('products', [2]);
    }

    public function testLiveMessagesGoToTheLiveTopic(): void
    {
        $this->publisher->expects($this->once())
            ->method('publish')
            ->with('emporiqa.sync.live', 'v1|live|products|-|0|0|0|c|5');

        $this->syncPublisher->publishLive('products', [5], true);
    }

    public function testMovedVariationsAreMarkedInTheMessage(): void
    {
        $this->publisher->expects($this->once())
            ->method('publish')
            ->with('emporiqa.sync.live', 'v1|live|products|-|0|0|0|m|5');

        $this->syncPublisher->publishLive('products', [5], false, true);
    }

    public function testFullSyncMessagesGoToTheFullSyncTopic(): void
    {
        $this->publisher->expects($this->once())
            ->method('publish')
            ->with('emporiqa.sync.full', $this->stringStartsWith('v1|finish|'));

        $this->syncPublisher->publish(SyncMessage::finish('products', 'products-a', 3, 'n'));
    }

    public function testLiveIdsAreDedupedAndSplit(): void
    {
        $published = [];
        $this->publisher->method('publish')->willReturnCallback(function (string $topic, string $message) use (&$published) {
            $published[] = SyncMessage::fromString($message)->getIds();
        });

        $this->syncPublisher->publishLive('products', array_merge(range(1, 150), [1, 2, 0]));

        $this->assertCount(2, $published);
        $this->assertSame(range(1, 100), $published[0]);
        $this->assertSame(range(101, 150), $published[1]);
    }

    public function testLiveQueueingErrorIsLoggedNotThrown(): void
    {
        $this->publisher->method('publish')->willThrowException(new \RuntimeException('DB down'));
        $this->logger->expects($this->once())->method('error');

        $this->syncPublisher->publishLive('pages', [3]);
    }
}
