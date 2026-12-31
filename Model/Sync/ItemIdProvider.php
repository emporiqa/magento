<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\DB\Select;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Lists the IDs a full sync must send: products that are enabled and
 * individually visible in at least one enabled store view (status and
 * visibility can differ per store view), and active CMS pages. A variation of
 * a configurable product that is shown goes out with it only, even when it is
 * visible itself: listed too, it would send each whole family once more.
 *
 * Pages through the table by ID (`WHERE id > last ORDER BY id`), never by
 * offset, so rows added or removed during the walk can't shift a page and
 * cause items to be skipped.
 */
class ItemIdProvider
{
    private const PAGE_SIZE = 5000;

    public function __construct(
        private ProductCollectionFactory $productCollectionFactory,
        private PageCollectionFactory $pageCollectionFactory,
        private Config $config,
        private StoreManagerInterface $storeManager,
    ) {}

    /**
     * @return int[] Ascending, unique
     */
    public function getAllIds(string $entity): array
    {
        if ($entity === SyncMessage::ENTITY_PAGES) {
            return $this->walk(fn (int $lastId): array => $this->fetchPageIds($lastId));
        }

        $ids = [];
        foreach ($this->getEnabledStores() as $storeId => $websiteId) {
            array_push($ids, ...$this->walk(
                fn (int $lastId): array => $this->fetchProductIds($lastId, $storeId, $websiteId)
            ));
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @param callable(int): int[] $fetchPage
     * @return int[]
     */
    private function walk(callable $fetchPage): array
    {
        $ids = [];
        $lastId = 0;
        do {
            $page = $fetchPage($lastId);
            array_push($ids, ...$page);
            if (!empty($page)) {
                $lastId = (int) end($page);
            }
        } while (count($page) === self::PAGE_SIZE);

        return $ids;
    }

    /**
     * Whether there is at least one item to sync, without listing them all.
     */
    public function hasAny(string $entity): bool
    {
        if ($entity === SyncMessage::ENTITY_PAGES) {
            return !empty($this->fetchPageIds(0, 1));
        }

        foreach ($this->getEnabledStores() as $storeId => $websiteId) {
            if (!empty($this->fetchProductIds(0, $storeId, $websiteId, 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Products enabled and individually visible in one store view, using that
     * store view's values (falling back to the defaults).
     *
     * @return int[]
     */
    private function fetchProductIds(int $afterId, int $storeId, int $websiteId, int $limit = self::PAGE_SIZE): array
    {
        $collection = $this->shownProducts($storeId, $websiteId);
        $collection->addFieldToFilter('entity_id', ['gt' => $afterId]);

        $connection = $collection->getConnection();
        // Adobe Commerce links variations by row_id (content staging).
        $link = $connection->tableColumnExists($collection->getTable('catalog_product_entity'), 'row_id')
            ? 'row_id'
            : 'entity_id';
        $parents = clone $this->shownProducts($storeId, $websiteId)->getSelect();
        $parents->reset(Select::COLUMNS)->reset(Select::ORDER)->columns(["e.{$link}"]);
        $variations = $connection->select()
            ->from($collection->getTable('catalog_product_super_link'), ['product_id'])
            ->where('parent_id IN ?', $parents);
        $select = clone $collection->getSelect();
        $select->reset(Select::COLUMNS)
            ->reset(Select::ORDER)
            ->reset(Select::LIMIT_COUNT)
            ->reset(Select::LIMIT_OFFSET)
            ->columns(['e.entity_id'])
            ->where('e.entity_id NOT IN ?', $variations)
            ->distinct(true)
            ->order('e.entity_id ' . Select::SQL_ASC)
            ->limit($limit);

        return array_map('intval', $connection->fetchCol($select));
    }

    private function shownProducts(int $storeId, int $websiteId): ProductCollection
    {
        $collection = $this->productCollectionFactory->create();
        $collection->setStoreId($storeId);
        $collection->addWebsiteFilter([$websiteId]);
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);

        return $collection;
    }

    /**
     * @return int[]
     */
    private function fetchPageIds(int $afterId, int $limit = self::PAGE_SIZE): array
    {
        $collection = $this->pageCollectionFactory->create();
        $collection->addFieldToFilter('is_active', 1);
        $collection->addFieldToFilter('main_table.page_id', ['gt' => $afterId]);

        $select = clone $collection->getSelect();
        $select->reset(Select::COLUMNS)
            ->reset(Select::ORDER)
            ->reset(Select::LIMIT_COUNT)
            ->reset(Select::LIMIT_OFFSET)
            ->columns(['main_table.page_id'])
            ->distinct(true)
            ->order('main_table.page_id ' . Select::SQL_ASC)
            ->limit($limit);

        return array_map('intval', $collection->getConnection()->fetchCol($select));
    }

    /**
     * @return array<int, int> Enabled store view ID => its website ID
     */
    private function getEnabledStores(): array
    {
        $stores = [];
        foreach ($this->config->getEnabledStoreViewIds() as $storeId) {
            try {
                $stores[$storeId] = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
            } catch (\Throwable $e) {
                // Store view no longer exists.
            }
        }

        return $stores;
    }
}
