<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;

class OrderCompleteObserver implements ObserverInterface
{
    private const TRACKED_STATES = [
        Order::STATE_PROCESSING,
        Order::STATE_COMPLETE,
    ];

    public function __construct(
        private Config $config,
        private WebhookPublisher $webhookPublisher,
        private OrderResource $orderResource,
        private LoggerInterface $logger,
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        /** @var Order $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$order->getId()) {
            return;
        }

        if (!in_array($order->getState(), self::TRACKED_STATES, true)) {
            return;
        }

        // Duplicate prevention: check if already tracked
        if ($order->getData('emporiqa_order_tracked')) {
            return;
        }

        try {
            $items = [];
            foreach ($order->getAllVisibleItems() as $item) {
                $items[] = [
                    'product_id' => (string) $item->getProductId(),
                    'quantity' => (int) $item->getQtyOrdered(),
                    'price' => (float) $item->getPrice(),
                ];
            }

            $sessionId = (string) ($order->getData('emporiqa_session_id') ?? '');

            $events = [
                [
                    'type' => 'order.completed',
                    'data' => [
                        'order_id' => $order->getIncrementId(),
                        'total' => (float) $order->getGrandTotal(),
                        'currency' => $order->getOrderCurrencyCode(),
                        'emporiqa_session_id' => $sessionId,
                        'items' => $items,
                    ],
                ],
            ];

            $this->webhookPublisher->publish($events);

            // Mark as tracked to prevent duplicate sends
            $order->setData('emporiqa_order_tracked', 1);
            $this->orderResource->saveAttribute($order, 'emporiqa_order_tracked');
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to send order.completed webhook', [
                'order_id' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
