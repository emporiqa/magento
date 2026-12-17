<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Actions;

use Emporiqa\ChatAssistant\Model\Actions\OrderDetails;
use Emporiqa\ChatAssistant\Model\Actions\OrdersByEmail;
use Emporiqa\ChatAssistant\Model\Actions\OrderStatus;
use Emporiqa\ChatAssistant\Model\Config;
use Magento\Framework\Event\ManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Shipping\Helper\Data as ShippingHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * orders_by_email: exactly the orders Order status would open with this
 * email (an equal email, case aside, never a partial or wildcard match),
 * guest and account orders alike, only in the synced store views, newest
 * first, at most 10 and at most two years back. Never another customer's
 * order, and never a name, address, customer id or the email in the answer.
 */
class OrdersByEmailTest extends TestCase
{
    /** 2026-12-10 12:00:00 UTC */
    private const NOW = 1_796_904_000;

    /** @var OrdersByEmail */
    private OrdersByEmail $action;
    /** @var Config&MockObject */
    private Config&MockObject $config;
    /** @var CollectionFactory&MockObject */
    private CollectionFactory&MockObject $factory;
    /** @var Collection&MockObject */
    private Collection&MockObject $collection;
    /** @var array<int, array{0: string, 1: mixed}> */
    private array $filters = [];
    /** @var array<int, array{0: string, 1: string}> */
    private array $sortOrders = [];
    /** @var int|null */
    private ?int $pageSize = null;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $this->collection = $this->collectionOf([]);
        $this->factory = $this->createMock(CollectionFactory::class);
        $this->factory->method('create')->willReturnCallback(fn () => $this->collection);

        $this->action = new OrdersByEmail($this->config, $this->factory);
    }

    /**
     * @param Order[] $orders what the database returns, filters or not
     */
    private function collectionOf(array $orders): Collection&MockObject
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(function ($field, $condition) use ($collection) {
            $this->filters[] = [$field, $condition];
            return $collection;
        });
        $collection->method('setOrder')->willReturnCallback(function ($field, $direction) use ($collection) {
            $this->sortOrders[] = [$field, $direction];
            return $collection;
        });
        $collection->method('setPageSize')->willReturnCallback(function ($size) use ($collection) {
            $this->pageSize = $size;
            return $collection;
        });
        $collection->method('setCurPage')->willReturnSelf();
        $collection->method('getItems')->willReturn($orders);

        return $collection;
    }

    private function givenOrders(Order ...$orders): void
    {
        $this->collection = $this->collectionOf($orders);
    }

    private function order(string $number, array $props = []): Order&MockObject
    {
        $props += [
            'email' => 'jane@example.com',
            'store' => 1,
            'customer_id' => null,
            'guest' => true,
            'state' => Order::STATE_PROCESSING,
            'created' => '2026-10-01 08:30:00',
            'total' => '59.9000',
            'currency' => 'EUR',
        ];
        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn($number);
        $order->method('getCustomerEmail')->willReturn($props['email']);
        $order->method('getStoreId')->willReturn($props['store']);
        $order->method('getCustomerId')->willReturn($props['customer_id']);
        $order->method('getCustomerIsGuest')->willReturn($props['guest'] ? 1 : 0);
        $order->method('getCustomerFirstname')->willReturn('Jane');
        $order->method('getCustomerLastname')->willReturn('Doe');
        $order->method('getState')->willReturn($props['state']);
        $order->method('hasShipments')->willReturn(false);
        $order->method('getCreatedAt')->willReturn($props['created']);
        $order->method('getFrontendStatusLabel')->willReturn('Processing');
        $order->method('getGrandTotal')->willReturn($props['total']);
        $order->method('getOrderCurrencyCode')->willReturn($props['currency']);

        return $order;
    }

    private static function request(array $override = []): array
    {
        return array_merge([
            'rule' => 'orders_by_email',
            'request_id' => 'o-1',
            'email' => 'jane@example.com',
            'limit' => 10,
            'placed_after' => '2024-12-10',
        ], $override);
    }

    private function handle(array $override = []): array
    {
        return $this->action->handle(self::request($override), self::NOW);
    }

    private function filter(string $field): mixed
    {
        foreach ($this->filters as [$name, $condition]) {
            if ($name === $field) {
                return $condition;
            }
        }

        return null;
    }

    public function testAMissingEmailOrDateIsRejectedMissingFieldBeforeAnyLookup(): void
    {
        $this->factory->expects($this->never())->method('create');
        $missing = ['status' => 'rejected', 'message_code' => 'missing_field'];

        $noEmail = self::request();
        unset($noEmail['email']);
        $noDate = self::request();
        unset($noDate['placed_after']);

        $this->assertSame($missing, $this->action->handle($noEmail, self::NOW));
        $this->assertSame($missing, $this->action->handle($noDate, self::NOW));
        $this->assertSame($missing, $this->handle(['email' => '  ']));
        $this->assertSame($missing, $this->handle(['email' => null]));
        $this->assertSame($missing, $this->handle(['placed_after' => '']));
    }

    /**
     * @dataProvider invalidFields
     */
    public function testABadEmailDateOrLimitIsRejectedInvalidFieldBeforeAnyLookup(array $override): void
    {
        $this->factory->expects($this->never())->method('create');

        $this->assertSame(['status' => 'rejected', 'message_code' => 'invalid_field'], $this->handle($override));
    }

    public static function invalidFields(): array
    {
        return [
            'not an email' => [['email' => 'jane']],
            'two addresses' => [['email' => 'jane@example.com, john@example.com']],
            'a wildcard alone' => [['email' => '%']],
            'email as a list' => [['email' => ['jane@example.com']]],
            'email as a number' => [['email' => 42]],
            'email too long' => [['email' => str_repeat('a', 64) . '@' . str_repeat('b', 190) . '.com']],
            'month 13' => [['placed_after' => '2024-13-01']],
            'February 30' => [['placed_after' => '2024-02-30']],
            'another format' => [['placed_after' => '10/12/2024']],
            'a datetime' => [['placed_after' => '2024-12-10T00:00:00Z']],
            'date as a number' => [['placed_after' => 20241210]],
            'limit as words' => [['limit' => 'ten']],
            'limit as a fraction' => [['limit' => 2.5]],
            'limit as a list' => [['limit' => [10]]],
            'limit as a boolean' => [['limit' => true]],
        ];
    }

    public function testTheEmailIsMatchedExactlyNeverWithLike(): void
    {
        $this->handle(['email' => ' Jane@Example.com ']);

        $this->assertSame(['eq' => 'Jane@Example.com'], $this->filter('customer_email'));
        foreach ($this->filters as [, $condition]) {
            $this->assertArrayNotHasKey('like', (array) $condition);
            $this->assertArrayNotHasKey('nlike', (array) $condition);
        }
    }

    public function testAWildcardInTheAddressMatchesNothing(): void
    {
        // A collection that ignored the equality must still not answer these.
        $this->givenOrders(
            $this->order('000000001', ['email' => 'abc@x.com']),
            $this->order('000000002', ['email' => 'a@x.com']),
            $this->order('000000003', ['email' => 'a_@x.com']),
        );

        $this->assertSame(['status' => 'not_found'], $this->handle(['email' => 'a%@x.com']));
        $this->assertSame(['eq' => 'a%@x.com'], $this->filter('customer_email'));
    }

    public function testGuestAndAccountOrdersAlikeNewestFirst(): void
    {
        $this->givenOrders(
            $this->order('000000012', [
                'guest' => false,
                'customer_id' => 4,
                'created' => '2026-11-05 10:00:00',
                'state' => Order::STATE_COMPLETE,
                'total' => '120.5000',
            ]),
            $this->order('000000007', [
                'created' => '2026-09-01 09:15:30',
                'state' => Order::STATE_CANCELED,
                'currency' => 'usd',
            ]),
        );

        $this->assertSame([
            'status' => 'found',
            'data' => [
                'orders' => [
                    [
                        'order_number' => '000000012',
                        'placed_at' => '2026-11-05T10:00:00+00:00',
                        'status_code' => 'shipped',
                        'status_label' => 'Processing',
                        'total' => 120.5,
                        'currency' => 'EUR',
                    ],
                    [
                        'order_number' => '000000007',
                        'placed_at' => '2026-09-01T09:15:30+00:00',
                        'status_code' => 'cancelled',
                        'status_label' => 'Processing',
                        'total' => 59.9,
                        'currency' => 'USD',
                    ],
                ],
            ],
        ], $this->handle());
        $this->assertNull($this->filter('customer_is_guest'));
        $this->assertNull($this->filter('customer_id'));
        $this->assertSame([['created_at', 'DESC'], ['entity_id', 'DESC']], $this->sortOrders);
    }

    public function testTheAnswerNeverHoldsANameAddressCustomerIdOrTheEmail(): void
    {
        $this->givenOrders($this->order('000000012', ['guest' => false, 'customer_id' => 4]));

        $answer = $this->handle();
        $encoded = (string) json_encode($answer);

        $this->assertSame(['status', 'data'], array_keys($answer));
        $this->assertSame(['orders'], array_keys($answer['data']));
        $this->assertSame(
            ['order_number', 'placed_at', 'status_code', 'status_label', 'total', 'currency'],
            array_keys($answer['data']['orders'][0])
        );
        $this->assertStringNotContainsString('jane', strtolower($encoded));
        $this->assertStringNotContainsString('Doe', $encoded);
    }

    public function testCaseAsideTheEmailMustBeEqual(): void
    {
        $this->givenOrders(
            $this->order('000000001', ['email' => 'JANE@Example.COM']),
            // What a case- and accent-insensitive collation also calls equal.
            $this->order('000000002', ['email' => 'jané@example.com']),
            $this->order('000000003', ['email' => 'jane@example.com ']),
            // Another customer's orders, should the database ever return them.
            $this->order('000000004', ['email' => 'john@example.com', 'guest' => false, 'customer_id' => 9]),
            $this->order('000000005', ['email' => 'jane@example.co']),
            $this->order('000000006', ['email' => '']),
        );

        $orders = $this->handle()['data']['orders'];

        $this->assertSame(['000000001'], array_column($orders, 'order_number'));
    }

    public function testAnotherCustomersEmailFindsNoneOfJanesOrders(): void
    {
        $this->givenOrders(
            $this->order('000000001'),
            $this->order('000000002', ['guest' => false, 'customer_id' => 4])
        );

        $this->assertSame(['status' => 'not_found'], $this->handle(['email' => 'john@example.com']));
    }

    public function testOnlyTheSyncedStoreViews(): void
    {
        $this->givenOrders(
            $this->order('000000001', ['store' => 1]),
            $this->order('000000002', ['store' => 3]),
            $this->order('000000003', ['store' => null]),
            $this->order('000000004', ['store' => '2']),
        );

        $orders = $this->handle()['data']['orders'];

        $this->assertSame(['in' => [1, 2]], $this->filter('store_id'));
        $this->assertSame(['000000001', '000000004'], array_column($orders, 'order_number'));
    }

    public function testNoSyncedStoreViewFindsNothingWithoutALookup(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([]);
        $this->factory->expects($this->never())->method('create');

        $action = new OrdersByEmail($config, $this->factory);

        $this->assertSame(['status' => 'not_found'], $action->handle(self::request(), self::NOW));
    }

    public function testNoOrdersIsNotFound(): void
    {
        $this->givenOrders();

        $this->assertSame(['status' => 'not_found'], $this->handle());
    }

    /**
     * @dataProvider limits
     */
    public function testTheLimitIsClampedToOneToTen(mixed $limit, int $expected): void
    {
        $orders = [];
        for ($i = 1; $i <= 12; $i++) {
            $orders[] = $this->order(sprintf('%09d', 100 - $i));
        }
        $this->givenOrders(...$orders);
        $request = self::request(['limit' => $limit]);
        if ($limit === 'absent') {
            unset($request['limit']);
        }

        $answer = $this->action->handle($request, self::NOW);

        $this->assertCount($expected, $answer['data']['orders']);
        $this->assertSame('000000099', $answer['data']['orders'][0]['order_number']);
        $this->assertSame(OrdersByEmail::MAX_ROWS, $this->pageSize);
    }

    public static function limits(): array
    {
        return [
            'ten' => [10, 10],
            'three' => [3, 3],
            'three as text' => ['3', 3],
            'absent' => ['absent', 10],
            'null' => [null, 10],
            'zero' => [0, 1],
            'negative' => [-5, 1],
            'fifty' => [50, 10],
        ];
    }

    public function testADateWithinTwoYearsIsUsedAsGiven(): void
    {
        $this->handle(['placed_after' => '2026-01-15']);

        $this->assertSame(['gteq' => '2026-01-15 00:00:00'], $this->filter('created_at'));
    }

    public function testADateMoreThanTwoYearsBackIsClampedToTwoYears(): void
    {
        $this->handle(['placed_after' => '2015-01-01']);

        $this->assertSame(['gteq' => '2024-12-10 00:00:00'], $this->filter('created_at'));
    }

    public function testAFutureDateFindsNothing(): void
    {
        $this->givenOrders();

        $this->assertSame(['status' => 'not_found'], $this->handle(['placed_after' => '2030-01-01']));
        $this->assertSame(['gteq' => '2030-01-01 00:00:00'], $this->filter('created_at'));
    }

    public function testAnOrderNumberOrderStatusWouldRefuseIsLeftOut(): void
    {
        $this->givenOrders($this->order('000000001'), $this->order('A 1/2'), $this->order(''));

        $this->assertSame(['000000001'], array_column($this->handle()['data']['orders'], 'order_number'));
    }

    /**
     * A collection that applies its eq, in and gteq filters to a pool of
     * orders, the way the database would, case aside on the email.
     *
     * @param Order[] $pool
     */
    private function databaseOf(array $pool): CollectionFactory&MockObject
    {
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturnCallback(function () use ($pool) {
            $filters = [];
            $collection = $this->createMock(Collection::class);
            $collection->method('addFieldToFilter')->willReturnCallback(
                function ($field, $condition) use ($collection, &$filters) {
                    $filters[] = [$field, $condition];
                    return $collection;
                }
            );
            $collection->method('setOrder')->willReturnSelf();
            $collection->method('setPageSize')->willReturnSelf();
            $collection->method('setCurPage')->willReturnSelf();
            $collection->method('getItems')->willReturnCallback(function () use ($pool, &$filters) {
                $getters = [
                    'customer_email' => 'getCustomerEmail',
                    'increment_id' => 'getIncrementId',
                    'store_id' => 'getStoreId',
                    'created_at' => 'getCreatedAt',
                ];
                return array_values(array_filter($pool, function (Order $order) use ($filters, $getters) {
                    foreach ($filters as [$field, $condition]) {
                        $value = $order->{$getters[$field]}();
                        $ok = match (array_key_first($condition)) {
                            'eq' => strcasecmp((string) $value, (string) $condition['eq']) === 0,
                            'in' => in_array((string) $value, array_map('strval', $condition['in']), true),
                            'gteq' => (string) $value >= $condition['gteq'],
                        };
                        if (!$ok) {
                            return false;
                        }
                    }
                    return true;
                }));
            });

            return $collection;
        });

        return $factory;
    }

    public function testTheListIsExactlyTheOrdersOrderStatusOpensWithThisEmail(): void
    {
        $pool = [
            $this->order('000000012', ['email' => 'Jane@Example.com', 'guest' => false, 'customer_id' => 4]),
            $this->order('000000007', ['store' => 2]),
            $this->order('000000005', ['email' => 'john@example.com', 'guest' => false, 'customer_id' => 9]),
            $this->order('000000003', ['store' => 3]),
            $this->order('000000002', ['email' => 'jane@example.co']),
            $this->order('000000001', ['email' => 'jane.doe@example.com', 'store' => 2]),
        ];
        $factory = $this->databaseOf($pool);
        $action = new OrdersByEmail($this->config, $factory);
        $orderStatus = new OrderStatus(
            $this->config,
            $factory,
            $this->createMock(ShippingHelper::class),
            $this->createMock(ManagerInterface::class),
            $this->createMock(OrderDetails::class),
        );

        foreach (['jane@EXAMPLE.com', 'john@example.com', 'jane.doe@example.com', 'nobody@example.com'] as $email) {
            $answer = $action->handle(self::request(['email' => $email]), self::NOW);
            $listed = array_column($answer['data']['orders'] ?? [], 'order_number');
            $opened = [];
            foreach ($pool as $order) {
                if ($orderStatus->findOrder($order->getIncrementId(), $email, 0) === $order) {
                    $opened[] = $order->getIncrementId();
                }
            }
            $this->assertSame($opened, $listed, $email);
        }
        $jane = $action->handle(self::request(['email' => 'jane@example.com']), self::NOW);
        $this->assertSame(['000000012', '000000007'], array_column($jane['data']['orders'], 'order_number'));
    }

    public function testRowsOrderStatusWouldRefuseNeverPushARealOrderOut(): void
    {
        $refused = [];
        for ($i = 1; $i <= OrdersByEmail::MAX_ORDERS; $i++) {
            $refused[] = $this->order('INV/2026/' . $i, ['created' => '2026-11-2' . ($i % 10) . ' 10:00:00']);
        }
        $this->givenOrders(...[...$refused, $this->order('000000007', ['created' => '2026-09-01 09:15:30'])]);

        $answer = $this->handle();

        $this->assertSame(['000000007'], array_column($answer['data']['orders'], 'order_number'));
        $this->assertSame(OrdersByEmail::MAX_ROWS, $this->pageSize);
        $this->assertGreaterThan(OrdersByEmail::MAX_ORDERS, OrdersByEmail::MAX_ROWS);
    }

    public function testTheEmailIsReadForTheRateLimit(): void
    {
        $this->assertSame('jane@example.com', $this->action->email(['email' => ' jane@example.com ']));
        $this->assertSame('', $this->action->email(['email' => ['x']]));
        $this->assertSame('', $this->action->email([]));
    }
}
