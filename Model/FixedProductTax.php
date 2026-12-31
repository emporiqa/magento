<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote\Item as QuoteItem;

/**
 * The fixed product tax (FPT, such as an eco contribution) of a cart line.
 *
 * Magento_Weee is optional, so its helper is not a constructor argument.
 */
class FixedProductTax
{
    private const HELPER = \Magento\Weee\Helper\Data::class;

    public function __construct(
        private ObjectManagerInterface $objectManager,
    ) {}

    /**
     * What the cart page adds to the price of one piece, in the cart's
     * currency: nothing when the store shows its cart prices without FPT.
     */
    public function perPiece(QuoteItem $item, int $storeId, bool $withTax): float
    {
        if (!class_exists(self::HELPER)) {
            return 0.0;
        }

        $weee = $this->objectManager->get(self::HELPER);
        if (!$weee->isEnabled($storeId)
            || $weee->typeOfDisplay(\Magento\Weee\Model\Tax::DISPLAY_EXCL, 'cart', $storeId)
        ) {
            return 0.0;
        }

        $ofOne = fn ($line): float => (float) ($withTax
            ? $weee->getWeeeTaxInclTax($line)
            : $weee->getWeeeTaxAppliedAmount($line));
        $parts = $item->isChildrenCalculated() ? $item->getChildren() : [];
        if (empty($parts)) {
            return $ofOne($item);
        }

        // Magento adds up one piece of each part, but a bundle can hold more of it.
        $tax = 0.0;
        foreach ($parts as $part) {
            $tax += $ofOne($part) * (float) $part->getQty();
        }

        return $tax;
    }
}
