<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Inventory;

use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Magento\Catalog\Model\Product\Type\Pool;
use Magento\Catalog\Model\ProductTypes\ConfigInterface;

/**
 * The bundle and grouped products a product is part of. Their availability
 * and price follow their children's (ProductFormatter::getCompositeStockInfo),
 * so a child's change must re-send them too.
 *
 * The type models are looked up through Magento's product type
 * configuration, so the module does not depend on Magento_Bundle or
 * Magento_GroupedProduct: a type that is not installed is skipped. The type
 * models resolve Adobe Commerce's row_id links themselves.
 */
class CompositeParents
{
    public function __construct(
        private ConfigInterface $typeConfig,
        private Pool $typePool,
    ) {}

    /**
     * @param int[] $childIds
     * @return int[]
     */
    public function ofChildren(array $childIds): array
    {
        if (empty($childIds)) {
            return [];
        }

        $ids = [];
        foreach (ProductFormatter::COMPOSITE_TYPES as $type) {
            $model = $this->typeConfig->getType($type)['model'] ?? null;
            if (!is_string($model) || $model === '') {
                continue;
            }
            try {
                $parents = (array) $this->typePool->get($model)->getParentIdsByChild($childIds);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($parents as $parentId) {
                $ids[] = (int) $parentId;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }
}
