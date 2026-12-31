<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\FixedProductTax;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Weee\Helper\Data as WeeeHelper;
use Magento\Weee\Model\Tax as WeeeTax;
use PHPUnit\Framework\TestCase;

class FixedProductTaxTest extends TestCase
{
    /**
     * The four settings of "Display Prices In Shopping Cart" for FPT: only
     * the last leaves it out of the price the cart page shows.
     *
     * @testWith [0, true, 2.4]
     *           [1, false, 2.0]
     *           [2, true, 2.4]
     *           [3, true, 0]
     */
    public function testFollowsTheCartDisplaySetting(int $display, bool $withTax, float $expected): void
    {
        $weee = $this->createMock(WeeeHelper::class);
        $weee->method('isEnabled')->with(5)->willReturn(true);
        $weee->method('typeOfDisplay')->willReturnCallback(
            fn ($compareTo, $zone, $store) => $zone === 'cart' && $store === 5 && $compareTo === $display
        );

        $this->assertSame(WeeeTax::DISPLAY_EXCL, 3);
        $this->assertSame($expected, $this->perPiece($weee, $withTax));
    }

    public function testNothingWhenFixedProductTaxIsOff(): void
    {
        $weee = $this->createMock(WeeeHelper::class);
        $weee->method('isEnabled')->willReturn(false);

        $this->assertSame(0.0, $this->perPiece($weee, true));
    }

    /**
     * A bundle priced by its parts carries their taxes: two batteries at 5.00
     * and a charger at 1.00 are 11.00 a bundle, however many bundles. Magento's
     * own sum counts one battery. A configurable product's line has its own.
     *
     * @testWith [true, 11.0]
     *           [false, 2.4]
     */
    public function testAPartOfABundleCountsAsOftenAsItIsInIt(bool $isChildrenCalculated, float $expected): void
    {
        $battery = $this->line(2);
        $charger = $this->line(1);
        $line = $this->line(3, [$battery, $charger], $isChildrenCalculated);
        $weee = $this->createMock(WeeeHelper::class);
        $weee->method('isEnabled')->willReturn(true);
        $taxes = [[$battery, '5.0000'], [$charger, '1.0000'], [$line, '2.4000']];
        $weee->method('getWeeeTaxInclTax')->willReturnMap($taxes);
        $weee->method('getWeeeTaxAppliedAmount')->willReturnMap($taxes);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($weee);

        foreach ([true, false] as $withTax) {
            $this->assertSame($expected, (new FixedProductTax($objectManager))->perPiece($line, 5, $withTax));
        }
    }

    /**
     * @param QuoteItem[] $children
     */
    private function line(int $qty, array $children = [], bool $isChildrenCalculated = false): QuoteItem
    {
        $line = $this->getMockBuilder(QuoteItem::class)->disableOriginalConstructor()
            ->onlyMethods(['getChildren', 'getQty', 'isChildrenCalculated'])->getMock();
        $line->method('getChildren')->willReturn($children);
        $line->method('getQty')->willReturn($qty);
        $line->method('isChildrenCalculated')->willReturn($isChildrenCalculated);

        return $line;
    }

    private function perPiece(WeeeHelper $weee, bool $withTax): float
    {
        $weee->method('getWeeeTaxInclTax')->willReturn('2.4000');
        $weee->method('getWeeeTaxAppliedAmount')->willReturn('2.0000');
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->with(WeeeHelper::class)->willReturn($weee);

        return (new FixedProductTax($objectManager))->perPiece($this->createMock(QuoteItem::class), 5, $withTax);
    }
}
