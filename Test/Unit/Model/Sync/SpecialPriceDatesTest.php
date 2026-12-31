<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\SpecialPriceDates;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\FlagManager;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A special price starting or ending on a scheduled date queues its
 * products each store day, the same for catalog price rules, and a failed queue leaves the day to retry.
 */
class SpecialPriceDatesTest extends TestCase
{
    private FlagManager&MockObject $flags;
    private SyncPublisher&MockObject $publisher;
    /** @var string[] */
    private array $where = [];
    /** @var int[][] What was queued */
    private array $queued = [];
    /** Store view 2 is a day ahead; store 0 is the default config. */
    private array $zones = [0 => 'UTC', 1 => 'UTC', 2 => 'Asia/Tokyo'];
    private string $now = '2026-10-05 22:15:00';

    /**
     * @param array<int, string>|string|null $done What the flag holds
     * @param string[] $ruleIds Products whose rule price changed
     */
    private function service(array|string|null $done, array $ruleIds = [], bool $hasRules = true): SpecialPriceDates
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('isSyncProductsEnabled')->willReturn(true);
        $config->method('getEnabledStoreViewIds')->willReturn([1, 2, 9]);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () {
            $select = $this->createMock(Select::class);
            foreach (['distinct', 'from', 'join', 'joinLeft', 'group', 'having'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select) {
                $this->where[] = str_replace('?', implode(',', (array) $value), $cond);
                return $select;
            });
            return $select;
        });
        $connection->method('tableColumnExists')->willReturn(false);
        $connection->method('isTableExists')->with('catalogrule_product_price')->willReturn($hasRules);
        $connection->method('quoteInto')->willReturnCallback(fn ($text, $value) => str_replace('?', "'$value'", $text));
        $answers = [['12', '40'], $ruleIds];
        $connection->method('fetchCol')->willReturnCallback(function () use (&$answers): array {
            return array_shift($answers) ?? [];
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->flags = $this->createMock(FlagManager::class);
        $this->flags->method('getFlagData')->willReturn($done);
        $this->publisher = $this->createMock(SyncPublisher::class);
        $timezone = $this->createMock(TimezoneInterface::class);
        // Store view 9 was deleted since it was enabled.
        $timezone->method('scopeDate')->willReturnCallback(
            function (int $storeId, ?int $timestamp = null, bool $includeTime = false): \DateTime {
                $date = new \DateTime($timestamp === null ? $this->now . ' UTC' : '@' . $timestamp);
                $date->setTimezone(new \DateTimeZone($this->zones[$storeId] ?? throw new NoSuchEntityException()));
                return $includeTime ? $date : $date->setTime(0, 0);
            }
        );

        return new SpecialPriceDates($config, $resource, $this->flags, $this->publisher, $timezone);
    }

    public function testQueuesEachPriceChangeOncePerStoreDay(): void
    {
        // The flag of 1.6.0 held one day for all store views.
        $service = $this->service('2026-10-04', ['40', '77']);
        $this->publisher->method('publishLiveOrFail')->willReturnCallback(function (string $entity, array $ids): void {
            $this->queued[] = $ids;
        });
        $saved = [];
        $this->flags->method('saveFlag')->willReturnCallback(function (string $code, array $days) use (&$saved): bool {
            $saved = $days;
            return true;
        });

        $this->assertSame(3, $service->run());

        $this->assertSame([[12, 40, 77], []], $this->queued);
        $this->assertEquals(
            [1 => '2026-10-05', '1-indexed' => '2026-10-05', 2 => '2026-10-06', '2-indexed' => '2026-10-05'],
            $saved
        );
        $where = implode("\n", $this->where);
        $this->assertStringContainsString("a.attribute_code = 'special_from_date' AND v.value >= '2026-10-05 00:00:00'", $where);
        $this->assertStringContainsString("a.attribute_code = 'special_to_date' AND v.value >= '2026-10-04 00:00:00'", $where);
        $this->assertStringContainsString('r.customer_group_id = 0', $where);
        $this->assertStringContainsString('r.rule_date IN (2026-10-04,2026-10-05)', $where);
        $this->assertStringContainsString('r.rule_date IN (2026-10-05,2026-10-06)', $where);
    }

    public function testDoneTodayQueuesNothing(): void
    {
        $service = $this->service(
            [1 => '2026-10-05', '1-indexed' => '2026-10-05', 2 => '2026-10-06', '2-indexed' => '2026-10-05']
        );
        $this->publisher->expects($this->never())->method('publishLiveOrFail');

        $this->assertSame(0, $service->run());
    }

    public function testAShopWithoutCatalogPriceRulesStillSendsSpecialPrices(): void
    {
        $service = $this->service([2 => '2026-10-06', '2-indexed' => '2026-10-05'], hasRules: false);
        $this->publisher->expects($this->once())->method('publishLiveOrFail')->with('products', [12, 40]);

        $this->assertSame(2, $service->run());
        $this->assertStringNotContainsString('rule_date', implode("\n", $this->where));
    }

    /**
     * The cheapest variation comes from the price index. Magento updates it at
     * midnight (special prices) and 01:00 (rules) of the default time zone, so
     * each store day goes out at its start and once more after both. The cron
     * job runs every hour.
     *
     * @testWith ["Europe/Berlin", "Europe/Berlin", ["00:15", "03:15"]]
     *           ["America/Los_Angeles", "Europe/Berlin", ["00:15", "12:15"]]
     *           ["Europe/Berlin", "America/Los_Angeles", ["00:15", "18:15"]]
     */
    public function testEachStoreDayIsSentAgainOnceThePriceIndexIsUpdated(
        string $default,
        string $website,
        array $times
    ): void {
        $this->zones = [0 => $default, 1 => $website];
        $flag = null;
        $service = $this->service(null);
        $this->flags = $this->createMock(FlagManager::class);
        $this->flags->method('getFlagData')->willReturnCallback(function () use (&$flag) {
            return $flag === null ? null : json_decode($flag, true);
        });
        $this->flags->method('saveFlag')->willReturnCallback(function (string $code, array $data) use (&$flag): bool {
            $flag = json_encode($data);
            return true;
        });
        (new \ReflectionProperty(SpecialPriceDates::class, 'flagManager'))->setValue($service, $this->flags);
        $sent = [];
        $this->publisher->method('publishLiveOrFail')->willReturnCallback(function () use (&$sent, $website): void {
            $local = (new \DateTime($this->now . ' UTC'))->setTimezone(new \DateTimeZone($website));
            $days = [];
            preg_match_all('/special_from_date\' AND v.value >= \'([\d-]+)/', implode("\n", $this->where), $days);
            $sent[end($days[1])][] = $local->format('Y-m-d H:i');
        });

        $start = new \DateTime('2026-11-10 00:15:00', new \DateTimeZone('UTC'));
        for ($hour = 0; $hour < 96; $hour++) {
            $this->now = $start->format('Y-m-d H:i:s');
            $service->run();
            $start->modify('+1 hour');
        }

        foreach (['2026-11-11', '2026-11-12'] as $day) {
            $this->assertSame(["$day $times[0]", "$day $times[1]"], $sent[$day]);
        }
    }

    /** After an update, or when the cron job did not run at night: one sending is enough. */
    public function testALateFirstRunSendsTheDayOnce(): void
    {
        $this->zones = [0 => 'UTC', 1 => 'UTC'];
        $service = $this->service('2026-10-04');
        $this->publisher->expects($this->once())->method('publishLiveOrFail');

        $service->run();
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
