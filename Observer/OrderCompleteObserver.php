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

class OrderCompleteObserver implements ObserverInterface
{
    private const TRACKED_STATES = [
        Order::STATE_PROCESSING,
        Order::STATE_COMPLETE,
        Order::STATE_NEW,
    ];

    private const COOKIE_NAME = 'emporiqa_sid';
    private const MAX_SESSION_ID_LENGTH = 256;

    public function __construct(
        private Config $config,
        private WebhookPublisher $webhookPublisher,
        private OrderResource $orderResource,
        private CookieManagerInterface $cookieManager,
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

        // Duplicate prevention. `CheckoutSessionObserver` already fired
        // on `checkout_submit_all_after` for standard frontend orders
        // and set this flag. We see it ONLY on the rarer paths:
        // REST `/V1/orders`, GraphQL `placeOrder`, admin "Create Order",
        // and multishipping — where the cookie was never captured.
        if ($order->getData('emporiqa_order_tracked')) {
            return;
        }

        try {
            $items = [];
            foreach ($order->getAllVisibleItems() as $item) {
                // Magento quantities are decimal(12,4); keep whole numbers
                // as integers but preserve fractional quantities (items
                // sold by weight) instead of truncating them.
                $qty = (float) $item->getQtyOrdered();
                $items[] = [
                    'product_id' => (string) $item->getProductId(),
                    'quantity' => fmod($qty, 1.0) === 0.0 ? (int) $qty : $qty,
                    // Stringify monetary fields with 4-decimal precision
                    // to preserve Magento's `decimal(12,4)` storage —
                    // casting via float introduces IEEE-754 drift on
                    // 3-decimal currencies (BHD, KWD).
                    'price' => number_format((float) $item->getPrice(), 4, '.', ''),
                ];
            }

            // Best-effort cookie fallback. The order attribute is the
            // canonical source (set by `CheckoutSessionObserver` at
            // `checkout_submit_all_after`). If that observer didn't
            // run for this order — typical for REST/GraphQL/admin —
            // try reading the cookie directly. On a server-to-server
            // REST call there's no client cookie at all, so the read
            // returns empty and the webhook ships with
            // `emporiqa_session_id=''` (Emporiqa server still records
            // the order, just without chat attribution).
            $sessionId = (string) ($order->getData('emporiqa_session_id') ?? '');
            if ($sessionId === '') {
                $sessionId = $this->readSessionFromCookie();
                if ($sessionId !== '') {
                    $order->setData('emporiqa_session_id', $sessionId);
                    $this->orderResource->saveAttribute($order, 'emporiqa_session_id');
                }
            }

            $events = [
                [
                    'type' => 'order.completed',
                    'data' => [
                        'order_id' => $order->getIncrementId(),
                        'total' => number_format(
                            (float) $order->getGrandTotal(),
                            4,
                            '.',
                            ''
                        ),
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

    private function readSessionFromCookie(): string
    {
        try {
            $raw = (string) $this->cookieManager->getCookie(self::COOKIE_NAME, '');
        } catch (\Throwable) {
            // CookieManager throws when invoked outside a request
            // context (CLI / async consumer). Treat as "no cookie".
            return '';
        }

        if ($raw === '') {
            return '';
        }

        $raw = mb_substr($raw, 0, self::MAX_SESSION_ID_LENGTH);
        return preg_match('/^[a-zA-Z0-9_\-\.]+$/', $raw) === 1 ? $raw : '';
    }
}
