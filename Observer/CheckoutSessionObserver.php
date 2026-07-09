<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;

/**
 * Captures Emporiqa session ID at checkout and sends the order.completed webhook.
 *
 * Fires on checkout_submit_all_after (frontend only). This ensures the webhook
 * is sent at order placement — before any payment state transitions. The
 * OrderCompleteObserver serves as a fallback for admin/API-created orders.
 */
class CheckoutSessionObserver implements ObserverInterface
{
    private const COOKIE_NAME = 'emporiqa_sid';
    private const MAX_SESSION_ID_LENGTH = 256;

    public function __construct(
        private Config $config,
        private CookieManagerInterface $cookieManager,
        private WebhookPublisher $webhookPublisher,
        private OrderResource $orderResource,
        private LoggerInterface $logger,
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        try {
            /** @var Order|null $order */
            $order = $observer->getEvent()->getData('order');
            if (!$order instanceof Order) {
                $orders = $observer->getEvent()->getData('orders');
                if (is_array($orders) && !empty($orders)) {
                    $order = reset($orders);
                }
            }

            if (!$order instanceof Order || !$order->getId()) {
                return;
            }

            // Capture Emporiqa chat session ID from cookie
            $sessionId = '';
            $raw = (string) $this->cookieManager->getCookie(self::COOKIE_NAME);
            $raw = mb_substr($raw, 0, self::MAX_SESSION_ID_LENGTH);

            if ($raw !== '' && preg_match('/^[a-zA-Z0-9_\-\.]+$/', $raw)) {
                $sessionId = $raw;
                $order->setData('emporiqa_session_id', $raw);
                $this->orderResource->saveAttribute($order, 'emporiqa_session_id');
            }

            // Send order.completed webhook immediately at placement
            if (!$order->getData('emporiqa_order_tracked')) {
                $this->sendOrderWebhook($order, $sessionId);
                $order->setData('emporiqa_order_tracked', 1);
                $this->orderResource->saveAttribute($order, 'emporiqa_order_tracked');
            }
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to capture checkout session', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function sendOrderWebhook(Order $order, string $sessionId): void
    {
        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            // Magento quantities are decimal(12,4); keep whole numbers as
            // integers but preserve fractional quantities (items sold by
            // weight) instead of truncating them.
            $qty = (float) $item->getQtyOrdered();
            $items[] = [
                'product_id' => (string) $item->getProductId(),
                'quantity' => fmod($qty, 1.0) === 0.0 ? (int) $qty : $qty,
                'price' => (float) $item->getPrice(),
            ];
        }

        $this->webhookPublisher->publish([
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
        ]);

        $this->logger->info('Emporiqa: order.completed webhook sent at checkout', [
            'order_id' => $order->getIncrementId(),
            'has_session' => $sessionId !== '',
        ]);
    }
}
