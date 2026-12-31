<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Inventory;

use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Catalog\Model\Product\Type\Pool;
use Magento\Catalog\Model\ProductTypes\ConfigInterface;
use PHPUnit\Framework\TestCase;

/**
 * The bundle and grouped parents of a product, found through the type
 * models Magento has configured, so neither module is a dependency.
 */
class CompositeParentsTest extends TestCase
{
    public function testParentsOfBothTypesUniqueAndWithoutEmpties(): void
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('getType')->willReturnMap([
            ['bundle', ['model' => 'BundleType']],
            ['grouped', ['model' => 'GroupedType']],
        ]);
        $bundle = $this->createMock(AbstractType::class);
        $bundle->method('getParentIdsByChild')->with([5, 6])->willReturn(['30', '31']);
        $grouped = $this->createMock(AbstractType::class);
        $grouped->method('getParentIdsByChild')->with([5, 6])->willReturn([31, 0, '40']);
        $pool = $this->createMock(Pool::class);
        $pool->method('get')->willReturnMap([['BundleType', [], $bundle], ['GroupedType', [], $grouped]]);

        $this->assertSame([30, 31, 40], (new CompositeParents($config, $pool))->ofChildren([5, 6]));
    }

    public function testATypeThatIsNotInstalledIsSkipped(): void
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('getType')->willReturnMap([
            ['bundle', []],
            ['grouped', ['model' => 'GroupedType']],
        ]);
        $grouped = $this->createMock(AbstractType::class);
        $grouped->method('getParentIdsByChild')->willReturn([40]);
        $pool = $this->createMock(Pool::class);
        $pool->method('get')->willReturnCallback(function ($class) use ($grouped) {
            if ($class !== 'GroupedType') {
                throw new \LogicException('no such type model');
            }
            return $grouped;
        });

        $this->assertSame([40], (new CompositeParents($config, $pool))->ofChildren([5]));
    }

    public function testAFailingTypeModelIsSkipped(): void
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('getType')->willReturn(['model' => 'Broken']);
        $pool = $this->createMock(Pool::class);
        $pool->method('get')->willThrowException(new \RuntimeException('boom'));

        $this->assertSame([], (new CompositeParents($config, $pool))->ofChildren([5]));
    }
}
