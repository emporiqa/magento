<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Products as a shopper of one store view can reach them: on that store
 * view's website, enabled there, and visible in the catalog or search
 * (directly, or for a variation through a visible configurable parent).
 */
class StorefrontProducts
{
    /**
     * @param ProductRepositoryInterface $productRepository
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private ProductRepositoryInterface $productRepository,
        private StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * The product as this store view has it, when it is on its website and enabled there.
     *
     * @param int $id
     * @param int $storeId
     * @return Product|null
     */
    public function load(int $id, int $storeId): ?Product
    {
        try {
            /** @var Product $product */
            $product = $this->productRepository->getById($id, false, $storeId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
        $websiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
        if (!in_array($websiteId, array_map('intval', (array) $product->getWebsiteIds()), true)
            || (int) $product->getStatus() !== Status::STATUS_ENABLED
        ) {
            return null;
        }

        return $product;
    }

    /**
     * Whether the product shows in the catalog or search.
     *
     * @param Product $product
     * @return bool
     */
    public function isVisible(Product $product): bool
    {
        return (int) $product->getVisibility() !== Visibility::VISIBILITY_NOT_VISIBLE;
    }

    /**
     * The first of these configurable parents a shopper of this store view can reach.
     *
     * @param array<int|string> $parentIds
     * @param int $storeId
     * @return Product|null
     */
    public function visibleParent(array $parentIds, int $storeId): ?Product
    {
        foreach ($parentIds as $parentId) {
            $parent = $this->load((int) $parentId, $storeId);
            if ($parent !== null && $this->isVisible($parent)) {
                return $parent;
            }
        }

        return null;
    }
}
