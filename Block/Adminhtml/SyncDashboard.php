<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Source\ProductAttributes;
use Emporiqa\ChatAssistant\Model\Source\StoreViews;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\App\ResourceConnection;

class SyncDashboard extends Template
{
    /**
     * Magento's MessageQueue status enum (see vendor/magento/framework/MessageQueue/QueueInterface).
     * 2 = NEW, 3 = IN_PROGRESS, 5 = ERROR, 6 = RETRY_REQUIRED. Anything in this set
     * means "still in the queue" — only 4 (COMPLETE) and 7 (TO_BE_DELETED) mean "done".
     */
    private const STUCK_STATUSES = [2, 3, 5, 6];

    /**
     * Grace window before a not-yet-processed message counts as "stuck". The
     * default `cron_consumers_runner` cron runs every minute and processes
     * up to 1000 messages per run, so a healthy install drains a backlog in
     * under 2 min. 5 min comfortably exceeds that without false-positiving
     * a single slow run.
     */
    private const STUCK_GRACE_SECONDS = 300;

    private const TOPICS = [
        'emporiqa.webhook.send',
        'emporiqa.stock.sync',
    ];

    public function __construct(
        Context $context,
        private Config $config,
        private ProductCollectionFactory $productCollectionFactory,
        private PageCollectionFactory $pageCollectionFactory,
        private ResourceConnection $resourceConnection,
        private StoreViews $storeViewsSource,
        private ProductAttributes $productAttributesSource,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    public function getEnabledStoreViewsJson(): string
    {
        $storeViews = [];
        foreach ($this->config->getEnabledStoreViewIds() as $storeId) {
            $storeViews[] = [
                'id' => $storeId,
                'language' => $this->config->getLanguageCode($storeId),
            ];
        }

        return json_encode($storeViews, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }

    public function getProductCount(): int
    {
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToFilter('status', ProductStatus::STATUS_ENABLED);
        $collection->addAttributeToFilter('visibility', [
            'in' => [
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_IN_SEARCH,
                Visibility::VISIBILITY_BOTH,
            ],
        ]);
        return $collection->getSize();
    }

    public function getPageCount(): int
    {
        $collection = $this->pageCollectionFactory->create();
        $collection->addFieldToFilter('is_active', 1);
        return $collection->getSize();
    }

    public function isConfigured(): bool
    {
        return $this->config->getStoreId() !== '' && $this->config->getWebhookSecret() !== '';
    }

    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'emporiqa']);
    }

    public function getConnectUrl(): string
    {
        return $this->getUrl('emporiqa/connect/initiate');
    }

    public function getWelcomeSaveUrl(): string
    {
        return $this->getUrl('emporiqa/welcome/save');
    }

    public function getLastConnectError(): string
    {
        return (string) $this->_scopeConfig->getValue('emporiqa/connect/last_error');
    }

    /**
     * @return array<int, array{value: int|string, label: string}>
     */
    public function getStoreViewOptions(): array
    {
        return $this->storeViewsSource->toOptionArray();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getBrandAttributeOptions(): array
    {
        return $this->productAttributesSource->toOptionArray();
    }

    public function getSelectedBrandAttribute(): string
    {
        return $this->config->getBrandAttribute();
    }

    /**
     * @return int[]
     */
    public function getSelectedStoreViewIds(): array
    {
        return $this->config->getEnabledStoreViewIds();
    }

    public function getStoreViewSummary(): string
    {
        $storeViewIds = $this->config->getEnabledStoreViewIds();
        $count = count($storeViewIds);

        if ($count === 0) {
            return 'No store views enabled';
        }

        $languages = [];
        foreach ($storeViewIds as $storeId) {
            $languages[] = strtoupper($this->config->getLanguageCode($storeId));
        }

        return $count . ' store view(s) (' . implode(', ', $languages) . ')';
    }

    public function isSyncProductsEnabled(): bool
    {
        return $this->config->isSyncProductsEnabled();
    }

    public function isSyncPagesEnabled(): bool
    {
        return $this->config->isSyncPagesEnabled();
    }

    /**
     * Stuck-message snapshot for the dashboard banner. Returns
     * `['count' => int, 'oldest_minutes' => int|null]`. count > 0 means
     * the queue consumer hasn't drained our messages in time — usually
     * Magento cron not running, or the consumer crashed.
     *
     * Defensive against missing tables (queue tables only exist when
     * the merchant has run setup:upgrade after install); returns zeros
     * on any DB error so a transient outage never breaks the dashboard.
     *
     * @return array{count: int, oldest_minutes: int|null}
     */
    public function getStuckQueueStatus(): array
    {
        try {
            $connection = $this->resourceConnection->getConnection();
            $messageTable = $this->resourceConnection->getTableName('queue_message');
            $statusTable = $this->resourceConnection->getTableName('queue_message_status');

            $select = $connection->select()
                ->from(['m' => $messageTable], [])
                ->joinInner(
                    ['s' => $statusTable],
                    'm.id = s.message_id',
                    [
                        'count' => 'COUNT(*)',
                        'oldest' => 'MIN(s.updated_at)',
                    ]
                )
                ->where('m.topic_name IN (?)', self::TOPICS)
                ->where('s.status IN (?)', self::STUCK_STATUSES)
                ->where('s.updated_at < ?', date('Y-m-d H:i:s', time() - self::STUCK_GRACE_SECONDS));

            $row = $connection->fetchRow($select);
            $count = (int) ($row['count'] ?? 0);
            $oldest = $row['oldest'] ?? null;

            $oldestMinutes = null;
            if ($oldest) {
                $oldestMinutes = (int) floor((time() - strtotime($oldest)) / 60);
            }

            return ['count' => $count, 'oldest_minutes' => $oldestMinutes];
        } catch (\Throwable $e) {
            return ['count' => 0, 'oldest_minutes' => null];
        }
    }
}
