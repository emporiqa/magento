<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\FlagManager;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;

/**
 * A special price or a catalog price rule that starts or ends on a scheduled
 * date changes what the storefront charges without any save, so no event
 * fires and `updated_at` stays put. Once a day (store time) this queues the
 * products whose special price started today or ended yesterday, or whose
 * catalog rule price differs between the two days, so the chat quotes the
 * same price as the product page.
 *
 * A second time once Magento's own nightly jobs have updated the price index:
 * the cheapest variation of a configurable product, and so its price, is
 * looked up there.
 */
class SpecialPriceDates
{
    private const FLAG = 'emporiqa_special_price_day';

    /**
     * Magento updates the index for special prices at midnight and for catalog
     * price rules at one o'clock (catalog_index_refresh_price and
     * catalogrule_apply_all), both in the default config's time zone.
     */
    private const INDEX_HOUR = 1;

    /** What the reindex may take after that. */
    private const INDEX_MARGIN = '-2 hours';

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

        // A website can have its own timezone, so every store view has its own
        // day, and its own day at the time of the last price index update.
        $done = $this->flagManager->getFlagData(self::FLAG);
        $done = is_array($done) ? $done : [];
        $indexedAt = $this->lastIndexUpdate();
        $days = [];
        foreach ($this->config->getEnabledStoreViewIds() as $storeId) {
            try {
                $passes = [
                    $storeId => $this->timezone->scopeDate($storeId)->format('Y-m-d'),
                    $storeId . '-indexed' => $this->timezone->scopeDate($storeId, $indexedAt)->format('Y-m-d'),
                ];
            } catch (NoSuchEntityException $e) {
                continue;
            }
            foreach ($passes as $pass => $day) {
                if (($done[$pass] ?? null) !== $day) {
                    $days[$day][$pass] = $storeId;
                }
            }
        }

        $queued = 0;
        foreach ($days as $today => $passes) {
            $storeIds = array_values(array_unique($passes));
            $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
            $ids = array_values(array_unique([
                ...$this->productIds(['special_from_date' => $today, 'special_to_date' => $yesterday]),
                ...$this->idsWithNewRulePrice([$yesterday, $today], $storeIds),
            ]));
            // Throws when queueing fails, leaving the day unmarked for the next run.
            $this->syncPublisher->publishLiveOrFail(SyncMessage::ENTITY_PRODUCTS, $ids);
            $done = array_fill_keys(array_keys($passes), $today) + $done;
            $this->flagManager->saveFlag(self::FLAG, $done);
            $queued += count($ids);
        }

        return $queued;
    }

    /**
     * Timestamp of the last nightly price index update that is surely finished.
     */
    private function lastIndexUpdate(): int
    {
        $latest = \DateTimeImmutable::createFromMutable(
            $this->timezone->scopeDate(Store::DEFAULT_STORE_ID, null, true)
        )->modify(self::INDEX_MARGIN);
        $update = $latest->setTime(self::INDEX_HOUR, 0);

        return ($update > $latest ? $update->modify('-1 day') : $update)->getTimestamp();
    }

    /**
     * Products whose catalog rule price for guests is not the same on both
     * days. A variation is sent with its configurable product, so that one is
     * listed in its place, once for all its variations.
     *
     * @param string[] $days Yesterday and today (Y-m-d); Magento keeps the rule prices of both
     * @param int[] $storeIds
     * @return int[]
     */
    private function idsWithNewRulePrice(array $days, array $storeIds): array
    {
        $connection = $this->resource->getConnection();
        $rulePrices = $this->resource->getTableName('catalogrule_product_price');
        if (!$connection->isTableExists($rulePrices)) {
            return [];
        }
        $products = $this->resource->getTableName('catalog_product_entity');
        // Adobe Commerce links variations by row_id (content staging).
        $link = $connection->tableColumnExists($products, 'row_id') ? 'row_id' : 'entity_id';

        $changed = $connection->select()
            ->from(['r' => $rulePrices], ['product_id'])
            ->join(['s' => $this->resource->getTableName('store')], 's.website_id = r.website_id', [])
            ->where('s.store_id IN (?)', $storeIds)
            ->where('r.customer_group_id = ?', GroupInterface::NOT_LOGGED_IN_ID)
            ->where('r.rule_date IN (?)', $days)
            ->group(['r.product_id', 'r.website_id'])
            ->having('COUNT(DISTINCT r.rule_date) = 1 OR MIN(r.rule_price) <> MAX(r.rule_price)');
        $select = $connection->select()
            ->distinct()
            ->from(['c' => $changed], ['id' => new \Zend_Db_Expr('COALESCE(p.entity_id, c.product_id)')])
            ->joinLeft(
                ['l' => $this->resource->getTableName('catalog_product_super_link')],
                'l.product_id = c.product_id',
                []
            )
            ->joinLeft(['p' => $products], "p.{$link} = l.parent_id", []);

        return array_map('intval', $connection->fetchCol($select));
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
