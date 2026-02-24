<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Store\Model\StoreManagerInterface;

class StoreViews implements OptionSourceInterface
{
    public function __construct(
        private StoreManagerInterface $storeManager,
    ) {}

    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->storeManager->getStores() as $store) {
            $options[] = [
                'value' => $store->getId(),
                'label' => $store->getName() . ' (' . $store->getCode() . ')',
            ];
        }
        return $options;
    }
}
