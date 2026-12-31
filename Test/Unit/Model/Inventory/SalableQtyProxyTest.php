<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Inventory;

use Emporiqa\ChatAssistant\Model\Inventory\SalableQtyProxy;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SalableQtyProxyTest extends TestCase
{
    private ObjectManagerInterface&MockObject $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = $this->createMock(ObjectManagerInterface::class);
    }

    public function testExecuteAlwaysReturnsArray(): void
    {
        $msiService = new class {
            /** @return array<int, array{stock_name: string, qty: float}> */
            public function execute(string $sku): array
            {
                return [['stock_name' => 'Default', 'qty' => 10.0]];
            }
        };

        $this->objectManager->method('get')->willReturn($msiService);

        $proxy = new SalableQtyProxy($this->objectManager);
        $result = $proxy->execute('SKU-123');

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertEquals(10.0, $result[0]['qty']);
    }

    public function testCachesResolutionResult(): void
    {
        $msiService = new class {
            public int $callCount = 0;
            public function execute(string $sku): array
            {
                $this->callCount++;
                return [['qty' => 5.0]];
            }
        };

        // ObjectManager::get should be called exactly once (cached after first resolution)
        $this->objectManager->expects($this->once())->method('get')->willReturn($msiService);

        $proxy = new SalableQtyProxy($this->objectManager);
        $proxy->execute('SKU-1');
        $proxy->execute('SKU-2');
        $proxy->execute('SKU-3');

        // The service itself should be called 3 times (once per execute)
        $this->assertEquals(3, $msiService->callCount);
    }

    public function testAWebsitesStockIsLookedUpOnceAndNoneIsNull(): void
    {
        $resolver = new class {
            public int $calls = 0;
            public function execute(string $type, string $code): object
            {
                $this->calls++;
                if ($type !== 'website' || $code !== 'eu') {
                    throw new \RuntimeException('No linked stock found');
                }
                return new class {
                    public function getStockId(): string
                    {
                        return '2';
                    }
                };
            }
        };
        $this->objectManager->method('get')->willReturn($resolver);
        $proxy = new SalableQtyProxy($this->objectManager);

        $this->assertSame([2, 2], [$proxy->getWebsiteStockId('eu'), $proxy->getWebsiteStockId('eu')]);
        $this->assertSame([null, null], [$proxy->getWebsiteStockId('base'), $proxy->getWebsiteStockId('base')]);
        $this->assertSame(2, $resolver->calls);
    }

    public function testGracefullyHandlesExceptionFromMsiService(): void
    {
        $msiService = new class {
            public function execute(string $sku): array
            {
                throw new \RuntimeException('MSI error');
            }
        };

        $this->objectManager->method('get')->willReturn($msiService);

        $proxy = new SalableQtyProxy($this->objectManager);

        $this->expectException(\RuntimeException::class);
        $proxy->execute('SKU-FAIL');
    }
}
