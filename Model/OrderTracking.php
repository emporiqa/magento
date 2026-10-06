<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Emporiqa\ChatAssistant\Api\OrderTrackingInterface;
use Emporiqa\ChatAssistant\Model\Actions\OrderStatus;
use Emporiqa\ChatAssistant\Model\Actions\RequestGuard;
use Magento\Framework\App\RequestInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Psr\Log\LoggerInterface;

/**
 * Legacy order tracking (/rest/V1/emporiqa/order/tracking), kept working
 * exactly as before for stores that set it up; the Order status ready-made
 * rule (Model/Actions) replaces it. Since 1.4.0 it only finds orders of the
 * store views this module syncs, refuses malformed order numbers before the
 * lookup, is rate limited like Order status, and never lets an error escape.
 */
class OrderTracking implements OrderTrackingInterface
{
    private const TIMESTAMP_TOLERANCE = 300; // 5 minutes

    public function __construct(
        private Config $config,
        private RequestInterface $request,
        private OrderRepositoryInterface $orderRepository,
        private SearchCriteriaBuilder $searchCriteriaBuilder,
        private LoggerInterface $logger,
        private RequestGuard $guard,
    ) {}

    public function track(): array
    {
        try {
            return $this->answer();
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa order tracking failed', ['error' => $e->getMessage()]);
            return ['error' => 'Order lookup failed'];
        }
    }

    /**
     * @return mixed[]
     */
    private function answer(): array
    {
        $rawBody = $this->request->getContent();
        $signature = $this->request->getHeader('X-Emporiqa-Signature');

        if (!$this->verifySignature($rawBody, (string) $signature)) {
            return ['error' => 'Invalid signature'];
        }

        $payload = json_decode($rawBody, true);

        if (!is_array($payload) || empty($payload['order_identifier']) || !isset($payload['timestamp'])) {
            return ['error' => 'Invalid request body'];
        }

        // Timestamp tolerance check
        $timestamp = (int) $payload['timestamp'];
        if (abs(time() - $timestamp) > self::TIMESTAMP_TOLERANCE) {
            return ['error' => 'Request expired'];
        }

        $orderIdentifier = trim((string) $payload['order_identifier']);
        if (!preg_match(OrderStatus::ORDER_NUMBER_PATTERN, $orderIdentifier)) {
            return ['error' => 'Order not found'];
        }

        $verificationEmail = $payload['verification_fields']['email'] ?? null;
        if ($this->guard->rateLimitHit(
            $orderIdentifier,
            is_scalar($verificationEmail) ? (string) $verificationEmail : ''
        ) !== null) {
            return ['error' => 'Too many requests'];
        }

        try {
            $order = $this->findOrder($orderIdentifier);

            if ($order === null) {
                return ['error' => 'Order not found'];
            }

            $billingEmail = $order->getBillingAddress()?->getEmail();

            if ($verificationEmail === null || strtolower((string) $verificationEmail) !== strtolower((string) $billingEmail)) {
                return ['error' => 'Email verification failed'];
            }

            $items = [];
            foreach ($order->getAllVisibleItems() as $item) {
                // Magento quantities are decimal(12,4); keep whole numbers
                // as integers but preserve fractional quantities (items
                // sold by weight) instead of truncating them.
                $qty = (float) $item->getQtyOrdered();
                $items[] = [
                    'name' => $item->getName(),
                    'sku' => $item->getSku(),
                    'quantity' => fmod($qty, 1.0) === 0.0 ? (int) $qty : $qty,
                    'price' => (float) $item->getPrice(),
                ];
            }

            return [
                'order_id' => $order->getIncrementId(),
                'status' => $order->getStatus(),
                'state' => $order->getState(),
                'total' => (float) $order->getGrandTotal(),
                'currency' => $order->getOrderCurrencyCode(),
                'created_at' => $order->getCreatedAt(),
                'items' => $items,
                'shipping_description' => $order->getShippingDescription(),
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa order tracking failed', [
                'order_identifier' => $orderIdentifier,
                'error' => $e->getMessage(),
            ]);
            return ['error' => 'Order lookup failed'];
        }
    }

    /**
     * Find order by increment ID, with zero-padded fallback for numeric input.
     *
     * Magento default increment IDs are 9-digit zero-padded (e.g. "000000001"),
     * so if "1" is passed and no exact match exists, tries "000000001".
     */
    private function findOrder(string $identifier): ?\Magento\Sales\Api\Data\OrderInterface
    {
        $order = $this->searchByIncrementId($identifier);
        if ($order !== null) {
            return $order;
        }

        if (ctype_digit($identifier) && strlen($identifier) < 9) {
            $padded = str_pad($identifier, 9, '0', STR_PAD_LEFT);
            return $this->searchByIncrementId($padded);
        }

        return null;
    }

    private function searchByIncrementId(string $incrementId): ?\Magento\Sales\Api\Data\OrderInterface
    {
        $storeIds = $this->config->getEnabledStoreViewIds();
        if (!$storeIds) {
            return null;
        }
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter('increment_id', $incrementId)
            ->addFilter('store_id', $storeIds, 'in')
            ->setPageSize(1)
            ->create();

        $result = $this->orderRepository->getList($searchCriteria);
        $items = $result->getItems();

        return !empty($items) ? reset($items) : null;
    }

    private function verifySignature(string $payload, string $signature): bool
    {
        $secret = $this->config->getWebhookSecret();
        if ($signature === '' || $secret === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $payload, $secret);
        return hash_equals($expected, $signature);
    }
}
