<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Actions;

use Emporiqa\ChatAssistant\Model\Actions\OrderDetails;
use Emporiqa\ChatAssistant\Model\Actions\OrderStatus;
use Emporiqa\ChatAssistant\Model\Config;
use Magento\Framework\Event\ManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Shipping\Helper\Data as ShippingHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The order_status lookup: required fields checked before any lookup, one
 * not_found for "no order" and "not yours", only synced store views, and
 * the catalog data schema.
 */
class OrderStatusTest extends TestCase
{
    private OrderStatus $orderStatus;
    private Config&MockObject $config;
    private Collection&MockObject $collection;
    private CollectionFactory&MockObject $collectionFactory;
    /** @var array<int, array{0: string, 1: mixed}> */
    private array $filters = [];
    private ManagerInterface&MockObject $events;
    private OrderDetails&MockObject $details;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $this->collection = $this->createMock(Collection::class);
        $this->collection->method('addFieldToFilter')->willReturnCallback(function ($field, $condition) {
            $this->filters[] = [$field, $condition];
            return $this->collection;
        });
        $this->collection->method('setOrder')->willReturnSelf();
        $this->collectionFactory = $this->createMock(CollectionFactory::class);
        $this->collectionFactory->method('create')->willReturn($this->collection);
        $shipping = $this->createMock(ShippingHelper::class);
        $shipping->method('getTrackingPopupUrlBySalesModel')->willReturn('https://shop.example/shipping/tracking/popup?hash=x');

        $this->events = $this->createMock(ManagerInterface::class);
        $this->details = $this->createMock(OrderDetails::class);
        $this->orderStatus = new OrderStatus(
            $this->config,
            $this->collectionFactory,
            $shipping,
            $this->events,
            $this->details,
        );
    }

    private function order(array $props = []): Order&MockObject
    {
        $props += [
            'email' => 'jane@example.com',
            'customer_id' => 77,
            'guest' => false,
            'state' => Order::STATE_PROCESSING,
            'shipments' => false,
            'can_ship' => true,
            'tracks' => [],
        ];
        $order = $this->createMock(Order::class);
        $order->method('getCustomerEmail')->willReturn($props['email']);
        $order->method('getCustomerId')->willReturn($props['customer_id']);
        $order->method('getCustomerIsGuest')->willReturn($props['guest'] ? 1 : 0);
        $order->method('getState')->willReturn($props['state']);
        $order->method('hasShipments')->willReturn($props['shipments']);
        $order->method('canShip')->willReturn($props['can_ship']);
        $order->method('getIsVirtual')->willReturn(0);
        $order->method('getCreatedAt')->willReturn('2026-10-01 08:30:00');
        $order->method('getFrontendStatusLabel')->willReturn('Processing');
        $order->method('getTracksCollection')->willReturn($props['tracks']);

        return $order;
    }

    private function givenOrders(Order ...$orders): void
    {
        $this->collection->method('getItems')->willReturn($orders);
    }

    private static function request(array $fields, ?int $customerId = null): array
    {
        return [
            'rule' => 'order_status',
            'request_id' => 'r-1',
            'fields' => $fields,
            'customer' => $customerId === null ? null : ['id' => (string) $customerId],
        ];
    }

    public function testMissingFieldsAreAskedForBeforeAnyLookup(): void
    {
        $this->collectionFactory->expects($this->never())->method('create');

        $this->assertSame(
            ['status' => 'rejected', 'ask' => ['order_number', 'email'], 'message_code' => 'missing_field'],
            $this->orderStatus->handle(self::request([]))
        );
    }

    public function testASignedInCustomerNeedsNoEmail(): void
    {
        $this->givenOrders($this->order());

        $this->assertSame('found', $this->orderStatus->handle(self::request(['order_number' => '1042'], 77))['status']);
    }

    public function testMalformedValuesAreRejectedBeforeAnyLookup(): void
    {
        $this->collectionFactory->expects($this->never())->method('create');

        foreach ([['1042; DROP', 'jane@example.com'], ['1042', 'not-an-email'], [str_repeat('1', 65), 'jane@example.com']] as [$number, $email]) {
            $this->assertSame(
                ['status' => 'rejected', 'message_code' => 'invalid_field'],
                $this->orderStatus->handle(self::request(['order_number' => $number, 'email' => $email]))
            );
        }
    }

    public function testFoundByEmailWithSchemaData(): void
    {
        $track = $this->createMock(Track::class);
        $track->method('getTrackNumber')->willReturn('1Z999');
        $track->method('getTitle')->willReturn('UPS');
        $this->givenOrders($this->order(['shipments' => true, 'can_ship' => false, 'tracks' => [$track, $track]]));

        $answer = $this->orderStatus->handle(self::request(['order_number' => '1042', 'email' => 'JANE@example.com']));

        $this->assertSame('found', $answer['status']);
        $this->assertSame([
            'status_code' => 'shipped',
            'status_label' => 'Processing',
            'tracking' => [[
                'carrier' => 'UPS',
                'number' => '1Z999',
                'url' => 'https://shop.example/shipping/tracking/popup?hash=x',
            ]],
            'placed_at' => '2026-10-01T08:30:00+00:00',
        ], $answer['data']);
    }

    /**
     * The order details go in before the merchant event, so an observer sees
     * them, can change one and can add its own fields under `extra`.
     */
    public function testDetailsAreFilledBeforeTheEventWhichCanAddExtra(): void
    {
        $this->givenOrders($this->order());
        $this->details->method('build')->willReturn(['order_number' => '000001042', 'currency' => 'EUR']);
        $seen = null;
        $this->events->expects($this->once())->method('dispatch')->with(
            'emporiqa_order_status_data',
            $this->callback(function (array $args) use (&$seen) {
                $seen = $args['transport']->getData('data');
                $data = $seen;
                $data['extra'] = ['gift_wrap' => true, 'warehouse' => 'Emporiqa test north'];
                $args['transport']->setData('data', $data);
                return $args['order'] instanceof Order;
            })
        );

        $answer = $this->orderStatus->handle(self::request(['order_number' => '1042', 'email' => 'jane@example.com']));

        $this->assertSame('000001042', $seen['order_number']);
        $this->assertSame('processing', $seen['status_code']);
        $this->assertSame('EUR', $answer['data']['currency']);
        $this->assertSame(['gift_wrap' => true, 'warehouse' => 'Emporiqa test north'], $answer['data']['extra']);
    }

    public function testWrongEmailIsNotFound(): void
    {
        $this->givenOrders($this->order());

        $this->assertSame(
            ['status' => 'not_found'],
            $this->orderStatus->handle(self::request(['order_number' => '1042', 'email' => 'other@example.com']))
        );
    }

    public function testAnotherCustomersOrderIsNotFound(): void
    {
        // Conformance: customer B's id with A's order is not_found.
        $this->givenOrders($this->order(['customer_id' => 77]));

        $this->assertSame(
            ['status' => 'not_found'],
            $this->orderStatus->handle(self::request(['order_number' => '1042'], 78))
        );
    }

    public function testAGuestOrderIsNeverFoundByCustomerIdAlone(): void
    {
        $this->givenOrders($this->order(['guest' => true, 'customer_id' => null]));

        $this->assertSame(['status' => 'not_found'], $this->orderStatus->handle(self::request(['order_number' => '1042'], 77)));
    }

    public function testASignedInShopperFindsTheirGuestOrderByEmail(): void
    {
        $this->givenOrders($this->order(['guest' => true, 'customer_id' => null]));

        $answer = $this->orderStatus->handle(self::request(['order_number' => '1042', 'email' => 'jane@example.com'], 77));

        $this->assertSame('found', $answer['status']);
    }

    public function testOnlySyncedStoreViewsAndPaddedNumbersAreSearched(): void
    {
        $this->givenOrders();

        $this->orderStatus->handle(self::request(['order_number' => '1042', 'email' => 'jane@example.com']));

        $this->assertContains(['increment_id', ['in' => ['1042', '000001042']]], $this->filters);
        $this->assertContains(['store_id', ['in' => [1, 2]]], $this->filters);
    }

    public function testNoSyncedStoreViewFindsNothing(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([]);
        $this->collectionFactory->expects($this->never())->method('create');
        $orderStatus = new OrderStatus(
            $config,
            $this->collectionFactory,
            $this->createMock(ShippingHelper::class),
            $this->createMock(ManagerInterface::class),
            $this->details,
        );

        $this->assertSame(
            ['status' => 'not_found'],
            $orderStatus->handle(self::request(['order_number' => '1042', 'email' => 'jane@example.com']))
        );
    }

    /**
     * @dataProvider stateProvider
     */
    public function testStatusCodes(string $state, bool $shipments, bool $canShip, string $expected): void
    {
        $this->givenOrders($this->order(['state' => $state, 'shipments' => $shipments, 'can_ship' => $canShip]));

        $answer = $this->orderStatus->handle(self::request(['order_number' => '1042', 'email' => 'jane@example.com']));

        $this->assertSame($expected, $answer['data']['status_code']);
    }

    public static function stateProvider(): array
    {
        return [
            [Order::STATE_NEW, false, true, 'pending'],
            [Order::STATE_PENDING_PAYMENT, false, true, 'pending_payment'],
            [Order::STATE_PROCESSING, false, true, 'processing'],
            [Order::STATE_PROCESSING, true, true, 'partially_shipped'],
            [Order::STATE_PROCESSING, true, false, 'shipped'],
            [Order::STATE_COMPLETE, true, false, 'shipped'],
            [Order::STATE_HOLDED, false, true, 'on_hold'],
            [Order::STATE_PAYMENT_REVIEW, false, true, 'on_hold'],
            [Order::STATE_CANCELED, false, true, 'cancelled'],
            [Order::STATE_CLOSED, false, true, 'refunded'],
            ['merchant_state', false, true, 'processing'],
        ];
    }
}
