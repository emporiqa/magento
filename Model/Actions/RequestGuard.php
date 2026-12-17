<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Magento\Framework\App\ResourceConnection;

/**
 * Action rate limits and request_id replay, kept in two small tables
 * (etc/db_schema.xml) so they hold across PHP workers.
 */
class RequestGuard
{
    public const REQUEST_TABLE = 'emporiqa_action_request';

    public const RATE_TABLE = 'emporiqa_action_rate';

    /** Emporiqa retries a call with the same request_id for up to 10 minutes. */
    public const DEDUPE_TTL_SECONDS = 600;

    /**
     * A validly signed caller still must not walk order numbers or emails.
     * 10 lookups per value per 10-minute window is far above what one
     * shopper asking about one order needs; the store ceiling caps the total
     * if the values are varied instead.
     */
    public const RATE_WINDOW_SECONDS = 600;

    public const RATE_PER_VALUE = 10;

    public const RATE_PER_STORE = 300;

    /** customer_prices: one shopper browsing quotes far fewer; the store ceiling caps the rest. */
    public const PRICES_PER_CUSTOMER = 30;

    public const PRICES_PER_STORE = 600;

    /** customer_info: the same ceilings as customer_prices, in buckets of its own. */
    public const INFO_PER_CUSTOMER = 30;

    public const INFO_PER_STORE = 600;

    /** orders_by_email: the order-status ceilings, in buckets of its own. */
    public const ORDERS_BY_EMAIL_PER_EMAIL = 10;

    public const ORDERS_BY_EMAIL_PER_STORE = 300;

    /** The store ceilings; every other bucket is one value's. */
    private const STORE_BUCKETS = ['store', 'prices:store', 'info:store', 'orders_by_email:store'];

    public function __construct(
        private ResourceConnection $resource,
    ) {}

    /**
     * Count this lookup against its order number, its email and the store.
     * Null when under every limit; scope "store" when the store ceiling is
     * hit, "value" when only an order number or email is. Fails closed: a
     * counter that cannot be written or read back counts as the store
     * ceiling, since an uncounted lookup is what the limit exists to stop.
     *
     * @return array{scope: string, retry_after: int}|null
     */
    public function rateLimitHit(string $orderNumber, string $email, ?int $now = null): ?array
    {
        $orderNumber = trim($orderNumber);
        if (ctype_digit($orderNumber)) {
            // "1042" and "000001042" are one order (OrderStatus::findOrder pads).
            $orderNumber = ltrim($orderNumber, '0') ?: '0';
        }
        $buckets = ['store' => self::RATE_PER_STORE];
        foreach (['order_number' => $orderNumber, 'email' => $email] as $name => $value) {
            $value = mb_strtolower(trim($value));
            if ($value !== '') {
                $buckets[$name . ':' . $value] = self::RATE_PER_VALUE;
            }
        }

        return $this->hit($buckets, $now ?? time());
    }

    /**
     * Count a customer_prices call against its customer (30 per 10 minutes)
     * and the store (600), in buckets of their own. Same answer shape and
     * fail-closed rule as rateLimitHit().
     *
     * @return array{scope: string, retry_after: int}|null
     */
    public function customerPricesLimitHit(int $customerId, ?int $now = null): ?array
    {
        return $this->customerLimitHit('prices', $customerId, self::PRICES_PER_CUSTOMER, self::PRICES_PER_STORE, $now);
    }

    /**
     * Count a customer_info call against its customer (30 per 10 minutes)
     * and the store (600), apart from customer_prices.
     *
     * @return array{scope: string, retry_after: int}|null
     */
    public function customerInfoLimitHit(int $customerId, ?int $now = null): ?array
    {
        return $this->customerLimitHit('info', $customerId, self::INFO_PER_CUSTOMER, self::INFO_PER_STORE, $now);
    }

    /**
     * Count an orders_by_email call against its email (10 per 10 minutes,
     * case aside) and the store (300), apart from Order status. Same answer
     * shape and fail-closed rule as rateLimitHit().
     *
     * @param string $email
     * @param int|null $now
     * @return array{scope: string, retry_after: int}|null
     */
    public function ordersByEmailLimitHit(string $email, ?int $now = null): ?array
    {
        $buckets = ['orders_by_email:store' => self::ORDERS_BY_EMAIL_PER_STORE];
        $email = mb_strtolower(trim($email));
        if ($email !== '') {
            $buckets['orders_by_email:email:' . $email] = self::ORDERS_BY_EMAIL_PER_EMAIL;
        }

        return $this->hit($buckets, $now ?? time());
    }

    /**
     * @return array{scope: string, retry_after: int}|null
     */
    private function customerLimitHit(
        string $action,
        int $customerId,
        int $perCustomer,
        int $perStore,
        ?int $now
    ): ?array {
        $buckets = [$action . ':store' => $perStore];
        if ($customerId > 0) {
            $buckets[$action . ':customer:' . $customerId] = $perCustomer;
        }

        return $this->hit($buckets, $now ?? time());
    }

    /**
     * @param array<string, int> $buckets bucket name => limit; STORE_BUCKETS are the store ceiling
     * @return array{scope: string, retry_after: int}|null
     */
    private function hit(array $buckets, int $now): ?array
    {
        $windowEnd = $now - ($now % self::RATE_WINDOW_SECONDS) + self::RATE_WINDOW_SECONDS;
        $scope = null;
        try {
            $connection = $this->resource->getConnection();
            $table = $this->resource->getTableName(self::RATE_TABLE);
            foreach ($buckets as $bucket => $limit) {
                $hash = hash('sha256', $bucket . '|' . $windowEnd);
                $connection->insertOnDuplicate(
                    $table,
                    ['bucket_hash' => $hash, 'hits' => 1, 'expires_at' => $windowEnd],
                    ['hits' => new \Zend_Db_Expr('hits + 1')]
                );
                $hits = (int) $connection->fetchOne(
                    $connection->select()->from($table, ['hits'])->where('bucket_hash = ?', $hash)
                );
                // Named, not matched by suffix: a value's bucket can end in "store".
                $isStore = in_array($bucket, self::STORE_BUCKETS, true);
                if ($hits < 1) {
                    $scope = 'store';
                } elseif ($hits > $limit) {
                    $scope = $isStore ? 'store' : ($scope ?? 'value');
                }
            }
        } catch (\Throwable $e) {
            $scope = 'store';
        }

        return $scope === null ? null : ['scope' => $scope, 'retry_after' => max(1, $windowEnd - $now)];
    }

    /**
     * The answer already given to this request_id, if any.
     *
     * @return array{0: int, 1: string}|null HTTP code and raw body
     */
    public function remembered(string $requestId): ?array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName(self::REQUEST_TABLE), ['http_code', 'response'])
                ->where('request_hash = ?', hash('sha256', $requestId))
                ->where('created_at >= ?', time() - self::DEDUPE_TTL_SECONDS)
        );

        return is_array($row) ? [(int) $row['http_code'], (string) $row['response']] : null;
    }

    public function remember(string $requestId, int $httpCode, string $body): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::REQUEST_TABLE);
        $connection->delete($table, ['created_at < ?' => time() - self::DEDUPE_TTL_SECONDS]);
        $connection->insertOnDuplicate(
            $table,
            [
                'request_hash' => hash('sha256', $requestId),
                'http_code' => $httpCode,
                'response' => $body,
                'created_at' => time(),
            ],
            ['http_code', 'response', 'created_at']
        );
    }

    /**
     * Delete expired counters and remembered answers (which hold order
     * statuses and tracking numbers). Run by the cron, so nothing is kept
     * longer than its window even when lookups stop.
     */
    public function purgeExpired(?int $now = null): void
    {
        $now ??= time();
        $connection = $this->resource->getConnection();
        $connection->delete($this->resource->getTableName(self::RATE_TABLE), ['expires_at <= ?' => $now]);
        $connection->delete(
            $this->resource->getTableName(self::REQUEST_TABLE),
            ['created_at < ?' => $now - self::DEDUPE_TTL_SECONDS]
        );
    }
}
