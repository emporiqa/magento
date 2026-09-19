<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Magento\Framework\App\ResourceConnection;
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
