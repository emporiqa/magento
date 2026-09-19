<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;

/**
 * Optional catch-up for product changes that skip Magento's save events
 * (native import, ERP/PIM connectors writing SQL, some mass actions): queues
 * every product whose `updated_at` moved since the last run.
 *
 * Reads `catalog_product_entity` only, which has `entity_id` and `updated_at`
 * in both Magento Open Source and Adobe Commerce.
 */
class DeltaSync
{
    private const FLAG = 'emporiqa_delta_sync_checkpoint';

    /** Only changes at least this old are read, so a slow import transaction has committed. */
    private const LAG_SECONDS = 300;

    private const PAGE_SIZE = 5000;
    private const MAX_PAGES_PER_RUN = 20;

    public function __construct(
        private Config $config,
        private ResourceConnection $resource,
        private FlagManager $flagManager,
        private SyncPublisher $syncPublisher,
    ) {}

    /**
     * @return int Number of product IDs queued
     */
    public function run(): int
    {
        if (!$this->config->isEnabled()
            || !$this->config->isSyncProductsEnabled()
            || !$this->config->isDeltaSyncEnabled()
        ) {
            // Forget the checkpoint, so turning this on later starts from
            // that moment instead of replaying everything changed meanwhile.
            $this->flagManager->deleteFlag(self::FLAG);
            return 0;
        }

        $connection = $this->resource->getConnection();
        // Database time, not PHP time: updated_at is written by MySQL.
        $until = (string) $connection->fetchOne(
            sprintf('SELECT NOW() - INTERVAL %d SECOND', self::LAG_SECONDS)
        );

        $checkpoint = $this->flagManager->getFlagData(self::FLAG);
        if (!is_array($checkpoint) || empty($checkpoint['at'])) {
            $this->flagManager->saveFlag(self::FLAG, ['at' => $until, 'id' => 0]);
            return 0;
        }

        $at = (string) $checkpoint['at'];
        $lastId = (int) ($checkpoint['id'] ?? 0);
        $table = $this->resource->getTableName('catalog_product_entity');
        $queued = 0;

        for ($page = 0; $page < self::MAX_PAGES_PER_RUN; $page++) {
            $select = $connection->select()
                ->from($table, ['entity_id', 'updated_at'])
                ->where(
                    $connection->quoteInto('updated_at > ?', $at)
                    . ' OR (' . $connection->quoteInto('updated_at = ?', $at)
                    . ' AND ' . $connection->quoteInto('entity_id > ?', $lastId) . ')'
                )
                ->where('updated_at <= ?', $until)
                ->order(['updated_at ASC', 'entity_id ASC'])
                ->limit(self::PAGE_SIZE);

            $rows = $connection->fetchAll($select);
            if (empty($rows)) {
                break;
            }

            // Throws when queueing fails, leaving the checkpoint where it
            // was so the next run picks the same products up again.
            $this->syncPublisher->publishLiveOrFail(
                SyncMessage::ENTITY_PRODUCTS,
                array_map(static fn (array $row): int => (int) $row['entity_id'], $rows)
            );
            $queued += count($rows);

            $last = end($rows);
            $at = (string) $last['updated_at'];
            $lastId = (int) $last['entity_id'];
            $this->flagManager->saveFlag(self::FLAG, ['at' => $at, 'id' => $lastId]);

            if (count($rows) < self::PAGE_SIZE) {
                break;
            }
        }

        return $queued;
    }
}
