<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Actions;

use Emporiqa\ChatAssistant\Model\Actions\CustomerInfo;
use Emporiqa\ChatAssistant\Model\Config;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * customer_info (design §5.9): the account's own name and email, and only
 * its own placed orders in the synced store views, newest first. Another
 * customer's order and a guest order with the same email are never in it.
 */
class CustomerInfoTest extends TestCase
{
    private CustomerInfo $info;
    private Config&MockObject $config;
    private CustomerRepositoryInterface&MockObject $customers;
    private Share&MockObject $share;
    private Collection&MockObject $collection;
    private ManagerInterface&MockObject $events;
    /** @var array<int, array{0: string, 1: mixed}> */
    private array $filters = [];
    /** @var array<int, array{0: string, 1: string}> */
    private array $sortOrders = [];
    private ?int $pageSize = null;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function ($id) {
            // Store views 1 and 2 on website 1, 4 on website 2; 3 was deleted.
            if ($id === 3) {
                throw new NoSuchEntityException(__('no store'));
            }
            $store = $this->createMock(Store::class);
            $store->method('getWebsiteId')->willReturn($id === 4 ? 2 : 1);

            return $store;
        });
        $this->customers = $this->createMock(CustomerRepositoryInterface::class);
        $this->share = $this->createMock(Share::class);
        $this->collection = $this->createMock(Collection::class);
        $this->collection->method('addFieldToFilter')->willReturnCallback(function ($field, $condition) {
            $this->filters[] = [$field, $condition];
            return $this->collection;
        });
        $this->collection->method('setOrder')->willReturnCallback(function ($field, $direction) {
            $this->sortOrders[] = [$field, $direction];
            return $this->collection;
        });
        $this->collection->method('setPageSize')->willReturnCallback(function ($size) {
            $this->pageSize = $size;
            return $this->collection;
        });
        $this->collection->method('setCurPage')->willReturnSelf();
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($this->collection);
        $this->events = $this->createMock(ManagerInterface::class);

        $this->info = new CustomerInfo(
            $this->config,
            $storeManager,
            $this->customers,
            $this->share,
            $factory,
            $this->events,
        );
    }

    private static function request(mixed $customerId = '4'): array
    {
        $payload = ['rule' => 'customer_info', 'request_id' => 'i-1'];
        if ($customerId !== null) {
            $payload['customer'] = ['id' => $customerId];
        }

        return $payload;
    }

    private function givenCustomer(int $id = 4, int $websiteId = 1, array $props = []): CustomerInterface&MockObject
    {
        $props += ['first' => 'Jane', 'last' => 'Doe', 'email' => 'jane@example.com'];
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn($id);
        $customer->method('getWebsiteId')->willReturn($websiteId);
        $customer->method('getFirstname')->willReturn($props['first']);
        $customer->method('getLastname')->willReturn($props['last']);
        $customer->method('getEmail')->willReturn($props['email']);
        $this->customers->method('getById')->with($id)->willReturn($customer);

        return $customer;
    }

    private function order(string $number, array $props = []): Order&MockObject
    {
        $props += [
            'customer_id' => 4,
            'guest' => false,
            'state' => Order::STATE_PROCESSING,
            'created' => '2026-10-01 08:30:00',
            'total' => '59.9000',
            'currency' => 'EUR',
        ];
        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn($number);
        $order->method('getCustomerId')->willReturn($props['customer_id']);
        $order->method('getCustomerIsGuest')->willReturn($props['guest'] ? 1 : 0);
        $order->method('getState')->willReturn($props['state']);
        $order->method('hasShipments')->willReturn(false);
        $order->method('getCreatedAt')->willReturn($props['created']);
        $order->method('getFrontendStatusLabel')->willReturn('Processing');
        $order->method('getGrandTotal')->willReturn($props['total']);
        $order->method('getOrderCurrencyCode')->willReturn($props['currency']);
        // The email of a guest order is the account's, which must not matter.
        $order->method('getCustomerEmail')->willReturn('jane@example.com');

        return $order;
    }

    private function givenOrders(Order ...$orders): void
    {
        $this->collection->method('getItems')->willReturn($orders);
    }

    public function testNoCustomerIdIsRejectedMissingFieldBeforeAnyLookup(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->customers->expects($this->never())->method('getById');

        $this->assertSame(['status' => 'rejected', 'message_code' => 'missing_field'], $this->info->handle(self::request(null)));
        $this->assertSame(['status' => 'rejected', 'message_code' => 'missing_field'], $this->info->handle(self::request('')));
    }

    public function testMalformedCustomerIdIsRejectedInvalidField(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->customers->expects($this->never())->method('getById');

        foreach (['abc', '-4', '4 OR 1=1', ['4'], '12345678901'] as $id) {
            $this->assertSame(
                ['status' => 'rejected', 'message_code' => 'invalid_field'],
                $this->info->handle(self::request($id)),
                var_export($id, true)
            );
        }
    }

    public function testUnknownCustomerIsNotFound(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->customers->method('getById')->willThrowException(new NoSuchEntityException(__('nope')));
        $this->events->expects($this->never())->method('dispatch');

        $this->assertSame(['status' => 'not_found'], $this->info->handle(self::request('999')));
    }

    public function testACustomerOfAnUnsyncedWebsiteIsNotFoundWithAccountsPerWebsite(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $this->share->method('isWebsiteScope')->willReturn(true);
        $this->givenCustomer(4, 2);

        $this->assertSame(['status' => 'not_found'], $this->info->handle(self::request()));
    }

    public function testNoSyncedStoreViewFindsNobody(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([]);
        $this->customers->expects($this->never())->method('getById');

        $this->assertSame(['status' => 'not_found'], $this->info->handle(self::request()));
    }

    public function testFoundWithAccountDetailsAndOrdersNewestFirst(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $this->givenCustomer(4, 1, ['first' => ' Jane ', 'last' => 'Doe', 'email' => 'jane@example.com']);
        $this->givenOrders(
            $this->order('000000012', ['created' => '2026-10-05 10:00:00', 'state' => Order::STATE_COMPLETE, 'total' => '120.5000']),
            $this->order('000000007', ['created' => '2026-09-01 09:15:30', 'state' => Order::STATE_CANCELED, 'currency' => 'usd']),
        );

        $answer = $this->info->handle(self::request(4));

        $this->assertSame([
            'status' => 'found',
            'data' => [
                'customer' => [
                    'name' => 'Jane Doe',
                    'first_name' => 'Jane',
                    'last_name' => 'Doe',
                    'email' => 'jane@example.com',
                ],
                'orders' => [
                    [
                        'order_number' => '000000012',
                        'placed_at' => '2026-10-05T10:00:00+00:00',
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
        ], $answer);
        $this->assertSame([['created_at', 'DESC'], ['entity_id', 'DESC']], $this->sortOrders);
        $this->assertSame(CustomerInfo::MAX_ORDERS, $this->pageSize);
    }

    public function testOnlyThisAccountsOrdersInSyncedStoreViewsAreAskedFor(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1, 2, 3, 4]);
        $this->givenCustomer(4);
        $this->givenOrders();

        $this->info->handle(self::request());

        $this->assertContains(['customer_id', ['eq' => 4]], $this->filters);
        $this->assertContains(['customer_is_guest', [['neq' => 1], ['null' => true]]], $this->filters);
        // Store view 3 no longer exists; 4 is synced on another website.
        $this->assertContains(['store_id', ['in' => [1, 2, 4]]], $this->filters);
    }

    public function testAnotherCustomersOrdersAndGuestOrdersAreNeverAnswered(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->givenCustomer(4);
        // A collection that ignored its filters must still not leak them.
        $this->givenOrders(
            $this->order('000000020', ['customer_id' => 6]),
            $this->order('000000021', ['customer_id' => null, 'guest' => true]),
            $this->order('000000022', ['customer_id' => 4, 'guest' => true]),
            $this->order('000000023'),
        );

        $orders = $this->info->handle(self::request())['data']['orders'];

        $this->assertSame(['000000023'], array_column($orders, 'order_number'));
    }

    public function testNoOrdersIsAnEmptyList(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->givenCustomer(4);
        $this->givenOrders();

        $this->assertSame([], $this->info->handle(self::request())['data']['orders']);
        $this->assertSame('[]', json_encode($this->info->handle(self::request())['data']['orders']));
    }

    public function testAtMostTenOrders(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->givenCustomer(4);
        $orders = [];
        for ($i = 1; $i <= 12; $i++) {
            $orders[] = $this->order((string) (100 + $i));
        }
        $this->givenOrders(...$orders);

        $this->assertCount(CustomerInfo::MAX_ORDERS, $this->info->handle(self::request())['data']['orders']);
    }

    public function testEmptyAccountFieldsAreLeftOut(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->givenCustomer(4, 1, ['first' => '', 'last' => 'Doe', 'email' => 'doe@example.com']);
        $this->givenOrders();

        $this->assertSame(
            ['name' => 'Doe', 'last_name' => 'Doe', 'email' => 'doe@example.com'],
            $this->info->handle(self::request())['data']['customer']
        );
    }

    public function testTheEventRunsAfterTheDataIsBuiltAndCanChangeIt(): void
    {
        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $customer = $this->givenCustomer(4);
        $order = $this->order('000000030');
        $this->givenOrders($order);
        $this->events->expects($this->once())->method('dispatch')->with(
            'emporiqa_customer_info_data',
            $this->callback(function (array $args) use ($customer, $order) {
                $this->assertSame($customer, $args['customer']);
                $this->assertSame([$order], $args['orders']);
                $transport = $args['transport'];
                $this->assertInstanceOf(DataObject::class, $transport);
                $data = $transport->getData('data');
                $this->assertSame('000000030', $data['orders'][0]['order_number']);
                unset($data['customer']['email']);
                $data['extra'] = ['loyalty_tier' => 'gold'];
                $transport->setData('data', $data);

                return true;
            })
        );

        $data = $this->info->handle(self::request())['data'];

        $this->assertArrayNotHasKey('email', $data['customer']);
        $this->assertSame(['loyalty_tier' => 'gold'], $data['extra']);
    }

    public function testCustomerIdIsReadForTheRateLimit(): void
    {
        $this->assertSame(4, $this->info->customerId(self::request('4')));
        $this->assertSame(4, $this->info->customerId(self::request(4)));
        $this->assertSame(0, $this->info->customerId(self::request('x')));
        $this->assertSame(0, $this->info->customerId(self::request(null)));
    }
}
