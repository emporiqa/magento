<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Actions;

use Emporiqa\ChatAssistant\Model\Actions\RequestGuard;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

/**
 * Order lookups are limited per order number and per email (10 per 10
 * minutes) and per store (300), and the limiter fails closed.
 */
class RequestGuardTest extends TestCase
{
    /** @var array<string, int> */
    private array $hits = [];
    private string $current = '';

    private function guard(bool $broken = false): RequestGuard
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select) {
            if ($cond === 'bucket_hash = ?') {
                $this->current = $value;
            }
            return $select;
        });
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        if ($broken) {
            $connection->method('insertOnDuplicate')->willThrowException(new \RuntimeException('db down'));
        } else {
            $connection->method('insertOnDuplicate')->willReturnCallback(function ($table, $data) {
                $this->hits[$data['bucket_hash']] = ($this->hits[$data['bucket_hash']] ?? 0) + 1;
                return 1;
            });
        }
        $connection->method('fetchOne')->willReturnCallback(fn () => $this->hits[$this->current] ?? 0);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new RequestGuard($resource);
    }

    public function testTenLookupsPerValueThenScopeValue(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::RATE_PER_VALUE; $i++) {
            $this->assertNull($guard->rateLimitHit('1042', 'a@b.c', $now));
        }

        $hit = $guard->rateLimitHit('1042', 'A@B.C', $now);

        $this->assertSame('value', $hit['scope']);
        $this->assertGreaterThan(0, $hit['retry_after']);
        $this->assertLessThanOrEqual(RequestGuard::RATE_WINDOW_SECONDS, $hit['retry_after']);
        // Another order and email are still answered.
        $this->assertNull($guard->rateLimitHit('2000', 'x@y.z', $now));
    }

    public function testStoreCeilingAcrossValues(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::RATE_PER_STORE; $i++) {
            $guard->rateLimitHit('n' . $i, '', $now);
        }

        $this->assertSame('store', $guard->rateLimitHit('fresh', '', $now)['scope']);
    }

    public function testFailsClosedWhenTheCounterCannotBeWritten(): void
    {
        $this->assertSame('store', $this->guard(true)->rateLimitHit('1042', 'a@b.c')['scope']);
    }

    public function testPaddedSpellingsOfOneOrderShareABucket(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::RATE_PER_VALUE; $i++) {
            $guard->rateLimitHit($i % 2 ? '1042' : '000001042', '', $now);
        }

        $this->assertSame('value', $guard->rateLimitHit('01042', '', $now)['scope']);
    }

    public function testPurgeDeletesExpiredRowsOfBothTables(): void
    {
        $deleted = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('delete')->willReturnCallback(function ($table, $where) use (&$deleted) {
            $deleted[$table] = $where;
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        (new RequestGuard($resource))->purgeExpired(1_800_000_000);

        $this->assertSame(['expires_at <= ?' => 1_800_000_000], $deleted[RequestGuard::RATE_TABLE]);
        $this->assertSame(
            ['created_at < ?' => 1_800_000_000 - RequestGuard::DEDUPE_TTL_SECONDS],
            $deleted[RequestGuard::REQUEST_TABLE]
        );
    }

    public function testCustomerPricesLimitPerCustomerAndStore(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::PRICES_PER_CUSTOMER; $i++) {
            $this->assertNull($guard->customerPricesLimitHit(77, $now));
        }

        $this->assertSame('value', $guard->customerPricesLimitHit(77, $now)['scope']);
        $this->assertNull($guard->customerPricesLimitHit(78, $now));
        // Order lookups keep their own buckets.
        $this->assertNull($guard->rateLimitHit('1042', '', $now));

        for ($i = 0; $i < RequestGuard::PRICES_PER_STORE; $i++) {
            $guard->customerPricesLimitHit(1000 + $i, $now);
        }
        $this->assertSame('store', $guard->customerPricesLimitHit(5000, $now)['scope']);
    }

    public function testCustomerPricesLimitFailsClosed(): void
    {
        $this->assertSame('store', $this->guard(true)->customerPricesLimitHit(77)['scope']);
    }

    public function testCustomerInfoHasItsOwnBucketsBesideCustomerPrices(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::PRICES_PER_CUSTOMER; $i++) {
            $guard->customerPricesLimitHit(77, $now);
        }
        // A customer at the customer_prices ceiling still gets customer_info.
        for ($i = 0; $i < RequestGuard::INFO_PER_CUSTOMER; $i++) {
            $this->assertNull($guard->customerInfoLimitHit(77, $now));
        }

        $this->assertSame('value', $guard->customerInfoLimitHit(77, $now)['scope']);
        $this->assertNull($guard->customerInfoLimitHit(78, $now));

        for ($i = 0; $i < RequestGuard::INFO_PER_STORE; $i++) {
            $guard->customerInfoLimitHit(1000 + $i, $now);
        }
        $this->assertSame('store', $guard->customerInfoLimitHit(5000, $now)['scope']);
        $this->assertSame(30, RequestGuard::INFO_PER_CUSTOMER);
        $this->assertSame(600, RequestGuard::INFO_PER_STORE);
    }

    public function testCustomerInfoLimitFailsClosed(): void
    {
        $this->assertSame('store', $this->guard(true)->customerInfoLimitHit(77)['scope']);
    }

    public function testOrdersByEmailTenPerEmailCaseAsideThenScopeValue(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::ORDERS_BY_EMAIL_PER_EMAIL; $i++) {
            $this->assertNull($guard->ordersByEmailLimitHit($i % 2 ? 'jane@example.com' : ' Jane@Example.COM ', $now));
        }

        $hit = $guard->ordersByEmailLimitHit('JANE@example.com', $now);

        $this->assertSame('value', $hit['scope']);
        $this->assertGreaterThan(0, $hit['retry_after']);
        $this->assertNull($guard->ordersByEmailLimitHit('john@example.com', $now));
        $this->assertSame(10, RequestGuard::ORDERS_BY_EMAIL_PER_EMAIL);
    }

    public function testOrdersByEmailHasItsOwnBucketsBesideOrderStatus(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::RATE_PER_VALUE; $i++) {
            $guard->rateLimitHit('n' . $i, 'jane@example.com', $now);
        }
        $this->assertSame('value', $guard->rateLimitHit('n-x', 'jane@example.com', $now)['scope']);

        // An email at the Order status ceiling still gets its orders listed.
        $this->assertNull($guard->ordersByEmailLimitHit('jane@example.com', $now));
    }

    public function testOrdersByEmailStoreCeiling(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::ORDERS_BY_EMAIL_PER_STORE; $i++) {
            $guard->ordersByEmailLimitHit('c' . $i . '@example.com', $now);
        }

        $this->assertSame('store', $guard->ordersByEmailLimitHit('fresh@example.com', $now)['scope']);
        $this->assertSame(300, RequestGuard::ORDERS_BY_EMAIL_PER_STORE);
    }

    public function testOrdersByEmailLimitFailsClosed(): void
    {
        $this->assertSame('store', $this->guard(true)->ordersByEmailLimitHit('jane@example.com')['scope']);
    }

    public function testAnEmailOnTheStoreDomainIsAValueNotTheStoreCeiling(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::ORDERS_BY_EMAIL_PER_EMAIL; $i++) {
            $guard->ordersByEmailLimitHit('jane@shop.store', $now);
        }

        $this->assertSame('value', $guard->ordersByEmailLimitHit('jane@shop.store', $now)['scope']);
    }

    public function testAValueEndingInColonStoreIsStillAValue(): void
    {
        $guard = $this->guard();
        $now = 1_800_000_000;
        for ($i = 0; $i < RequestGuard::ORDERS_BY_EMAIL_PER_EMAIL; $i++) {
            $guard->ordersByEmailLimitHit('x:store', $now);
            $guard->rateLimitHit('n:store', '', $now);
        }

        $this->assertSame('value', $guard->ordersByEmailLimitHit('x:store', $now)['scope']);
        $this->assertSame('value', $guard->rateLimitHit('n:store', '', $now)['scope']);
    }
}
