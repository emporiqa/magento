<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * A special price that starts or ends on a scheduled date changes what the
 * storefront charges without any save, so no event fires and `updated_at`
 * stays put. Once a day (store time) this queues the products whose
 * special price started today or ended yesterday, so the chat quotes the
 * same price as the product page.
 */
class SpecialPriceDates
{
    private const FLAG = 'emporiqa_special_price_day';

    public function __construct(
        private Config $config,
        private ResourceConnection $resource,
        private FlagManager $flagManager,
        private SyncPublisher $syncPublisher,
        private TimezoneInterface $timezone,
    ) {}

    /**
     * @return int Number of product IDs queued
     */
    public function run(): int
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return 0;
        }
        $today = $this->timezone->date()->format('Y-m-d');
        if ($this->flagManager->getFlagData(self::FLAG) === $today) {
            return 0;
        }
        $yesterday = $this->timezone->date()->modify('-1 day')->format('Y-m-d');

        $ids = $this->productIds(['special_from_date' => $today, 'special_to_date' => $yesterday]);
        // Throws when queueing fails, leaving the day unmarked for the next run.
        $this->syncPublisher->publishLiveOrFail(SyncMessage::ENTITY_PRODUCTS, $ids);
        $this->flagManager->saveFlag(self::FLAG, $today);

        return count($ids);
    }

    /**
     * @param array<string, string> $dates attribute code => day (Y-m-d)
     * @return int[]
     */
    private function productIds(array $dates): array
    {
        $connection = $this->resource->getConnection();
        $values = $this->resource->getTableName('catalog_product_entity_datetime');
        $products = $this->resource->getTableName('catalog_product_entity');
        $attributes = $this->resource->getTableName('eav_attribute');
        $types = $this->resource->getTableName('eav_entity_type');
        // Adobe Commerce links attribute values by row_id (content staging).
        $link = $connection->tableColumnExists($values, 'row_id') ? 'row_id' : 'entity_id';

        $conditions = [];
        foreach ($dates as $code => $day) {
            $conditions[] = '(' . $connection->quoteInto('a.attribute_code = ?', $code)
                . ' AND ' . $connection->quoteInto('v.value >= ?', $day . ' 00:00:00')
                . ' AND ' . $connection->quoteInto('v.value <= ?', $day . ' 23:59:59') . ')';
        }

        $select = $connection->select()
            ->distinct()
            ->from(['v' => $values], [])
            ->join(['a' => $attributes], 'a.attribute_id = v.attribute_id', [])
            ->join(['t' => $types], "t.entity_type_id = a.entity_type_id AND t.entity_type_code = 'catalog_product'", [])
            ->join(['p' => $products], "p.{$link} = v.{$link}", ['entity_id'])
            ->where(implode(' OR ', $conditions));

        return array_map('intval', $connection->fetchCol($select));
    }
}
