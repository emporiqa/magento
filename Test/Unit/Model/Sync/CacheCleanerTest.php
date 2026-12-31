<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Sync\CacheCleaner;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\CatalogRule\Observer\RulePricesStorage;
use Magento\ConfigurableProduct\Pricing\Price\LowestPriceOptionsProvider;
use Magento\Framework\ObjectManagerInterface;
use Magento\Tax\Model\Calculation;
use Magento\Tax\Model\ResourceModel\Calculation as CalculationResource;
use PHPUnit\Framework\TestCase;

/**
 * A consumer process sends the same product many times. What Magento
 * remembered for the first sending must not decide the price of the next.
 */
class CacheCleanerTest extends TestCase
{
    /** @var array<string, object> What Magento's object manager answers per class */
    private array $shared = [];

    public function testRulePricesOfTheMessageBeforeAreForgotten(): void
    {
        $this->shared[RulePricesStorage::class] = $storage = new RulePricesStorage();
        $storage->setRulePrice('2026-12-31|1|0|5', 90.0);
        $storage->setRulePrice('2026-12-31|1|0|6', false);

        $this->clean();

        $this->assertFalse($storage->hasRulePrice('2026-12-31|1|0|5'));
        $this->assertFalse($storage->hasRulePrice('2026-12-31|1|0|6'), 'a rule may have been added meanwhile');
    }

    /**
     * @dataProvider caches
     */
    public function testVariationsAndTaxRatesOfTheMessageBeforeAreForgotten(string $class, string $property): void
    {
        $this->shared[$class] = $cache = $this->createMock($class);
        $value = new \ReflectionProperty($class, $property);
        $value->setValue($cache, ['1-5' => ['old']]);

        $this->clean();

        $this->assertSame([], $value->getValue($cache));
    }

    public static function caches(): array
    {
        return [
            'variations' => [LowestPriceOptionsProvider::class, 'linkedProductMap'],
            'tax rate' => [Calculation::class, '_rateCache'],
            'tax rate rows' => [CalculationResource::class, '_ratesCache'],
        ];
    }

    /** Another extension can put a class of its own in the place of Magento's. */
    public function testAnUnknownReplacementIsLeftAlone(): void
    {
        $this->shared[LowestPriceOptionsProvider::class] = $other = new \stdClass();

        $this->clean();

        $this->assertEquals(new \stdClass(), $other);
    }

    private function clean(): void
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(
            fn (string $class): object => $this->shared[$class] ?? $this->createMock($class)
        );

        (new CacheCleaner(
            $this->createMock(ProductRepositoryInterface::class),
            $this->createMock(StockRegistryStorage::class),
            $objectManager
        ))->clean();
    }
}
