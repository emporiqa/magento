<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\OrderTracking;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OrderTrackingTest extends TestCase
{
    private const SECRET = 'test-secret';

    private OrderTracking $orderTracking;
    private HttpRequest&MockObject $request;
    private OrderRepositoryInterface&MockObject $orderRepository;

    protected function setUp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getWebhookSecret')->willReturn(self::SECRET);

        $this->request = $this->createMock(HttpRequest::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);

        $searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $searchCriteriaBuilder->method('setPageSize')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $this->orderTracking = new OrderTracking(
            $config,
            $this->request,
            $this->orderRepository,
            $searchCriteriaBuilder,
            $this->createMock(LoggerInterface::class),
        );
    }

    private function givenSignedRequest(array $payload): void
    {
        $body = json_encode($payload);
        $this->request->method('getContent')->willReturn($body);
        $this->request->method('getHeader')->willReturnCallback(
            fn (string $name) => $name === 'X-Emporiqa-Signature'
                ? hash_hmac('sha256', $body, self::SECRET)
                : false
        );
    }

    private function givenOrderWithItems(array $items): void
    {
        $billingAddress = $this->createMock(Address::class);
        $billingAddress->method('getEmail')->willReturn('jane@example.com');

        $order = $this->createMock(Order::class);
        $order->method('getBillingAddress')->willReturn($billingAddress);
        $order->method('getAllVisibleItems')->willReturn($items);
        $order->method('getIncrementId')->willReturn('000000042');

        $searchResult = $this->createMock(OrderSearchResultInterface::class);
        $searchResult->method('getItems')->willReturn([$order]);
        $this->orderRepository->method('getList')->willReturn($searchResult);
    }

    private function orderItem(string $qtyOrdered): Item&MockObject
    {
        $item = $this->createMock(Item::class);
        $item->method('getName')->willReturn('Loose leaf tea');
        $item->method('getSku')->willReturn('TEA-1');
        $item->method('getQtyOrdered')->willReturn($qtyOrdered);
        $item->method('getPrice')->willReturn(9.99);
        return $item;
    }

    public function testFractionalQuantitiesArePreserved(): void
    {
        // Magento qty is decimal(12,4) — 1.5 kg must not become 1.
        $this->givenSignedRequest([
            'order_identifier' => '000000042',
            'timestamp' => time(),
            'verification_fields' => ['email' => 'jane@example.com'],
        ]);
        $this->givenOrderWithItems([
            $this->orderItem('1.5000'),
            $this->orderItem('2.0000'),
        ]);

        $result = $this->orderTracking->track();

        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame(1.5, $result['items'][0]['quantity']);
        // Whole quantities stay integers.
        $this->assertSame(2, $result['items'][1]['quantity']);
    }
}
