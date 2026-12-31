<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Sync\ItemIdProvider;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ItemIdProviderTest extends TestCase
{
    /**
     * A size that is visible itself is sent inside its configurable. Listed
     * too, it made every full sync send the whole family once more. Under a
     * configurable that is not shown it is listed: its own page sells it.
     *
     * @testWith [false, "e.entity_id"]
     *           [true, "e.row_id"]
     */
    public function testVariationsAreNotListedNextToTheirConfigurable(bool $hasRowId, string $link): void
    {
        $variations = $this->createMock(Select::class);
        $variations->expects($this->once())->method('from')
            ->with('catalog_product_super_link', ['product_id'])->willReturnSelf();
        $shownParents = null;
        $variations->method('where')->willReturnCallback(
            function ($cond, $value) use ($variations, &$shownParents) {
                $this->assertSame('parent_id IN ?', $cond);
                $shownParents = $value;
                return $variations;
            }
        );
        $columns = [];
        $select = $this->createMock(Select::class);
        $select->method('columns')->willReturnCallback(function ($column) use ($select, &$columns) {
            $columns[] = $column;
            return $select;
        });
        foreach (['reset', 'order', 'limit', 'distinct', 'group'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $conditions = [];
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select, &$conditions) {
            $conditions[$cond] = $value;
            return $select;
        });
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($variations);
        $connection->method('tableColumnExists')->with('catalog_product_entity', 'row_id')->willReturn($hasRowId);
        $connection->method('fetchCol')->willReturn(['3', '8']);

        $collection = $this->createMock(Collection::class);
        $collection->method('getConnection')->willReturn($connection);
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getTable')->willReturnArgument(0);
        $filters = [];
        $collection->method('addAttributeToFilter')->willReturnCallback(
            function (string $code) use ($collection, &$filters) {
                $filters[] = $code;
                return $collection;
            }
        );
        $products = $this->createMock(ProductCollectionFactory::class);
        $products->method('create')->willReturn($collection);
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1]);
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(1);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([1 => $store]);
        $stores->method('getStore')->willReturn($store);

        $ids = (new ItemIdProvider($products, $this->createMock(PageCollectionFactory::class), $config, $stores))
            ->getAllIds('products');

        $this->assertSame([3, 8], $ids);
        $this->assertSame($variations, $conditions['e.entity_id NOT IN ?'] ?? null);
        $this->assertInstanceOf(Select::class, $shownParents);
        $this->assertSame([[$link], ['e.entity_id']], $columns);
        // The list itself and the configurable products: the same rule for both.
        $this->assertSame(['status' => 2, 'visibility' => 2], array_count_values($filters));
    }
}
