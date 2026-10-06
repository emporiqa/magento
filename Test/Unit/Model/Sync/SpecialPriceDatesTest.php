<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\SpecialPriceDates;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A special price starting or ending on a scheduled date queues its
 * products once per store day, and a failed queue leaves the day to retry.
 */
class SpecialPriceDatesTest extends TestCase
{
    private FlagManager&MockObject $flags;
    private SyncPublisher&MockObject $publisher;
    private string $where = '';

    private function service(?string $flagDay): SpecialPriceDates
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('isSyncProductsEnabled')->willReturn(true);

        $select = $this->createMock(Select::class);
        foreach (['distinct', 'from', 'join'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(function ($cond) use ($select) {
            $this->where = $cond;
            return $select;
        });
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('tableColumnExists')->willReturn(false);
        $connection->method('quoteInto')->willReturnCallback(fn ($text, $value) => str_replace('?', "'$value'", $text));
        $connection->method('fetchCol')->willReturn(['12', '40']);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->flags = $this->createMock(FlagManager::class);
        $this->flags->method('getFlagData')->willReturn($flagDay);
        $this->publisher = $this->createMock(SyncPublisher::class);
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('date')->willReturnCallback(fn () => new \DateTime('2026-10-05 08:00:00'));

        return new SpecialPriceDates($config, $resource, $this->flags, $this->publisher, $timezone);
    }

    public function testQueuesStartsTodayAndEndsYesterdayOncePerDay(): void
    {
        $service = $this->service('2026-10-04');
        $this->publisher->expects($this->once())->method('publishLiveOrFail')->with('products', [12, 40]);
        $this->flags->expects($this->once())->method('saveFlag')->with('emporiqa_special_price_day', '2026-10-05');

        $this->assertSame(2, $service->run());
        $this->assertStringContainsString("a.attribute_code = 'special_from_date' AND v.value >= '2026-10-05 00:00:00'", $this->where);
        $this->assertStringContainsString("a.attribute_code = 'special_to_date' AND v.value >= '2026-10-04 00:00:00'", $this->where);
    }

    public function testDoneTodayQueuesNothing(): void
    {
        $service = $this->service('2026-10-05');
        $this->publisher->expects($this->never())->method('publishLiveOrFail');

        $this->assertSame(0, $service->run());
    }

    public function testAFailedQueueLeavesTheDayToRetry(): void
    {
        $service = $this->service(null);
        $this->publisher->method('publishLiveOrFail')->willThrowException(new \RuntimeException('queue down'));
        $this->flags->expects($this->never())->method('saveFlag');

        $this->expectException(\RuntimeException::class);
        $service->run();
    }
}
