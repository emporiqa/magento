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
