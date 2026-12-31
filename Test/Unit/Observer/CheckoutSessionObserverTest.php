<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Emporiqa\ChatAssistant\Observer\CheckoutSessionObserver;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CheckoutSessionObserverTest extends TestCase
{
    /**
     * The checkout fires both events with the same order object, the buttons
     * of Adobe Payment Services only the first, multishipping only the second.
     */
    public function testEveryOrderIsSentOnceWithItsChat(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $cookies = $this->createMock(CookieManagerInterface::class);
        $cookies->method('getCookie')->willReturn('chat-1');
        $sent = [];
        $publisher = $this->createMock(WebhookPublisher::class);
        $publisher->method('publish')->willReturnCallback(function (array $events) use (&$sent): void {
            foreach ($events as $event) {
                $sent[] = $event['data']['order_id'] . ' ' . $event['data']['emporiqa_session_id'];
            }
        });
        $observer = new CheckoutSessionObserver(
            $config,
            $cookies,
            $publisher,
            $this->createMock(OrderResource::class),
            $this->createMock(LoggerInterface::class),
        );

        $order = $this->order(1);
        $observer->execute(new Observer(['event' => new Event(['order' => $order])]));
        $observer->execute(new Observer(['event' => new Event(['order' => $order])]));
        $observer->execute(new Observer(['event' => new Event(['orders' => [$this->order(2), $this->order(3)]])]));

        $this->assertSame(['#1 chat-1', '#2 chat-1', '#3 chat-1'], $sent);
    }

    private function order(int $id): Order
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getIncrementId', 'getAllVisibleItems'])
            ->getMock();
        $order->method('getId')->willReturn($id);
        $order->method('getIncrementId')->willReturn('#' . $id);
        $order->method('getAllVisibleItems')->willReturn([]);

        return $order;
    }
}
