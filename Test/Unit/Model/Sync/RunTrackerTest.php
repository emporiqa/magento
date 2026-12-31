<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class RunTrackerTest extends TestCase
{
    public function testChunksCleanedUpAfterCompletingCountAsDone(): void
    {
        $tracker = $this->trackerWithStats(['found' => 15, 'done' => 5, 'failed' => 1, 'pending' => 9, 'stale' => []]);

        $this->assertSame(['done' => 10, 'failed' => 1, 'pending' => 9], $tracker->getProgress('products', 's', 20, 60));
    }

    public function testNothingCountsAsDoneWhenNoChunkIsFound(): void
    {
        // Nothing in the tables at all means the queue isn't readable, not that everything finished.
        $tracker = $this->trackerWithStats(['found' => 0, 'done' => 0, 'failed' => 0, 'pending' => 0, 'stale' => []]);

        $this->assertSame(['done' => 0, 'failed' => 0, 'pending' => 0], $tracker->getProgress('products', 's', 20, 60));
    }

    public function testWaitingLiveProductIdsAreReadFromTheMessageIdLists(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteInto')->willReturnCallback(fn ($sql, $value) => str_replace('?', "'$value'", $sql));
        // The LIKE patterns are a coarse filter; a body naming 270 must not count as 27.
        $connection->method('fetchCol')->willReturn([
            json_encode('v1|live|products|-|0|0|0|c|25,26,27'),
            json_encode('v1|live|products|-|0|0|0|-|270'),
            'not a sync message',
        ]);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $tracker = new RunTracker($resource);

        $this->assertSame([27], $tracker->findWaitingLiveProductIds([27, 28]));
        $this->assertSame([], $tracker->findWaitingLiveProductIds([]));
    }

    public function testIdsSentSinceAreReadFromBothQueues(): void
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'joinInner', 'where'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $stock = json_encode(['events' => [
            ['type' => 'product.availability', 'data' => ['identification_number' => 'variation-41', 'sku' => 'page-9']],
            ['type' => 'page.deleted', 'data' => ['identification_number' => 'page-3']],
        ]]);
        $connection->method('fetchAll')->willReturn([
            ['name' => 'emporiqa.sync.live.queue', 'body' => json_encode('v1|live|products|-|0|0|0|-|7,8')],
            ['name' => 'emporiqa.sync.live.queue', 'body' => json_encode('v1|live|pages|-|0|0|0|-|9')],
            ['name' => 'emporiqa.sync.live.queue', 'body' => 'not a sync message'],
            ['name' => 'emporiqa.webhook.queue', 'body' => json_encode($stock)],
        ]);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $tracker = new RunTracker($resource);

        $this->assertSame([7, 41], $tracker->findIdsSentSince('products', [7, 9, 3, 41], 5));
        $this->assertSame([9, 3], $tracker->findIdsSentSince('pages', [7, 9, 3, 41], 5));
        $this->assertSame([], $tracker->findIdsSentSince('products', [], 5));
    }

    /**
     * @param array{found: int, done: int, failed: int, pending: int, stale: int[]} $stats
     */
    private function trackerWithStats(array $stats): RunTracker
    {
        $tracker = $this->getMockBuilder(RunTracker::class)
            ->setConstructorArgs([$this->createMock(ResourceConnection::class)])
            ->onlyMethods(['getChunkStats'])
            ->getMock();
        $tracker->method('getChunkStats')->willReturn($stats);

        return $tracker;
    }
}
