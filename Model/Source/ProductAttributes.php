<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Source;

use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Framework\Data\OptionSourceInterface;

class ProductAttributes implements OptionSourceInterface
{
    public function __construct(
        private CollectionFactory $attributeCollectionFactory,
    ) {}

    public function toOptionArray(): array
    {
        $options = [
            ['value' => '', 'label' => __('— None —')],
        ];

        $collection = $this->attributeCollectionFactory->create();
        $collection->addVisibleFilter();
        $collection->addFieldToFilter('frontend_input', ['in' => ['select', 'text']]);
        $collection->setOrder('frontend_label', 'ASC');

        foreach ($collection as $attribute) {
            $code = $attribute->getAttributeCode();
            $label = $attribute->getFrontendLabel() ?: $code;
            $options[] = [
                'value' => $code,
                'label' => sprintf('%s [%s]', $label, $code),
            ];
        }

        return $options;
    }
}
