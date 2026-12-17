<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Emporiqa\ChatAssistant\Model\Config;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;

/**
 * The `orders_by_email` action: the newest orders placed with one email
 * address, so a store's team sees a customer's orders next to their email.
 *
 * Exactly the orders Order status would open with this email
 * (OrderStatus::findOrder): the order's email equal to it, case aside, never
 * a partial match; guest and account orders alike; only the store views this
 * module syncs. Each order is answered as customer_info lists it, never a
 * name, address, customer id or the email itself.
 *
 * Read-only. The email comes from Emporiqa inside the signed request.
 */
class OrdersByEmail
{
    public const MAX_ORDERS = 10;

    /** Emporiqa asks for two years; older orders are never answered, whatever date it sends. */
    public const MAX_LOOKBACK = '-2 years';

    /**
     * Rows read for at most MAX_ORDERS answers: a row the database calls
     * equal but Order status would refuse (an accent, a trailing space, an
     * imported order number) must not push a real order out of the answer.
     */
    public const MAX_ROWS = 50;

    private const MAX_EMAIL_LENGTH = 254;

    /**
     * @param Config $config
     * @param OrderCollectionFactory $orderCollectionFactory
     */
    public function __construct(
        private Config $config,
        private OrderCollectionFactory $orderCollectionFactory,
    ) {
    }

    /**
     * The request's email for the rate limit, '' when absent or not a string.
     *
     * @param array $payload decoded, signature-verified request body
     * @return string
     */
    public function email(array $payload): string
    {
        $value = $payload['email'] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Answer one orders_by_email request.
     *
     * @param array $payload decoded, signature-verified request body
     * @param int|null $now Unix time, for tests
     * @return array<string, mixed> response envelope
     */
    public function handle(array $payload, ?int $now = null): array
    {
        $rawEmail = $payload['email'] ?? null;
        $rawDate = $payload['placed_after'] ?? null;
        if ($this->isBlank($rawEmail) || $this->isBlank($rawDate)) {
            return ['status' => 'rejected', 'message_code' => 'missing_field'];
        }
        $email = $this->email($payload);
        $placedAfter = is_string($rawDate) ? $this->date($rawDate) : null;
        $limit = $this->limit($payload['limit'] ?? null);
        if (!is_string($rawEmail)
            || strlen($email) > self::MAX_EMAIL_LENGTH
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $placedAfter === null
            || $limit === null
        ) {
            return ['status' => 'rejected', 'message_code' => 'invalid_field'];
        }

        $storeIds = $this->config->getEnabledStoreViewIds();
        if (!$storeIds) {
            return ['status' => 'not_found'];
        }
        $oldest = (new \DateTimeImmutable('@' . ($now ?? time())))
            ->setTime(0, 0)
            ->modify(self::MAX_LOOKBACK);
        $from = max($placedAfter, $oldest);

        $orders = $this->orders($email, $storeIds, $from, $limit);
        if ($orders === []) {
            return ['status' => 'not_found'];
        }

        return [
            'status' => 'found',
            'data' => ['orders' => array_map(static fn (Order $order) => CustomerInfo::orderSummary($order), $orders)],
        ];
    }

    /**
     * The orders placed with this email, newest first.
     *
     * The filter is an equality on customer_email, so `%` or `_` in an address
     * is a character, not a wildcard. Magento 2.4.9 and earlier have no index on
     * that column; the module adds none, and the README tells large shops which
     * one to add. Magento's tables compare it case-insensitively;
     * every row is then checked as Order status checks it, which drops what
     * the collation alone made equal (accents, trailing spaces).
     *
     * @param string $email
     * @param int[] $storeIds
     * @param \DateTimeImmutable $from
     * @param int $limit
     * @return Order[]
     */
    private function orders(string $email, array $storeIds, \DateTimeImmutable $from, int $limit): array
    {
        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('customer_email', ['eq' => $email]);
        $collection->addFieldToFilter('store_id', ['in' => $storeIds]);
        $collection->addFieldToFilter('created_at', ['gteq' => $from->format('Y-m-d H:i:s')]);
        $collection->setOrder('created_at', 'DESC');
        $collection->setOrder('entity_id', 'DESC');
        $collection->setPageSize(self::MAX_ROWS);
        $collection->setCurPage(1);

        $orders = [];
        foreach ($collection->getItems() as $order) {
            if ($order instanceof Order
                && OrderStatus::emailMatches($order, $email)
                && in_array((int) $order->getStoreId(), $storeIds, true)
                && preg_match(OrderStatus::ORDER_NUMBER_PATTERN, (string) $order->getIncrementId())
            ) {
                $orders[] = $order;
                if (count($orders) >= $limit) {
                    break;
                }
            }
        }

        return $orders;
    }

    /**
     * Absent, or a string with nothing in it.
     *
     * @param mixed $value
     * @return bool
     */
    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * A calendar date (YYYY-MM-DD) as its first second in UTC.
     *
     * UTC is the zone Magento keeps created_at in. Null when it is not one.
     *
     * @param string $value
     * @return \DateTimeImmutable|null
     */
    private function date(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * 1 to MAX_ORDERS, MAX_ORDERS when absent; null when not a whole number.
     *
     * @param mixed $value
     * @return int|null
     */
    private function limit(mixed $value): ?int
    {
        if ($value === null) {
            return self::MAX_ORDERS;
        }
        $limit = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($limit) || is_bool($value)) {
            return null;
        }

        return max(1, min(self::MAX_ORDERS, $limit));
    }
}
